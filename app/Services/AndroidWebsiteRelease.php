<?php

namespace App\Services;

use App\Models\SystemSetting;
use App\Support\TaxNestDownloads;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** One atomic Android website manifest; staged bytes are never public. */
final class AndroidWebsiteRelease
{
    public const MAX_BYTES = 32 * 1024 * 1024;
    private const ROOT = 'android-website-v2';

    private function root(): string
    {
        return Storage::disk('local')->path(self::ROOT);
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['release' => $message]);
    }

    private function describe(mixed $row): array
    {
        if (!is_array($row) || !is_string($row['sha256'] ?? null)
            || !preg_match('/^[a-f0-9]{64}$/D', $row['sha256'])
            || !is_string($row['version'] ?? null) || !preg_match('/^\d{1,2}\.\d+\.\d+$/D', $row['version'])
            || !is_int($row['code'] ?? null) || $row['code'] < 1 || $row['code'] > 2100000000
            || !is_int($row['size'] ?? null) || $row['size'] < 1 || $row['size'] > self::MAX_BYTES) {
            $this->invalid('Invalid Android artifact identity.');
        }

        return ['sha256' => $row['sha256'], 'version' => $row['version'], 'code' => $row['code'], 'size' => $row['size']];
    }

    private function manifest(string $sourceSha, int $buildRun, array $apps): array
    {
        if (!preg_match('/^[a-f0-9]{40}$/D', $sourceSha) || $buildRun < 1
            || count($apps) !== count(TaxNestDownloads::ANDROID)
            || array_diff_key(TaxNestDownloads::ANDROID, $apps)) {
            $this->invalid('A website publication requires an exact seven-app build manifest.');
        }
        $entries = [];
        foreach (TaxNestDownloads::ANDROID as $app => $_) $entries[$app] = $this->describe($apps[$app]);
        $identity = ['source_sha' => $sourceSha, 'build_run_id' => $buildRun, 'apps' => $entries];

        return ['batch' => hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR))] + $identity;
    }

    private function blob(string $sha): string
    {
        return $this->root().'/blobs/'.$sha.'.apk';
    }

    private function verifyBytes(string $app, string $path, array $entry): void
    {
        clearstatcache(true, $path);
        if (!is_file($path) || filesize($path) !== $entry['size']
            || !hash_equals($entry['sha256'], (string) hash_file('sha256', $path))) {
            $this->invalid('Android artifact is missing, truncated, or has a different checksum.');
        }
        $info = ApkManifestReader::read($path);
        if (($info['package'] ?? null) !== TaxNestDownloads::ANDROID[$app][2]
            || ($info['versionName'] ?? null) !== $entry['version']
            || (int) ($info['versionCode'] ?? 0) !== $entry['code']) {
            $this->invalid('Android package or version does not match the approved entry.');
        }
    }

    /** @param resource $input */
    public function stage(string $app, $input, array $metadata): array
    {
        abort_unless(isset(TaxNestDownloads::ANDROID[$app]), 404);
        $entry = $this->describe($metadata);
        $directory = $this->root().'/blobs';
        File::ensureDirectoryExists($directory, 0750);
        $temporary = tempnam($directory, '.incoming-');
        if ($temporary === false) throw new RuntimeException('Cannot stage APK.');
        try {
            $output = fopen($temporary, 'wb');
            if ($output === false) throw new RuntimeException('Cannot open staged APK.');
            try {
                if (stream_copy_to_stream($input, $output, self::MAX_BYTES + 1) !== $entry['size']
                    || !fflush($output) || !fsync($output)) {
                    $this->invalid('Incomplete Android upload.');
                }
            } finally {
                fclose($output);
            }
            $this->verifyBytes($app, $temporary, $entry);
            $path = $this->blob($entry['sha256']);
            // Hard-link is an exclusive publish of immutable bytes. It cannot
            // replace an earlier object when same-content uploads race.
            if (@link($temporary, $path)) return ['status' => 'staged'] + $entry;
            $this->verifyBytes($app, $path, $entry);

            return ['status' => 'already_staged'] + $entry;
        } finally {
            @unlink($temporary);
        }
    }

    /** Return one coherent manifest or fail closed if a published pointer is invalid. */
    public function snapshot(?string $batch = null): ?array
    {
        $pointer = $this->root().'/current.json';
        $current = is_file($pointer) ? $this->readManifest($pointer) : null;
        if ($batch === null || ($current !== null && $current['batch'] === $batch)) return $current;
        abort_unless(preg_match('/^[a-f0-9]{64}$/D', $batch), 404);
        $published = $this->root().'/published/'.$batch.'.json';
        abort_unless(is_file($published), 404);
        $archive = $this->readManifest($published);
        abort_unless(hash_equals($batch, $archive['batch']), 404);

        return $archive;
    }

    private function readManifest(string $path): array
    {
        $saved = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($saved) || !is_string($saved['source_sha'] ?? null) || !is_int($saved['build_run_id'] ?? null)
            || !is_array($saved['apps'] ?? null) || !is_string($saved['batch'] ?? null)) {
            throw new RuntimeException('Invalid published Android manifest.');
        }
        try {
            $actual = $this->manifest($saved['source_sha'], $saved['build_run_id'], $saved['apps']);
        } catch (ValidationException $error) {
            throw new RuntimeException('Invalid published Android manifest.', 0, $error);
        }
        if (!hash_equals($actual['batch'], $saved['batch'])) throw new RuntimeException('Invalid Android manifest identity.');

        return $actual;
    }

    public function legacy(string $app): array
    {
        [$setting, $filename] = TaxNestDownloads::ANDROID[$app];
        $path = public_path('downloads/'.$filename);
        $configured = trim((string) SystemSetting::get($setting, ''));

        return [
            'path' => $path, 'filename' => $filename, 'sha256' => null, 'batch' => null,
            'version' => ApkManifestReader::advertisedVersion($configured, $path),
            'code' => (int) (ApkManifestReader::read($path)['versionCode'] ?? 0),
            'visible' => $configured !== '' && is_file($path),
        ];
    }

    public function resolved(string $app, ?array $snapshot): array
    {
        abort_unless(isset(TaxNestDownloads::ANDROID[$app]), 404);
        if ($snapshot === null) return $this->legacy($app);
        $entry = $snapshot['apps'][$app];
        $path = $this->blob($entry['sha256']);
        if (!is_file($path) || filesize($path) !== $entry['size']) {
            throw new RuntimeException('Published Android bytes are unavailable.');
        }

        return $entry + ['path' => $path, 'filename' => TaxNestDownloads::ANDROID[$app][1],
            'visible' => true, 'batch' => $snapshot['batch']];
    }

    public function activate(string $sourceSha, int $buildRun, array $apps): array
    {
        $next = $this->manifest($sourceSha, $buildRun, $apps);
        $root = $this->root();
        File::ensureDirectoryExists($root, 0750);
        $lock = fopen($root.'/activation.lock', 'c');
        if ($lock === false) throw new RuntimeException('Cannot open Android activation lock.');
        try {
            if (!flock($lock, LOCK_EX)) throw new RuntimeException('Cannot lock Android activation.');
            // Recheck both byte identity and monotonic versions in the same
            // lock. No public pointer moves until all seven entries pass.
            $previous = $this->snapshot();
            foreach ($next['apps'] as $app => $entry) {
                $this->verifyBytes($app, $this->blob($entry['sha256']), $entry);
                $old = $previous['apps'][$app] ?? $this->legacy($app);
                if ($previous === null && is_file($old['path'])) {
                    $identity = ApkManifestReader::read($old['path']);
                    if (!$identity || !is_string($identity['versionName'] ?? null) || $old['code'] < 1) {
                        $this->invalid('Existing Android APK identity cannot be proved.');
                    }
                    $old['version'] = $identity['versionName'];
                    $old['sha256'] = (string) hash_file('sha256', $old['path']);
                }
                if ($entry['code'] === $old['code'] && $entry['version'] === $old['version']) {
                    if ($old['sha256'] !== $entry['sha256']) {
                        $this->invalid('Published version bytes are immutable. Increase both version and version code.');
                    }
                } elseif ($entry['code'] <= $old['code'] || ($old['code'] > 0
                    && $old['version'] !== '' && version_compare($entry['version'], $old['version'], '<='))) {
                    $this->invalid('Publication would downgrade at least one Android app.');
                }
            }
            if (($previous['batch'] ?? null) === $next['batch']) return ['status' => 'already_current'] + $next;
            if ($previous !== null) {
                File::ensureDirectoryExists($root.'/published', 0750);
                // Save the already public manifest before replacing it so an
                // in-flight pinned download survives activation or a crash.
                $this->writeManifest($root.'/published/'.$previous['batch'].'.json', $previous);
            }
            $this->writeManifest($root.'/current.json', $next);

            return ['status' => 'published'] + $next;
        } finally {
            fclose($lock);
        }
    }

    private function writeManifest(string $path, array $manifest): void
    {
        $directory = dirname($path);
        $temporary = tempnam($directory, '.manifest-');
        if ($temporary === false) throw new RuntimeException('Cannot stage Android manifest.');
        try {
            // tempnam can fall back to a different filesystem. Never replace
            // an active pointer with a copy+unlink or a partially written file.
            if (dirname($temporary) !== realpath($directory)) {
                throw new RuntimeException('Android manifest requires same-filesystem activation.');
            }
            $json = json_encode($manifest, JSON_THROW_ON_ERROR);
            $file = fopen($temporary, 'wb');
            if ($file === false) throw new RuntimeException('Cannot write Android manifest.');
            try {
                if (fwrite($file, $json) !== strlen($json) || !fflush($file) || !fsync($file)) {
                    throw new RuntimeException('Could not seal the complete Android manifest.');
                }
            } finally {
                fclose($file);
            }
            if (!chmod($temporary, 0640) || !rename($temporary, $path)) {
                throw new RuntimeException('Could not activate the Android manifest.');
            }
        } finally {
            if (is_file($temporary)) @unlink($temporary);
        }
    }

}
