<?php

namespace App\Services;

use App\Models\HrEmployee;
use App\Models\HrOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Separate capability and credential for payroll. Never use a movement token to prepare pay. */
final class HrDastakExchange
{
    public function __construct(private HrDastakProfile $profiles, private HrDastakOutings $outings)
    {
    }

    public function ingest(array $input, string $authorization): array
    {
        $org = $input['organization_id'] ?? null;
        $p = HrDastakProfile::id($org) ? $this->profiles->get($org) : null;
        $item = $input['item'];
        $kind = $item['kind'] ?? null;
        $salary = in_array($kind, ['salary', 'salary_complete'], true);
        abort_unless($this->profiles->authenticates($p, $authorization, $salary), 401);
        abort_unless($p[$salary ? 'payroll' : 'approvals'] ?? false, 403);
        abort_unless(HrDastakProfile::fields($input, [
            'organization_id', 'linked_company_id', 'site', 'source_id', 'mapping_hash', 'receipt', 'item',
        ]) && ($salary || in_array($kind, ['exit', 'extension'], true)), 422);

        $header = ['organization_id' => $org];
        foreach (['linked_company_id', 'site', 'source_id'] as $key) {
            abort_unless($input[$key] === $p[$key], 403);
            $header[$key] = $p[$key];
        }
        $header['mapping_hash'] = HrDastakProfile::mappingHash($p);
        abort_unless($header['mapping_hash'] === $input['mapping_hash'], 409);
        ksort($item, SORT_STRING);
        $receipt = hash('sha256', json_encode($item, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
            | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS));
        abort_unless($receipt === $input['receipt'], 422);

        $decision = DB::transaction(function () use ($org, $p, $header, $item, $kind, $salary) {
            $office = HrOrganization::query()->whereKey($org)->lockForUpdate()->first();
            abort_unless($office && $this->profiles->matches($office, $p), 403);
            app(HrPaidAccess::class)->requireForProtectedWrite($office, 'dastak.write');
            $today = CarbonImmutable::now('Asia/Karachi')->toDateString();
            abort_unless($p['from'] <= $today && $today <= $p['until'], 403);
            $source = DB::table('hr_dastak_sources')->where($header)->lockForUpdate()->first();
            abort_unless($source && $source->source_id === $p['source_id'] && $source->site === $p['site']
                && $source->mapping_hash === $header['mapping_hash'] && self::fresh($source->last_complete_utc), 409);
            if ($salary) {
                app(HrWorkspaceAccess::class)->membership($org, $p['actor_id'], 'payroll.write', true);
                $complete = $kind === 'salary_complete';
                abort_if($complete && count($item) !== 1, 422);
                DB::table('hr_dastak_sources')->where('id', $source->id)->update([
                    'salary_complete_utc' => $complete ? now('UTC')->toDateTimeString() : null,
                ]);
                if ($complete) {
                    return null;
                }
            }

            abort_unless(HrDastakProfile::id($item['person'] ?? null)
                && HrDastakProfile::id($item['employee_id'] ?? null), 422);
            $binding = array_column($p['bindings'], null, 'person')[$item['person']] ?? null;
            abort_unless($binding && $binding['employee_id'] === $item['employee_id'], 403);
            $employee = HrEmployee::where('organization_id', $org)->whereKey($item['employee_id'])
                ->where('status', 'active')->lockForUpdate()->first();
            abort_unless($employee && $employee->employee_number === $binding['number'], 403);

            if ($salary) {
                app(HrDastakPayroll::class)->receive($p, $item);
                return null;
            }

            return $this->outings->receive($p, $binding, $employee, $item);
        }, 3);

        return $header + ['receipt' => $receipt, 'decision' => $decision];
    }

    public static function fresh(?string $stamp): bool
    {
        $now = CarbonImmutable::now('UTC');
        return $stamp && $stamp > $now->subSeconds(180)->toDateTimeString() && $stamp <= $now->toDateTimeString();
    }
}
