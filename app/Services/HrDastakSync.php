<?php

namespace App\Services;

use App\Models\HrEmployee;
use App\Models\HrOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Append-only movement evidence with monotonic cancellations. Only complete heartbeats may reconcile opted-in shifts. */
final class HrDastakSync
{
    public function __construct(private HrDastakProfile $profiles)
    {
    }

    public static function contentHash(array $row, string $code, string $number): string
    {
        return hash('sha256', json_encode([$row, $code, $number], JSON_THROW_ON_ERROR));
    }

    public function ingest(array $input, string $authorization): array
    {
        $org = $input['organization_id'] ?? null;
        $p = HrDastakProfile::id($org) ? $this->profiles->get($org) : null;
        abort_unless($this->profiles->authenticates($p, $authorization), 401);
        abort_unless(HrDastakProfile::fields($input, ['organization_id', 'linked_company_id', 'site', 'source_id', 'mapping_hash', 'events'])
            && is_array($input['events']) && array_is_list($input['events']) && count($input['events']) <= 100, 422);
        $source = ['organization_id' => $org];
        foreach (['linked_company_id', 'site', 'source_id'] as $key) {
            abort_unless($input[$key] === $p[$key], 403);
            $source[$key] = $p[$key];
        }

        $mapping = HrDastakProfile::mappingHash($p);
        abort_unless(is_string($input['mapping_hash']) && hash_equals($mapping, $input['mapping_hash']), 409);
        $now = CarbonImmutable::now('Asia/Karachi');
        abort_unless($p['from'] <= $now->toDateString() && $now->toDateString() <= $p['until'], 403);
        $bindings = array_column($p['bindings'], null, 'person');
        $batch = [];
        foreach ($input['events'] as $e) {
            abort_unless(is_array($e) && HrDastakProfile::fields($e, [
                'action_id', 'person', 'code', 'employee_id', 'number', 'day', 'clock', 'direction', 'voided',
            ]) && HrDastakProfile::id($e['action_id']) && !isset($batch[$e['action_id']])
                && HrDastakProfile::id($e['person']) && HrDastakProfile::id($e['employee_id'])
                && is_bool($e['voided']) && in_array($e['direction'], ['IN', 'OUT'], true)
                && HrDastakProfile::day($e['day']) && is_string($e['clock'])
                && preg_match('/^([01]\d|2[0-3]):[0-5]\d:[0-5]\d$/D', $e['clock'])
                && $e['day'].' '.$e['clock'] <= $now->toDateTimeString(), 422);
            $binding = $bindings[$e['person']] ?? null;
            abort_unless($binding && $binding['code'] === $e['code'] && $binding['number'] === $e['number']
                && $binding['employee_id'] === $e['employee_id']
                && $e['day'] >= $p['from'] && $e['day'] <= $p['until'], 403);
            $batch[$e['action_id']] = $e;
        }

        DB::transaction(function () use ($source, $org, $batch, $p, $mapping) {
            // Serialize concurrent first deliveries as well as replays, including on MariaDB.
            $office = HrOrganization::query()->whereKey($org)->lockForUpdate()->first();
            abort_unless($office && $this->profiles->matches($office, $p), 403);
            if ($p['automation'] ?? false) {
                app(HrPaidAccess::class)->requireForProtectedWrite($office, 'dastak.write');
            }
            $priorSource = DB::table('hr_dastak_sources')->where('organization_id', $org)
                ->where('source_id', $source['source_id'])->lockForUpdate()->first();
            if ($priorSource) {
                $company = $priorSource->linked_company_id === null ? null : (int) $priorSource->linked_company_id;
                abort_unless($priorSource->source_id === $source['source_id'] && $priorSource->site === $source['site']
                    && $company === $source['linked_company_id'], 409);
            }
            $stamp = CarbonImmutable::now('UTC')->toDateTimeString();
            if ($batch) {
                $staff = HrEmployee::query()->select(['id', 'employee_number', 'joined_on'])
                    ->where('organization_id', $org)->where('status', 'active')
                    ->whereIn('id', array_unique(array_column($batch, 'employee_id')))
                    ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $existing = DB::table('hr_dastak_events')->where($source)
                    ->whereIn('action_id', array_keys($batch))->lockForUpdate()->get()->keyBy('action_id');
                $new = [];
                $cancel = [];
                foreach ($batch as $action => $e) {
                    $employee = $staff->get($e['employee_id']);
                    abort_unless($employee && $employee->employee_number === $e['number']
                        && (!$employee->joined_on || $employee->joined_on->toDateString() <= $e['day']), 403);
                    $row = $source + [
                        'action_id' => $action, 'employee_id' => $e['employee_id'], 'person' => $e['person'],
                        'work_date' => $e['day'], 'clock' => $e['clock'], 'direction' => $e['direction'],
                    ];
                    $hash = self::contentHash($row, $e['code'], $e['number']);
                    $prior = $existing->get($action);
                    if ($prior) {
                        abort_unless(hash_equals($prior->content_hash, $hash), 409);
                        if ($e['voided'] && !$prior->voided_at_utc) {
                            $cancel[] = $prior->id;
                        }
                    } else {
                        $new[] = $row + ['content_hash' => $hash, 'received_at_utc' => $stamp,
                            'voided_at_utc' => $e['voided'] ? $stamp : null];
                    }
                }
                foreach (array_chunk($new, 50) as $chunk) {
                    DB::table('hr_dastak_events')->insert($chunk);
                }
                if ($cancel) {
                    DB::table('hr_dastak_events')->where($source)->whereIn('id', $cancel)
                        ->whereNull('voided_at_utc')->update(['voided_at_utc' => $stamp]);
                }
                if (($p['automation'] ?? false) && ($new || $cancel)) {
                    $changed = array_filter($batch, static fn ($e, $key) => !$existing->has($key)
                        || in_array($existing->get($key)->id, $cancel, true), ARRAY_FILTER_USE_BOTH);
                    app(HrDastakAttendance::class)->noteBatch($p, $changed);
                }
            }
            // A heartbeat follows the last acknowledged batch. A partial backlog is never current.
            $times = ['last_seen_utc' => $stamp, 'mapping_hash' => $mapping,
                'last_complete_utc' => $batch ? null : $stamp];
            if ($batch || ($priorSource && $priorSource->mapping_hash !== $mapping)) {
                $times['salary_complete_utc'] = null;
            }
            if ($priorSource) {
                DB::table('hr_dastak_sources')->where('id', $priorSource->id)->update($times);
            } else {
                DB::table('hr_dastak_sources')->insert($source + $times);
            }
            if (!$batch && ($p['automation'] ?? false)) {
                app(HrDastakAttendance::class)->reconcile($p);
            }
        }, 3);

        return $source + ['mapping_hash' => $mapping, 'accepted' => array_keys($batch)];
    }
}
