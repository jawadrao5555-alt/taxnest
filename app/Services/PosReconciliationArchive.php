<?php

namespace App\Services;

use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Private, expiring artifacts of already authorized reconciliation aggregates. */
final class PosReconciliationArchive
{
    public const TABLE = 'pos_reconciliation_archives';
    private const CHUNK_ROWS = 1000;
    private const CAPTURE_IDLE_MINUTES = 15;

    private static function disk()
    {
        return Storage::disk('local');
    }

    public static function directory(string $id): string
    {
        if (!Str::isUuid($id)) {
            throw new \InvalidArgumentException('Invalid reconciliation archive ID.');
        }

        return 'pos-reconciliation-archives/'.$id;
    }

    public static function file(string $id, ?int $part = null): string
    {
        return self::disk()->path(self::directory($id).'/'.($part === null ? 'report.csv' : 'part-'.$part.'.csv'));
    }

    /**
     * The worker has no authenticated browser session. Revalidate the exact
     * actor/branch from the capture instead of impersonating or trusting an
     * old job ticket. The download additionally compares the active branch.
     */
    public static function scopeKey(Company $company, User $actor, ?int $branch): ?string
    {
        // Long-lived queue workers must not reuse subscription/add-on decisions.
        PosFeatureService::flushGateCaches();
        if ($company->product_type !== 'pos' || !$actor->is_active || (int) $actor->company_id !== (int) $company->id
            || $actor->posCustomAllows('reports') === false || !PosFeatureService::planAllows($company, 'reports_enabled')
            || !app(BranchContextService::class)->canReadReportBranch($actor, $branch)) {
            return null;
        }

        return hash('sha256', json_encode([$company->id, $actor->id, $branch, $actor->role, $actor->pos_role,
            $actor->posBillingScope(), $actor->posBillingScopeIsDerived(), $actor->posHidesLocalStream(),
            $actor->isPosAdmin(), $actor->isPosCashier(), PosFeatureService::planAllows($company, 'analytics_enabled')], JSON_THROW_ON_ERROR));
    }

    public static function diScopeKey(Company $company, User $actor, string $source, string $status): ?string
    {
        // CompanyIsolation + CheckCompanyApproval, restricted to the explicit
        // DI product for persisted customer data. Canonical DI reports are
        // company-wide, irrespective of the active branch widget.
        if ($company->product_type !== 'di' || $company->company_status !== 'active'
            || in_array($company->status, ['pending', 'suspended', 'rejected'], true)
            || (!$company->onboarding_completed && !$company->is_internal_account)
            || !$actor->is_active || (int) $actor->company_id !== (int) $company->id
            || !in_array($source, ['di-wht', 'di-annual'], true)
            || !in_array($status, ['production', 'draft'], true)) {
            return null;
        }
        return hash('sha256', json_encode([$source, $status, $company->id, $actor->id, $actor->role], JSON_THROW_ON_ERROR));
    }

    public static function hotelScopeKey(Company $company, User $actor, ?int $branch): ?string
    {
        if (in_array($company->status, ['suspended', 'rejected', 'pending'], true)
            || !HotelAccessService::canFrontDesk($actor)) return null;
        $base = self::scopeKey($company, $actor, $branch);
        if ($base === null || !PosFeatureService::moduleAvailable($company, 'rooms')) return null;

        return hash('sha256', 'hotel-folio:'.$base);
    }

    public static function fbrSalesScopeKey(Company $company, User $actor, ?int $branch, ?int $explicitBranch, string $source = 'fbr-sales', bool $persistedArchive = false): ?string
    {
        PosFeatureService::flushGateCaches();
        if (!in_array($source, ['fbr-sales', 'fbr-tax'], true) || $company->product_type !== 'fbrpos' || !$company->fbr_pos_enabled || $company->isLocalCollectionPilot() ||
            in_array($company->status, ['suspended', 'rejected', 'pending'], true) ||
            !$actor->is_active || (int) $actor->company_id !== (int) $company->id ||
            !PosFeatureService::moduleRelevant($company, 'reports_enabled') ||
            !PosFeatureService::planAllows($company, 'reports_enabled')) {
            return null;
        }

        $branches = app(BranchContextService::class);
        if (!$branches->canReadReportBranch($actor, $branch, $persistedArchive) ||
            ($explicitBranch !== null && !$branches->canReadReportBranch($actor, $explicitBranch, $persistedArchive))) {
            return null;
        }

        return hash('sha256', json_encode([$source, $company->id, $actor->id, $branch, $explicitBranch,
            $actor->role, $actor->pos_role], JSON_THROW_ON_ERROR));
    }

    /** @param iterable<array>|callable $rows */
    public static function capture(array $scope, iterable|callable $rows): string
    {
        $id = self::reserve($scope, 'capturing');
        self::writeCapture($id, $rows, 'capturing');
        return $id;
    }

    public static function supportsQueuedDiCapture(): bool
    {
        return config('queue.di_archive_background_capture')
            && self::configuredCaptureQueue(\App\Jobs\CaptureDiReportArchive::CAPTURE_TIMEOUT);
    }

    public static function supportsQueuedFbrCapture(): bool
    {
        return config('queue.fbr_archive_background_capture')
            && self::configuredCaptureQueue(\App\Jobs\CaptureFbrReportArchive::CAPTURE_TIMEOUT);
    }

    private static function configuredCaptureQueue(int $captureTimeout): bool
    {
        $connection = config('queue.default');
        $driver = config("queue.connections.{$connection}.driver");
        $database = config("queue.connections.{$connection}.connection");

        return $driver === 'database'
            && ($database ?: config('database.default')) === DB::getDefaultConnection()
            && (int) config("queue.connections.{$connection}.retry_after") > $captureTimeout;
    }

    /** Enqueue durably in the same database transaction as archive admission. */
    public static function queueDiCapture(array $scope): string
    {
        abort_unless(self::supportsQueuedDiCapture() && in_array($scope['source'], ['di-wht', 'di-annual'], true), 503);
        return self::queueCapture($scope, \App\Jobs\CaptureDiReportArchive::class);
    }

    public static function queueFbrCapture(array $scope): string
    {
        abort_unless(self::supportsQueuedFbrCapture() && in_array($scope['source'], ['fbr-sales', 'fbr-tax'], true), 503);
        return self::queueCapture($scope, \App\Jobs\CaptureFbrReportArchive::class);
    }

    private static function queueCapture(array $scope, string $jobClass): string
    {
        $connection = config('queue.default');

        return self::reserve($scope, 'queued', static function (string $id) use ($connection, $jobClass): void {
            \Illuminate\Support\Facades\Queue::connection($connection)->push(
                (new $jobClass($id))->onConnection($connection)->beforeCommit()
            );
        });
    }

    private static function reserve(array $scope, string $status, ?callable $enqueue = null): string
    {
        $id = (string) Str::uuid();
        DB::transaction(function () use ($id, $scope, $status, $enqueue) {
            // Serialize per-person admission; limits concurrent work, not the
            // number of selected invoices or reconciliation rows.
            $actor = DB::table('users')->where('id', $scope['actor_id'])->where('company_id', $scope['company_id'])
                ->lockForUpdate()->first();
            abort_if($status === 'queued' && !$actor, 403);
            $existing = DB::table(self::TABLE)->where('company_id', $scope['company_id'])->where('actor_id', $scope['actor_id'])
                ->whereIn('status', ['capturing', 'queued', 'building'])->where('expires_at', '>', now())->lockForUpdate()->first();
            if ($existing) {
                abort_if($existing->status !== 'capturing' || !self::abandonedCapture($existing),
                    409, 'A reconciliation archive is already being prepared.');
                // Fence the old request before admitting a fresh snapshot. Its
                // unsealed files are private and pruned at expiration, not reused.
                DB::table(self::TABLE)->where('id', $existing->id)->where('status', 'capturing')
                    ->update(['status' => 'failed', 'updated_at' => now()]);
            }
            DB::table(self::TABLE)->insert($scope + ['id' => $id, 'status' => $status,
                'created_at' => now(), 'updated_at' => now(), 'expires_at' => now()->addHours(6)]);
            if ($enqueue !== null) $enqueue($id);
        });

        return $id;
    }

    /** Exclusive private storage lock also covers retries after abrupt process death. */
    public static function processQueuedReport(string $id, array $sources, callable $work): bool
    {
        $report = DB::table(self::TABLE)->where('id', $id)->whereIn('source', $sources)
            ->where('status', 'queued')->where('expires_at', '>', now())->first();
        if (!$report) return true;

        if (!self::disk()->makeDirectory(self::directory($id))) {
            throw new \RuntimeException('Cannot prepare private reconciliation storage.');
        }
        $lock = fopen(self::disk()->path(self::directory($id).'/capture.lock'), 'c');
        if (!$lock) throw new \RuntimeException('Cannot lock reconciliation capture.');
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) return false;
            // Read again after acquiring the lock. Another worker may have sealed it.
            $report = DB::table(self::TABLE)->where('id', $id)->whereIn('source', $sources)
                ->where('status', 'queued')->where('expires_at', '>', now())->first();
            if ($report) $work($report);
            return true;
        } finally {
            fclose($lock);
        }
    }

    public static function captureQueuedReport(object $report, callable $rows): void
    {
        $id = $report->id;
        if (!self::authorized($report)) {
            self::finishQueuedReport($report, 'revoked');
            return;
        }
        // Never continue a dead worker's database snapshot. Discard only its
        // unpublished spool and recapture the complete report on a new snapshot.
        foreach ([self::file($id), self::typedFile($id)] as $path) {
            foreach ([$path, $path.'.tmp'] as $spool) {
                if (is_file($spool) && !unlink($spool)) {
                    throw new \RuntimeException('Cannot reset incomplete reconciliation snapshot.');
                }
            }
        }
        self::writeCapture($id, $rows, 'queued', $report);
    }

    public static function finishQueuedReport(object $report, string $status): void
    {
        DB::table(self::TABLE)->where('id', $report->id)->where('status', 'queued')
            ->where('source', $report->source)->update(['status' => $status, 'updated_at' => now()]);
    }

    private static function writeCapture(string $id, iterable|callable $rows, string $status, ?object $scope = null): void
    {
        $path = self::file($id);
        $typed = self::typedFile($id);
        try {
            if (!self::disk()->makeDirectory(self::directory($id))) {
                throw new \RuntimeException('Cannot prepare private reconciliation storage.');
            }
            $out = fopen($path.'.tmp', 'x+b');
            if (!$out) throw new \RuntimeException('Cannot write reconciliation archive.');
            $typedOut = fopen($typed.'.tmp', 'xb');
            if (!$typedOut) {
                fclose($out);
                throw new \RuntimeException('Cannot write reconciliation workbook source.');
            }
            $count = 0;
            try {
                $emit = function (array $row) use ($out, $typedOut, &$count) {
                    if (fputcsv($out, $row, ',', '"', '') === false) {
                        throw new \RuntimeException('Cannot write complete report archive.');
                    }
                    $json = json_encode($row, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)."\n";
                    if (fwrite($typedOut, $json) !== strlen($json)) throw new \RuntimeException('Incomplete workbook source.');
                    ++$count;
                };
                if (is_callable($rows)) {
                    $rows($emit);
                } else {
                    foreach ($rows as $row) $emit($row);
                }
                if (!fflush($typedOut)) throw new \RuntimeException('Cannot seal workbook source.');
                $size = ftell($out);
                if ($size === false || !fflush($out) || ($size > 0
                    && (fseek($out, -1, SEEK_END) !== 0 || fread($out, 1) !== "\n"))) {
                    throw new \RuntimeException('Cannot seal reconciliation archive.');
                }
            } finally {
                fclose($out);
                fclose($typedOut);
            }
            $hash = hash_file('sha256', $path.'.tmp');
            $typedHash = hash_file('sha256', $typed.'.tmp');
            if ($hash === false || $typedHash === false || !rename($path.'.tmp', $path) || !rename($typed.'.tmp', $typed)) {
                throw new \RuntimeException('Cannot seal reconciliation archive.');
            }
            if ($scope !== null && !self::authorized($scope)) {
                self::finishQueuedReport($scope, 'revoked');
                foreach ([$path, $typed] as $spool) {
                    if (is_file($spool)) unlink($spool);
                }
                return;
            }
            $sealed = DB::table(self::TABLE)->where('id', $id)->where('status', $status)->where('expires_at', '>', now())->update([
                'status' => 'building', 'size' => $size, 'sha256' => $hash,
                'expected_rows' => $count, 'typed_sha256' => $typedHash, 'updated_at' => now(),
            ]);
            if ($sealed !== 1) throw new \RuntimeException('Reconciliation archive capture expired.');
        } catch (\Throwable $error) {
            if ($status === 'capturing') {
                self::disk()->deleteDirectory(self::directory($id));
                DB::table(self::TABLE)->where('id', $id)->where('status', 'capturing')
                    ->update(['status' => 'failed', 'updated_at' => now()]);
            }
            throw $error;
        }
    }

    private static function abandonedCapture(object $job): bool
    {
        $idleBefore = now()->subMinutes(self::CAPTURE_IDLE_MINUTES)->getTimestamp();
        if (\Carbon\CarbonImmutable::parse($job->updated_at)->getTimestamp() > $idleBefore) {
            return false;
        }
        // Row writes can run inside a consistent-read transaction, so only
        // private spool activity, not uncommitted DB heartbeats, extends this
        // provisional capture. On uncertainty, preserve the active request.
        foreach ([self::file($job->id), self::typedFile($job->id)] as $sealed) {
            foreach ([$sealed.'.tmp', $sealed] as $path) {
                clearstatcache(true, $path);
                if (!is_file($path)) continue;
                $modified = @filemtime($path);
                if ($modified === false || $modified > $idleBefore) return false;
            }
        }

        return true;
    }

    /** Worker or authenticated manual retry. Returns whether there is more work. */
    public static function advance(string $id): bool
    {
        try {
            return DB::transaction(function () use ($id) {
                $job = DB::table(self::TABLE)->where('id', $id)->where('expires_at', '>', now())->lockForUpdate()->first();
                if (!$job || $job->status !== 'building') return false;

                if (!self::authorized($job)) {
                    DB::table(self::TABLE)->where('id', $id)->update(['status' => 'revoked', 'updated_at' => now()]);
                    return false;
                }

                $path = self::file($id);
                clearstatcache(true, $path);
                if (!is_file($path) || filesize($path) !== (int) $job->size) {
                    throw new \UnexpectedValueException('Stored reconciliation CSV no longer matches its recorded size.');
                }

                // Part offsets only advance after an atomic file rename. If a
                // worker dies before the DB commit, the retry replaces the same
                // unrecorded part with the same source bytes.
                $parts = json_decode($job->parts ?? '[]', true, flags: JSON_THROW_ON_ERROR);
                $count = 0;
                $start = (int) $job->offset;
                $end = $start;
                if ($start < (int) $job->size) {
                    $number = count($parts) + 1;
                    $partPath = self::file($id, $number);
                    $in = fopen($path, 'rb');
                    if (!$in) throw new \RuntimeException('Cannot read reconciliation export.');
                    try {
                        if (fseek($in, $start) !== 0) throw new \RuntimeException('Invalid reconciliation offset.');
                        while ($count < self::CHUNK_ROWS && ftell($in) < (int) $job->size) {
                            if (fgetcsv($in, null, ',', '"', '') === false) {
                                throw new \RuntimeException('Incomplete reconciliation CSV record.');
                            }
                            ++$count;
                        }
                        $end = ftell($in);
                        if ($end === false || $end <= $start || fseek($in, $start) !== 0) {
                            throw new \RuntimeException('Incomplete reconciliation CSV part.');
                        }
                        $out = fopen($partPath.'.tmp', 'wb');
                        if (!$out) throw new \RuntimeException('Cannot prepare reconciliation part.');
                        try {
                            if (stream_copy_to_stream($in, $out, $end - $start) !== $end - $start || !fflush($out)) {
                                throw new \RuntimeException('Cannot write complete reconciliation part.');
                            }
                        } finally {
                            fclose($out);
                        }
                    } finally {
                        fclose($in);
                    }
                    $hash = hash_file('sha256', $partPath.'.tmp');
                    if ($hash === false || !rename($partPath.'.tmp', $partPath)) {
                        throw new \RuntimeException('Cannot seal reconciliation part.');
                    }
                    $parts[] = ['part' => $number, 'first_record' => (int) $job->completed_rows + 1,
                        'records' => $count, 'bytes' => $end - $start, 'sha256' => $hash];
                }

                $records = (int) $job->completed_rows + $count;
                $ready = $end === (int) $job->size;
                if ($records > (int) $job->expected_rows || ($ready && ($records !== (int) $job->expected_rows
                    || hash_file('sha256', $path) !== $job->sha256))) {
                    throw new \UnexpectedValueException('Reconciliation output did not match the captured record count or checksum.');
                }

                DB::table(self::TABLE)->where('id', $id)->update([
                    'status' => $ready ? 'ready' : 'building', 'offset' => $end, 'completed_rows' => $records,
                    'parts' => json_encode($parts, JSON_THROW_ON_ERROR), 'updated_at' => now(),
                ]);

                return !$ready;
            });
        } catch (\UnexpectedValueException $error) {
            DB::table(self::TABLE)->where('id', $id)->where('status', 'building')->update([
                'status' => 'failed', 'updated_at' => now(),
            ]);
            throw $error;
        }
    }

    public static function authorized(object $job): bool
    {
        $company = Company::find($job->company_id);
        $actor = User::where('company_id', $job->company_id)->find($job->actor_id);
        $branch = $job->branch_id === null ? null : (int) $job->branch_id;
        $filters = json_decode($job->filters ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        $explicitBranch = isset($filters['branch_id']) ? (int) $filters['branch_id'] : null;
        $currentScope = !$company || !$actor ? null : match ($job->source) {
            'fbr-sales', 'fbr-tax' => self::fbrSalesScopeKey($company, $actor, $branch, $explicitBranch, $job->source, persistedArchive: true),
            'hotel-folio' => self::hotelScopeKey($company, $actor, $branch),
            'di-wht', 'di-annual' => self::diScopeKey($company, $actor, $job->source, $job->tab),
            'sales', 'pra-tax', 'reconciliation' => self::scopeKey($company, $actor, $branch),
            default => null,
        };

        return $currentScope !== null && hash_equals($job->scope_key, $currentScope);
    }

    public static function typedFile(string $id): string
    {
        return self::disk()->path(self::directory($id).'/typed.ndjson');
    }

    public static function packageDirectory(string $id, string $lease): string
    {
        if (!Str::isUuid($lease)) throw new \InvalidArgumentException('Invalid reconciliation package lease.');

        return self::directory($id).'/package-'.$lease;
    }

    public static function manifest(object $report): array
    {
        return [
            'format_version' => 1, 'archive_id' => $report->id, 'status' => $report->status, 'source' => $report->source,
            'source_basis' => match ($report->source) {
                'sales' => 'Only sales rows allowed by the selected tab and scope. Deleted detail is not reconstructed.',
                'di-wht' => 'DI withholding report grouped by the selected party view; production and drafts are separate.',
                'di-annual' => 'DI annual report by month and optional party; production and drafts are separate.',
                'hotel-folio' => 'Hotel invoice and stay report; payment figures repeat by stay and exclude deposits.',
                'fbr-tax' => 'Standalone FBR POS rate and status summary only; not a list of invoices.',
                'fbr-sales' => 'Standalone FBR POS sales report scope; no archived rows reconstructed.',
                'pra-tax' => 'Only tax detail rows within the selected stream, branch and exact saved rate filters.',
                default => 'Surviving/archived rows and retained deletion aggregates, with known historical gaps disclosed.',
            },
            'filters' => json_decode($report->filters ?? '[]', true, flags: JSON_THROW_ON_ERROR),
            'scope' => ['company_id' => $report->company_id, 'actor_id' => $report->actor_id,
                'branch_id' => $report->branch_id, 'tab' => $report->tab, 'cashier' => $report->cashier_scope,
                'from' => $report->date_from, 'to' => $report->date_to],
            'captured_at' => $report->created_at, 'expires_at' => $report->expires_at,
            'source_complete' => (bool) $report->source_complete, 'disclosed_history_gaps' => (int) $report->gap_count,
            'records' => (int) $report->completed_rows, 'bytes' => (int) $report->size, 'sha256' => $report->sha256,
            'parts' => json_decode($report->parts ?? '[]', true, flags: JSON_THROW_ON_ERROR),
            'part_usage' => 'Byte-exact CSV segments in manifest order; only part one contains the document header.',
        ];
    }

    public static function prune(): void
    {
        $ids = DB::table(self::TABLE)->where('expires_at', '<=', now())->orderBy('expires_at')->limit(100)->pluck('id');
        foreach ($ids as $id) {
            DB::transaction(function () use ($id) {
                $job = DB::table(self::TABLE)->where('id', $id)->where('expires_at', '<=', now())->lockForUpdate()->first();
                if (!$job) return;
                $dir = self::directory($job->id);
                if (self::disk()->directoryExists($dir) && !self::disk()->deleteDirectory($dir)) {
                    return;
                }
                DB::table(self::TABLE)->where('id', $job->id)->delete();
            });
        }
    }
}
