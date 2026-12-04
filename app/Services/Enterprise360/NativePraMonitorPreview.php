<?php

declare(strict_types=1);

namespace App\Services\Enterprise360;

use App\Models\Branch;
use App\Models\Company;
use App\Models\PosDayCloseReport;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

/** Owner-scoped local rehearsal against the saved PRA Z-report stream. */
final class NativePraMonitorPreview implements MonitorInstallationAccess
{
    public function readableInstallationIds(int $actorId): array
    {
        $companyId = User::query()->whereKey($actorId)
            ->where('role', 'company_admin')->where('is_active', true)
            ->value('company_id');

        if (! $companyId || ! Company::query()->whereKey($companyId)
            ->where('product_type', 'pos')->where('company_status', 'active')->exists()) {
            return [];
        }

        return [(int) $companyId];
    }

    public function project(int $actorId, string $businessDate): array
    {
        $companyId = $this->readableInstallationIds($actorId)[0]
            ?? throw new AuthorizationException('The selected user must be an active PRA POS company owner.');

        $timezone = new DateTimeZone('Asia/Karachi');
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $businessDate, $timezone);
        $asOf = now($timezone)->toDateTimeImmutable();
        if ($start === false || $start->format('Y-m-d') !== $businessDate || $start->modify('+1 day') > $asOf) {
            throw new InvalidArgumentException('Choose a past business date in YYYY-MM-DD format.');
        }
        $end = $start->modify('+1 day');
        $snapshots = $this->snapshot($companyId, $businessDate, $start, $end, $asOf);

        return [
            'source' => 'PRA POS frozen Z-report totals',
            'scope' => 'Branchless installation, saved Z-report stream',
            'business_date' => $businessDate,
        ] + (new MonitorSalesProjection($this))->project($actorId, $start, $end, $asOf, 0, ...$snapshots);
    }

    /** @return list<MonitorSalesSnapshot> */
    private function snapshot(int $companyId, string $businessDate, DateTimeImmutable $start, DateTimeImmutable $end, DateTimeImmutable $asOf): array
    {
        // A company-wide legacy report does not establish the coverage of its branches.
        if (Branch::withoutGlobalScopes()->where('company_id', $companyId)->exists()) {
            return [];
        }

        $reports = PosDayCloseReport::query()->where('company_id', $companyId)
            ->whereDate('report_date', $businessDate)->forBranch(null)
            ->select('id')->selectRaw('CAST(total_amount AS CHAR) AS stored_total')
            ->limit(2)->get();
        if ($reports->count() !== 1 || $reports->first()->stored_total === null) {
            return [];
        }

        $report = $reports->first();
        try {
            // The native close already nets returns. Convert its saved decimal exactly once.
            $netPaisa = BigDecimal::of($report->stored_total)->multipliedBy(100)->toBigInteger()->toInt();
        } catch (MathException) {
            return [];
        }

        return [new MonitorSalesSnapshot(
            $companyId, $start, $end, $asOf, true,
            MonitorSalesEvent::native('pra-z:'.$report->id, $netPaisa),
        )];
    }
}
