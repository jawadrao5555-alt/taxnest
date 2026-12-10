<?php

namespace App\Services;

use App\Models\SystemSetting;
use App\Support\TaxNestDownloads;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class AndroidWebsiteRelease
{
    public const MAX_BYTES = 32 * 1024 * 1024;

    public function current(string $app): array
    {
        [$setting, $filename] = TaxNestDownloads::ANDROID[$app];
        $directory = storage_path('app/private/android-website/'.$app);
        $pointer = $directory.'/current.json';
        if (is_file($pointer)) {
            $published = json_decode(File::get($pointer), true);
            $valid = is_array($published)
                && is_string($published['sha256'] ?? null)
                && preg_match('/^[a-f0-9]{64}$/D', $published['sha256'])
                && $this->validVersion($published['version'] ?? null)
                && is_int($published['code'] ?? null);
            $path = $valid ? $directory.'/'.$published['sha256'].'.apk' : '';
            $visible = $valid && is_file($path);

            return [
                'path' => $path, 'filename' => $filename, 'version' => $visible ? $published['version'] : '',
                'code' => $valid ? $published['code'] : 0, 'sha256' => $valid ? $published['sha256'] : null,
                'visible' => $visible, 'published' => true,
            ];
        }

        // Compatibility for APKs already hosted before protected publication.
        $path = public_path('downloads/'.$filename);
        $configured = trim((string) SystemSetting::get($setting, ''));
        return [
            'path' => $path, 'filename' => $filename,
            'version' => ApkManifestReader::advertisedVersion($configured, $path),
            'code' => (int) (ApkManifestReader::read($path)['versionCode'] ?? 0),
            'sha256' => null, 'visible' => $configured !== '' && is_file($path), 'published' => false,
        ];
    }

    /**
     * Install immutable bytes, then replace one pointer on the same filesystem.
     * Existing workers can finish serving the previous APK during publication.
     *
     * @param resource $stream
     */
    public function publish(string $app, $stream, int $size, string $sha256, string $version, int $code): array
    {
        [, , $package] = TaxNestDownloads::ANDROID[$app];
        $directory = storage_path('app/private/android-website/'.$app);
        File::ensureDirectoryExists($directory, 0750);
        $temporary = tempnam($directory, '.upload-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot stage Android download.');
        }

        try {
            $output = fopen($temporary, 'wb');
            if ($output === false) {
                throw new RuntimeException('Cannot open staged Android download.');
            }
            try {
                $written = stream_copy_to_stream($stream, $output, self::MAX_BYTES + 1);
            } finally {
                fclose($output);
            }

            if ($written !== $size || $size < 1 || $size > self::MAX_BYTES
                || !hash_equals($sha256, (string) hash_file('sha256', $temporary))) {
                throw ValidationException::withMessages(['apk' => 'APK length or checksum did not match.']);
            }
            $manifest = ApkManifestReader::read($temporary);
            if (!$this->validVersion($version)
                || ($manifest['package'] ?? null) !== $package
                || ($manifest['versionName'] ?? null) !== $version
                || (int) ($manifest['versionCode'] ?? 0) !== $code) {
                throw ValidationException::withMessages(['apk' => 'APK package or version did not match.']);
            }

            return Cache::lock('android-website-publish:'.$app, 30)->block(5, function () use (
                $app, $directory, $temporary, $sha256, $version, $code
            ) {
                $current = $this->current($app);
                if ($current['published'] && $current['sha256'] === null) {
                    throw ValidationException::withMessages(['apk' => 'Existing publication metadata could not be read.']);
                }
                if (is_file($current['path']) && !$current['code']) {
                    throw ValidationException::withMessages(['apk' => 'Existing APK metadata could not be read.']);
                }
                if ($code === $current['code'] && $version === $current['version']) {
                    $currentHash = $current['sha256'] ?? (string) hash_file('sha256', $current['path']);
                    if (!hash_equals($currentHash, $sha256)) {
                        throw ValidationException::withMessages(['apk' => 'This version is already published with different APK bytes. Increase the version and build code before publishing.']);
                    }

                    return ['status' => 'already_current', 'version' => $current['version']];
                }
                $recovering = !$current['visible'] && $current['sha256'] === $sha256;
                if (!$recovering && ($code <= $current['code']
                    || ($current['version'] !== '' && version_compare($version, $current['version'], '<=')))) {
                    throw ValidationException::withMessages(['apk' => 'The website already has this version or a newer one.']);
                }

                $path = $directory.'/'.$sha256.'.apk';
                if (!rename($temporary, $path)) {
                    throw new RuntimeException('Cannot install verified Android bytes.');
                }
                File::replace($directory.'/current.json', json_encode([
                    'sha256' => $sha256, 'version' => $version, 'code' => $code,
                ], JSON_THROW_ON_ERROR), 0640);

                return ['status' => 'published', 'version' => $version];
            });
        } finally {
            if (is_file($temporary)) {
                File::delete($temporary);
            }
        }
    }

    private function validVersion(mixed $version): bool
    {
        return is_string($version) && preg_match('/^\d{1,2}\.\d+\.\d+$/D', $version) === 1;
    }
}
