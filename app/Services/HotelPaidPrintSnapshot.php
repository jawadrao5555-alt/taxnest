<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Expiring, encrypted PDF row facts captured from one authorized Hotel report snapshot. */
final class HotelPaidPrintSnapshot
{
    public const TABLE = 'hotel_paid_print_snapshots';

    private static function directory(string $id): string
    {
        if (!Str::isUuid($id)) throw new \InvalidArgumentException('Invalid Hotel print snapshot ID.');

        return 'hotel-paid-print-snapshots/'.$id;
    }

    public static function capture(array $scope, callable $build): string
    {
        $id = (string) Str::uuid();
        DB::transaction(function () use ($id, $scope) {
            DB::table('users')->where('id', $scope['actor_id'])->where('company_id', $scope['company_id'])->lockForUpdate()->first();
            abort_if(DB::table(self::TABLE)->where('company_id', $scope['company_id'])->where('actor_id', $scope['actor_id'])
                ->where('status', 'capturing')->where('created_at', '>', now()->subMinutes(15))->where('expires_at', '>', now())->exists(), 409, 'A Hotel print snapshot is already being prepared.');
            DB::table(self::TABLE)->insert($scope + [
                'id' => $id, 'status' => 'capturing', 'created_at' => now(), 'updated_at' => now(), 'expires_at' => now()->addHours(6),
            ]);
        });

        $disk = Storage::disk('local');
        $dir = self::directory($id);
        $parts = $rows = 0;
        try {
            if (!$disk->makeDirectory($dir)) throw new \RuntimeException('Cannot prepare private Hotel print storage.');
            $manifest = $build(function (array $page) use ($disk, $dir, &$parts, &$rows) {
                if ($page === []) return;
                if (count($page) > 250) throw new \LogicException('Unbounded Hotel print part.');
                ++$parts;
                $sealed = Crypt::encryptString(json_encode($page, JSON_THROW_ON_ERROR));
                if (!$disk->put($dir.'/part-'.$parts.'.enc', $sealed, ['visibility' => 'private'])) {
                    throw new \RuntimeException('Hotel print part could not be saved in full.');
                }
                $rows += count($page);
            });
            if ((int) $manifest['matched_rows'] !== $rows) {
                throw new \RuntimeException('Hotel print snapshot did not match the authorized row count.');
            }
            $updated = DB::table(self::TABLE)->where('id', $id)->where('status', 'capturing')->where('expires_at', '>', now())
                ->update(['status' => 'ready', 'parts' => $parts, 'rows' => $rows,
                    'manifest' => Crypt::encryptString(json_encode($manifest, JSON_THROW_ON_ERROR)), 'updated_at' => now()]);
            if ($updated !== 1) throw new \RuntimeException('Hotel print capture expired before completion.');
        } catch (\Throwable $error) {
            $disk->deleteDirectory($dir);
            DB::table(self::TABLE)->where('id', $id)->where('status', 'capturing')->update(['status' => 'failed', 'updated_at' => now()]);
            throw $error;
        }

        return $id;
    }

    public static function part(object $snapshot, int $number): array
    {
        if ((int) $snapshot->parts === 0 && $number === 1) return [];
        abort_if($number < 1 || $number > (int) $snapshot->parts, 404);
        $path = self::directory($snapshot->id).'/part-'.$number.'.enc';
        $data = Storage::disk('local')->get($path);
        abort_unless(is_string($data) && $data !== '', 409, 'Stored Hotel print part unavailable.');
        return json_decode(Crypt::decryptString($data), true, flags: JSON_THROW_ON_ERROR);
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
