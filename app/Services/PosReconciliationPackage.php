<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipStream\CompressionMethod;
use ZipStream\ZipStream;

/** Packages the already sealed accounting report; never reevaluates live bills. */
final class PosReconciliationPackage
{
    /** Seconds to retry after another worker's lease, or 0 for a terminal attempt. */
    public static function build(string $id): int
    {
        $lease = (string) Str::uuid();
        $job = DB::transaction(function () use ($id, $lease) {
            $row = DB::table(PosReconciliationArchive::TABLE)->where('id', $id)->where('status', 'ready')
                ->where('expires_at', '>', now())->lockForUpdate()->first();
            if (!$row || in_array($row->package_status, ['ready', 'revoked'], true)) return null;
            if ($row->package_status === 'building' && $row->package_leased_at !== null) {
                $leaseEnds = \Carbon\CarbonImmutable::parse($row->package_leased_at)->addMinutes(15);
                if ($leaseEnds->isFuture()) {
                    // A killed worker cannot mark the lease failed. Do not
                    // consume its redelivery as a successful no-op.
                    return max(1, $leaseEnds->getTimestamp() - now()->getTimestamp() + 1);
                }
            }
            DB::table(PosReconciliationArchive::TABLE)->where('id', $id)->update([
                'package_status' => 'building', 'package_lease' => $lease, 'package_leased_at' => now(), 'updated_at' => now(),
            ]);

            return $row;
        });
        if (is_int($job)) return $job;
        if (!$job) return 0;
        if (!PosReconciliationArchive::authorized($job)) {
            self::update($id, $lease, ['package_status' => 'revoked']);
            return 0;
        }

        $disk = Storage::disk('local');
        $directory = PosReconciliationArchive::packageDirectory($id, $lease);
        try {
            $csv = PosReconciliationArchive::file($id);
            $typed = PosReconciliationArchive::typedFile($id);
            if (!is_file($csv) || hash_file('sha256', $csv) !== $job->sha256
                || !is_file($typed) || hash_file('sha256', $typed) !== $job->typed_sha256) {
                throw new \UnexpectedValueException('The package inputs no longer match the sealed reconciliation.');
            }
            if (!$disk->makeDirectory($directory)) throw new \RuntimeException('Cannot prepare reconciliation package.');
            $absolute = $disk->path($directory);
            $workbook = PosReconciliationWorkbook::build($typed, $absolute, (int) $job->completed_rows);
            $xlsx = self::integrity($workbook);

            $manifest = PosReconciliationArchive::manifest($job) + ['workbook' => $xlsx];
            $package = $absolute.'/reconciliation.zip';
            $out = fopen($package, 'xb');
            if (!$out) throw new \RuntimeException('Cannot seal ZIP export.');
            try {
                $zip = new ZipStream(outputStream: $out, defaultCompressionMethod: CompressionMethod::STORE, sendHttpHeaders: false);
                $zip->addFile('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
                $baseName = match ($job->source) { 'sales', 'fbr-sales' => 'sales', 'pra-tax', 'fbr-tax' => 'tax-report', 'hotel-folio' => 'hotel-invoices', 'di-wht' => 'di-wht', 'di-annual' => 'di-annual', default => 'reconciliation' };
                $zip->addFileFromPath($baseName.'.csv', $csv);
                $zip->addFileFromPath($baseName.'.xlsx', $workbook);
                $zip->finish();
                if (!fflush($out)) throw new \RuntimeException('Cannot flush complete ZIP export.');
            } finally {
                fclose($out);
            }

            if (!PosReconciliationArchive::authorized($job)) {
                $disk->deleteDirectory($directory);
                self::update($id, $lease, ['package_status' => 'revoked']);
                return 0;
            }
            if (self::update($id, $lease, [
                'package_status' => 'ready', 'package_files' => json_encode(['zip' => self::integrity($package), 'xlsx' => $xlsx], JSON_THROW_ON_ERROR),
            ]) !== 1) {
                $disk->deleteDirectory($directory);
            }
        } catch (\Throwable $error) {
            $disk->deleteDirectory($directory);
            self::update($id, $lease, ['package_status' => 'failed']);
            throw $error;
        }
        return 0;
    }

    private static function integrity(string $path): array
    {
        clearstatcache(true, $path);
        $size = filesize($path);
        $hash = hash_file('sha256', $path);
        if (!$size || !$hash) throw new \RuntimeException('Reconciliation package bytes were not fully sealed.');

        return ['bytes' => $size, 'sha256' => $hash];
    }

    private static function update(string $id, string $lease, array $values): int
    {
        return DB::table(PosReconciliationArchive::TABLE)->where('id', $id)->where('status', 'ready')
            ->where('package_status', 'building')->where('package_lease', $lease)->where('expires_at', '>', now())
            ->update($values + ['updated_at' => now()]);
    }
}
