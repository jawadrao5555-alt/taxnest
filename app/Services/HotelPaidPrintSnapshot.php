<?php

namespace App\Services;

use App\Http\Controllers\HotelBillingController;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Expiring, encrypted PDF row facts captured from one authorized Hotel report snapshot. */
final class HotelPaidPrintSnapshot
{
    public const TABLE = 'hotel_paid_print_snapshots';
    private const LEASE_MINUTES = 15;

    private static function directory(string $id): string
    {
        if (!Str::isUuid($id)) throw new \InvalidArgumentException('Invalid Hotel print snapshot ID.');

        return 'hotel-paid-print-snapshots/'.$id;
    }

    public static function enqueue(array $scope, array $filters): string
    {
        $id = (string) Str::uuid();
        DB::transaction(function () use ($id, $scope, $filters) {
            DB::table('users')->where('id', $scope['actor_id'])->where('company_id', $scope['company_id'])->lockForUpdate()->first();
            abort_if(DB::table(self::TABLE)->where('company_id', $scope['company_id'])->where('actor_id', $scope['actor_id'])
                ->where(fn ($q) => $q->where('status', 'queued')->orWhere(fn ($w) => $w->where('status', 'capturing')
                    ->where('leased_at', '>', now()->subMinutes(self::LEASE_MINUTES))))->where('expires_at', '>', now())->exists(),
                409, 'A Hotel print snapshot is already being prepared.');
            DB::table(self::TABLE)->insert($scope + [
                'id' => $id, 'status' => 'queued', 'filters' => Crypt::encryptString(json_encode($filters, JSON_THROW_ON_ERROR)),
                'created_at' => now(), 'updated_at' => now(), 'expires_at' => now()->addHours(6),
            ]);
        });

        return $id;
    }

    /** Returns a delay for redelivery if another attempt still holds the lease. */
    public static function process(string $id): int
    {
        $lease = (string) Str::uuid();
        $job = DB::transaction(function () use ($id, $lease) {
            $record = DB::table(self::TABLE)->where('id', $id)->where('expires_at', '>', now())->lockForUpdate()->first();
            if (!$record || !in_array($record->status, ['queued', 'capturing'], true)) return null;
            if ($record->status === 'capturing' && $record->leased_at) {
                $expires = \Carbon\CarbonImmutable::parse($record->leased_at)->addMinutes(self::LEASE_MINUTES);
                $delay = $expires->getTimestamp() - now()->getTimestamp();
                if ($delay > 0) {
                    // The queue can redeliver after its visibility timeout,
                    // before this private spool's lease becomes reclaimable.
                    return $delay + 1;
                }
            }
            DB::table(self::TABLE)->where('id', $id)->update([
                'status' => 'capturing', 'lease_id' => $lease, 'leased_at' => now(), 'updated_at' => now(),
            ]);

            return $record;
        });
        if (is_int($job)) return $job;
        if ($job === null) return 0;

        $actor = self::authorizedActor($job);
        if (!$actor) {
            DB::table(self::TABLE)->where('id', $id)->where('lease_id', $lease)->update(['status' => 'revoked', 'updated_at' => now()]);
            return 0;
        }

        $disk = Storage::disk('local');
        $dir = self::attemptDirectory($id, $lease);
        $parts = $rows = 0;
        $integrity = [];
        try {
            if (!$disk->makeDirectory($dir)) throw new \RuntimeException('Cannot prepare private Hotel print storage.');
            $filters = json_decode(Crypt::decryptString($job->filters), true, flags: JSON_THROW_ON_ERROR);
            $manifest = app(HotelBillingController::class)->captureAuthorizedPaidPrint(
                $filters, $actor, $job->branch_id === null ? null : (int) $job->branch_id,
                function (array $page) use ($disk, $dir, &$parts, &$rows, &$integrity) {
                    if ($page === []) return;
                    if (count($page) > 250) throw new \LogicException('Unbounded Hotel print part.');
                    ++$parts;
                    $sealed = Crypt::encryptString(json_encode($page, JSON_THROW_ON_ERROR));
                    if (!$disk->put($dir.'/part-'.$parts.'.enc', $sealed, ['visibility' => 'private'])) {
                        throw new \RuntimeException('Hotel print part could not be saved in full.');
                    }
                    $rows += count($page);
                    $integrity[(string) $parts] = ['sha256' => hash('sha256', $sealed), 'rows' => count($page)];
                }
            );
            $expected = (int) ($manifest['summary']['total_invoices'] ?? 0)
                + (($manifest['bill_type'] ?? '') === 'returns' ? 0 : (int) ($manifest['summary']['return_count'] ?? 0));
            if ((int) $manifest['matched_rows'] !== $rows || $expected !== $rows) {
                throw new \RuntimeException('Hotel print snapshot did not match the authorized row count.');
            }
            $manifest['parts_integrity'] = $integrity;
            // The repeatable read has ended. Recheck current rights before
            // publishing; a role or branch change during capture invalidates it.
            if (!self::authorizedActor($job)) {
                $disk->deleteDirectory($dir);
                DB::table(self::TABLE)->where('id', $id)->where('lease_id', $lease)->update(['status' => 'revoked', 'updated_at' => now()]);
                return 0;
            }
            $updated = DB::table(self::TABLE)->where('id', $id)->where('status', 'capturing')->where('lease_id', $lease)
                ->where('expires_at', '>', now())->update(['status' => 'ready', 'parts' => $parts, 'rows' => $rows,
                    'manifest' => Crypt::encryptString(json_encode($manifest, JSON_THROW_ON_ERROR)), 'updated_at' => now()]);
            if ($updated !== 1) {
                $disk->deleteDirectory($dir);
            }
        } catch (\Throwable $error) {
            // A retry gets a new lease and captures a new whole snapshot. It
            // cannot combine partial rows from two different read snapshots.
            $disk->deleteDirectory($dir);
            DB::table(self::TABLE)->where('id', $id)->where('status', 'capturing')->where('lease_id', $lease)
                ->update(['status' => 'queued', 'lease_id' => null, 'leased_at' => null, 'updated_at' => now()]);
            throw $error;
        }

        return 0;
    }

    public static function requestRetry(string $id): bool
    {
        $job = DB::table(self::TABLE)->where('id', $id)->where('expires_at', '>', now())->first();
        return $job && ($job->status === 'queued' || ($job->status === 'capturing'
            && (!$job->leased_at || \Carbon\Carbon::parse($job->leased_at)->lte(now()->subMinutes(self::LEASE_MINUTES)))));
    }

    private static function authorizedActor(object $job): ?User
    {
        $company = Company::find($job->company_id);
        $actor = User::where('company_id', $job->company_id)->find($job->actor_id);
        if (!$company || !HotelAccessService::canFrontDesk($actor)) return null;
        $key = PosReconciliationArchive::scopeKey($company, $actor, $job->branch_id === null ? null : (int) $job->branch_id);
        if ($key === null || !hash_equals($key, $job->scope_key) || !PosFeatureService::moduleAvailable($company, 'rooms')) return null;

        return $actor;
    }

    private static function attemptDirectory(string $id, string $lease): string
    {
        if (!Str::isUuid($lease)) throw new \InvalidArgumentException('Invalid Hotel print lease.');

        return self::directory($id).'/'.$lease;
    }

    public static function part(object $snapshot, int $number): array
    {
        if ((int) $snapshot->parts === 0 && $number === 1) return [];
        abort_if($number < 1 || $number > (int) $snapshot->parts, 404);
        $path = self::attemptDirectory($snapshot->id, $snapshot->lease_id).'/part-'.$number.'.enc';
        $data = Storage::disk('local')->get($path);
        abort_unless(is_string($data) && $data !== '', 409, 'Stored Hotel print part unavailable.');
        $manifest = json_decode(Crypt::decryptString($snapshot->manifest), true, flags: JSON_THROW_ON_ERROR);
        $entry = $manifest['parts_integrity'][(string) $number] ?? null;
        abort_unless($entry && hash_equals($entry['sha256'], hash('sha256', $data)), 409, 'Stored Hotel print part did not match its manifest.');
        $rows = json_decode(Crypt::decryptString($data), true, flags: JSON_THROW_ON_ERROR);
        abort_unless(count($rows) === (int) $entry['rows'], 409, 'Stored Hotel print part is incomplete.');

        return $rows;
    }

    public static function prune(): void
    {
        $ids = DB::table(self::TABLE)->where('expires_at', '<=', now())->orderBy('expires_at')->limit(100)->pluck('id');
        foreach ($ids as $id) {
            DB::transaction(function () use ($id) {
                $row = DB::table(self::TABLE)->where('id', $id)->where('expires_at', '<=', now())->lockForUpdate()->first();
                if (!$row) return;
                $disk = Storage::disk('local');
                $dir = self::directory($row->id);
                if ($disk->directoryExists($dir) && !$disk->deleteDirectory($dir)) return;
                DB::table(self::TABLE)->where('id', $row->id)->delete();
            });
        }
    }
}
