<?php

namespace App\Services\LiveOps;

use App\Services\LabIms\VendorFiscal;
use App\Services\LabImsTransport;
use App\Services\TaxNestConnect\FrozenInvoiceSource;
use App\Services\TaxNestConnect\LabImsBridge;
use App\Services\TaxNestConnect\NativeCollectionBinding;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ConnectInboxDiagnostics
{
    private const SERVICES = [
        'fbr_pos' => 'IMS',
        'fbr_di' => 'FBR DI',
        'pra_eims' => 'PRA EIMS',
    ];

    private const ENVIRONMENTS = ['sandbox', 'production'];

    private const SAMPLE_LIMIT = 100;

    private const PROOF_SAMPLE_LIMIT = 5;

    public function read(int $company, int $branch, CarbonInterface $from, CarbonInterface $to): array
    {
        if (! Schema::hasColumns('connect_invoice_inbox', [
            'id', 'company_id', 'branch_id', 'service', 'environment', 'status', 'created_at',
        ])) {
            return ['state' => 'unavailable', 'routes' => []];
        }

        if ($branch < 1 || ! DB::table('branches')->where('id', $branch)->where('company_id', $company)->exists()) {
            return ['state' => 'unavailable', 'routes' => []];
        }

        $routes = [];
        $hasDispatchLink = Schema::hasColumns('lab_ims_dispatch_links', ['id', 'company_id', 'branch_id', 'environment', 'source']);
        $hasConnectProof = $hasDispatchLink && Schema::hasColumns('connect_ims_links', ['reference', 'company_id', 'branch_id', 'environment', 'dispatch_link_id'])
            && Schema::hasColumns('connect_invoice_inbox', ['reference', 'dispatch_intended', 'identity_hash', 'payload_hash', 'payload_encrypted']);
        foreach (self::SERVICES as $service => $label) {
            foreach (self::ENVIRONMENTS as $environment) {
                $scope = ['company_id' => $company, 'branch_id' => $branch, 'environment' => $environment];
                $inbox = DB::table('connect_invoice_inbox')->where($scope)->where('service', $service);
                $start = $from->copy()->startOfDay()->toDateTimeString();
                $sample = (clone $inbox)->whereBetween('created_at', [$start, $to->copy()->endOfDay()])
                    ->orderByDesc('created_at')->orderByDesc('id')->limit(self::SAMPLE_LIMIT + 1)
                    ->get(['id', 'status', 'created_at']);

                $counts = ['received' => 0, 'queued' => 0, 'other_unverified' => 0];
                $oldestQueued = null;
                foreach ($sample->take(self::SAMPLE_LIMIT) as $row) {
                    $bucket = in_array($row->status, ['received', 'queued'], true) ? $row->status : 'other_unverified';
                    $counts[$bucket]++;
                    if ($bucket === 'queued') {
                        $oldestQueued = $row->created_at;
                    }
                }

                // Equality on the full connect_inbox_scope prefix, then insertion order.
                // Date filters must not make a retained queue marker disappear unreported.
                $backlog = (clone $inbox)->where('status', 'queued')->orderBy('id')
                    ->limit(self::PROOF_SAMPLE_LIMIT)->get(['id', 'created_at']);
                $selected = $sample->take(self::SAMPLE_LIMIT)->pluck('id')->all();
                $outside = $backlog->filter(fn ($r) => ! in_array($r->id, $selected, true));
                $connectProof = $service === 'fbr_pos' && $environment === 'sandbox' && $hasConnectProof
                    ? $this->connectLabProof($inbox, $scope, $backlog->pluck('id')->all())
                    : null;

                $routes[] = [
                    'service' => $label,
                    'environment' => $environment,
                    'counts' => $counts,
                    'oldest_sampled_queue_entry_at' => $oldestQueued,
                    'truncated' => $sample->count() > self::SAMPLE_LIMIT,
                    'backlog_sample' => [
                        'checked' => $backlog->count(),
                        'outside_visible_sample' => $outside->count(),
                        'before_period' => $outside->filter(fn ($r) => $r->created_at !== null && $r->created_at < $start)->count(),
                    ],
                    'connect_lab_proof' => $connectProof,
                ];
            }
        }

        return ['state' => 'sampled', 'routes' => $routes,
            'native_lab_proof' => $hasDispatchLink ? $this->nativeLabProof($company, $branch) : null];
    }

    private function connectLabProof(\Illuminate\Database\Query\Builder $inbox, array $scope, array $ids): array
    {
        $outcomes = $this->emptyProof();
        foreach ((clone $inbox)->where('status', 'queued')->whereIn('id', $ids)->get([
            'company_id', 'branch_id', 'environment', 'service', 'reference', 'dispatch_intended',
            'identity_hash', 'payload_hash', 'payload_encrypted',
        ]) as $row) {
            // Only the original dedicated Lab Connect source, never a native vendor or collection binding.
            $lab = DB::table('connect_ims_links as c')->join('lab_ims_dispatch_links as d', 'd.id', '=', 'c.dispatch_link_id')
                ->where('c.reference', $row->reference)->whereIn('d.source', [LabImsTransport::SOURCE_CONNECT, \App\Services\TaxNestConnect\ImsSaleProfile::SOURCE]);
            foreach ($scope as $column => $value) {
                $lab->where('c.'.$column, $value)->where('d.'.$column, $value);
            }
            if (! $lab->exists()) {
                // Generic IMS markers may not represent Lab; without a scoped link Lab proof stays unknown.
                $this->countProof($outcomes, null);

                continue;
            }

            $original = FrozenInvoiceSource::read($row);
            $this->countProof($outcomes, $original && ! NativeCollectionBinding::isPayload($original)
                ? app(LabImsBridge::class)->status($row)
                : null);
        }

        return $outcomes;
    }

    private function nativeLabProof(int $company, int $branch): ?array
    {
        $table = 'lab_ims_fiscal_vendor_invoices';
        $columns = ['company_id', 'branch_id', 'environment', 'reference', 'dispatch_link_id',
            'mirror_transaction_id', 'mirror_invoice_number', 'frozen_digest'];
        if (! Schema::hasColumns($table, [...$columns, 'external_id_hash'])) {
            return null;
        }
        $results = [];
        foreach (self::ENVIRONMENTS as $environment) {
            $result = $this->emptyProof();
            // Deterministic sample on the full native invoice identity index prefix.
            $sample = DB::table($table)->where(['company_id' => $company, 'branch_id' => $branch, 'environment' => $environment])
                ->orderBy('external_id_hash')->limit(self::PROOF_SAMPLE_LIMIT)->get($columns);
            foreach ($sample as $row) {
                $this->countProof($result, app(VendorFiscal::class)->statusForRecord($row));
            }
            $results[$environment] = $result;
        }

        return $results;
    }

    private function emptyProof(): array
    {
        return ['local_accepted' => 0, 'local_rejected' => 0, 'unverified' => 0];
    }

    private function countProof(array &$counts, ?array $proof): void
    {
        $key = match ($proof['status'] ?? null) {
            'ims_local_accepted' => 'local_accepted',
            'ims_rejected' => 'local_rejected',
            default => 'unverified',
        };
        $counts[$key]++;
    }
}
