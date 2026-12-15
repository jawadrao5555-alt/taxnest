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

    /** @param iterable<array> $rows */
    public static function capture(array $scope, iterable $rows): string
    {
        $id = (string) Str::uuid();
        DB::transaction(function () use ($id, $scope) {
            // Serialize per-person admission; limits concurrent work, not the
            // number of selected invoices or reconciliation rows.
            DB::table('users')->where('id', $scope['actor_id'])->where('company_id', $scope['company_id'])->lockForUpdate()->first();
            $existing = DB::table(self::TABLE)->where('company_id', $scope['company_id'])->where('actor_id', $scope['actor_id'])
                ->whereIn('status', ['capturing', 'building'])->where('expires_at', '>', now())->exists();
            abort_if($existing, 409, 'A reconciliation archive is already being prepared.');
            DB::table(self::TABLE)->insert($scope + ['id' => $id, 'status' => 'capturing',
                'created_at' => now(), 'updated_at' => now(), 'expires_at' => now()->addHours(6)]);
        });

        $path = self::file($id);
        try {
            if (!self::disk()->makeDirectory(self::directory($id))) {
                throw new \RuntimeException('Cannot prepare private reconciliation storage.');
            }
            $out = fopen($path.'.tmp', 'x+b');
            if (!$out) throw new \RuntimeException('Cannot write reconciliation archive.');
            $count = 0;
            try {
                foreach ($rows as $row) {
                    if (fputcsv($out, $row, ',', '"', '') === false) {
                        throw new \RuntimeException('Cannot write complete reconciliation archive.');
                    }
                    ++$count;
                }
                $size = ftell($out);
                if ($size === false || !fflush($out) || ($size > 0
                    && (fseek($out, -1, SEEK_END) !== 0 || fread($out, 1) !== "\n"))) {
                    throw new \RuntimeException('Cannot seal reconciliation archive.');
                }
            } finally {
                fclose($out);
            }
            $hash = hash_file('sha256', $path.'.tmp');
            if ($hash === false || !rename($path.'.tmp', $path)) {
                throw new \RuntimeException('Cannot seal reconciliation archive.');
            }
            $sealed = DB::table(self::TABLE)->where('id', $id)->where('status', 'capturing')->where('expires_at', '>', now())->update([
                'status' => 'building', 'size' => $size, 'sha256' => $hash,
                'expected_rows' => $count, 'updated_at' => now(),
            ]);
            if ($sealed !== 1) throw new \RuntimeException('Reconciliation archive capture expired.');
        } catch (\Throwable $error) {
            self::disk()->deleteDirectory(self::directory($id));
            DB::table(self::TABLE)->where('id', $id)->update(['status' => 'failed', 'updated_at' => now()]);
            throw $error;
        }

        return $id;
    }

    /** Worker or authenticated manual retry. Returns whether there is more work. */
    public static function advance(string $id): bool
    {
        try {
            return DB::transaction(function () use ($id) {
                $job = DB::table(self::TABLE)->where('id', $id)->where('expires_at', '>', now())->lockForUpdate()->first();
                if (!$job || $job->status !== 'building') return false;

                $company = Company::find($job->company_id);
                $actor = User::where('company_id', $job->company_id)->find($job->actor_id);
                $branch = $job->branch_id === null ? null : (int) $job->branch_id;
                $currentScope = $company && $actor ? self::scopeKey($company, $actor, $branch) : null;
                if ($currentScope === null || !hash_equals($job->scope_key, $currentScope)) {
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
