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
    public const LEASE_MINUTES = 15;

    /** Register one durable request. Replace only a retryable or abandoned request. */
    public static function request(string $id, ?string $request = null, bool $adoptLegacy = false): ?string
    {
        $request ??= (string) Str::uuid();

        return DB::transaction(function () use ($id, $request, $adoptLegacy) {
            $row = self::open($id)->lockForUpdate()->first();
            if (!$row || in_array($row->package_status, ['ready', 'revoked'], true)) return null;
            if ($row->package_request_id === $request) return $request;
            if ($adoptLegacy && $row->package_request_id === null && $row->package_status === 'building') {
                // A pre-migration worker may still hold the old lease. Adopt
                // its legacy job without stealing that specific attempt.
                self::open($id)->update(['package_request_id' => $request]);
                return $request;
            }
            if (in_array($row->package_status, ['queued', 'building'], true) && self::secondsUntilStale($row) > 0) {
                return null;
            }
            self::open($id)->update([
                'package_status' => 'queued', 'package_request_id' => $request, 'package_attempt' => 0,
                'package_lease' => null, 'package_leased_at' => now(), 'updated_at' => now(),
            ]);

            return $request;
        });
    }

    /** Acquire an attempt-specific fence, return a retry delay, or discard an obsolete job. */
    public static function claim(string $id, string $request, int $attempt): array|int|null
    {
        return DB::transaction(function () use ($id, $request, $attempt) {
            $row = self::open($id)->lockForUpdate()->first();
            if (!$row || $row->package_request_id !== $request || !in_array($row->package_status, ['queued', 'building', 'failed'], true)
                || $attempt <= (int) $row->package_attempt) return null;
            if ($row->package_status === 'building' && ($delay = self::secondsUntilStale($row)) > 0) return $delay;
            $lease = (string) Str::uuid();
            self::open($id)->update([
                'package_status' => 'building', 'package_lease' => $lease, 'package_attempt' => $attempt,
                'package_leased_at' => now(), 'updated_at' => now(),
            ]);

            return [$row, $lease];
        });
    }

    /** Queued or abandoned work becomes retryable; never overwrite another request/attempt or sealed output. */
    public static function failRequest(string $id, string $request, int $attempt): void
    {
        DB::transaction(function () use ($id, $request, $attempt) {
            $row = self::open($id)->lockForUpdate()->first();
            if (!$row || $row->package_request_id !== $request || (int) $row->package_attempt > $attempt
                || !in_array($row->package_status, ['queued', 'building'], true)) return;
            // An exhausted redelivery can run before the abandoned lease
            // expires. Fence that request immediately; a late worker cannot publish.
            self::open($id)->update([
                'package_status' => 'failed', 'package_request_id' => null,
                'package_lease' => null, 'package_leased_at' => null, 'updated_at' => now(),
            ]);
        });
    }

    private static function secondsUntilStale(object $row): int
    {
        if ($row->package_leased_at === null) return 0;
        $until = \Carbon\CarbonImmutable::parse($row->package_leased_at)->addMinutes(self::LEASE_MINUTES);
        return $until->isFuture() ? max(1, $until->getTimestamp() - now()->getTimestamp() + 1) : 0;
    }

    private static function open(string $id): \Illuminate\Database\Query\Builder
    {
        return DB::table(PosReconciliationArchive::TABLE)->where('id', $id)->where('status', 'ready')->where('expires_at', '>', now());
    }

    /** Seconds to retry after another attempt's lease, or 0 for a terminal attempt. */
    public static function build(string $id, string $request, int $attempt): int
    {
        $claim = self::claim($id, $request, $attempt);
        if (is_int($claim)) return $claim;
        if ($claim === null) return 0;
        [$job, $lease] = $claim;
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
