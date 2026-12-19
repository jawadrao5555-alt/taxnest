<?php

namespace App\Services\TaxNestConnect;

use App\Models\Branch;
use App\Models\Company;
use App\Models\FbrLog;
use App\Models\Invoice;
use App\Models\SystemSetting;
use App\Services\DiFiscalSubmissionState;
use App\Services\DiInvoiceMath;
use App\Services\FbrService;
use App\Services\ScheduleEngine;
use DomainException;
use Illuminate\Support\Facades\DB;

/** One committed reservation, one synchronous attempt. No worker or retry can reclaim an ambiguous send. */
final class ProductionDiSubmission
{
    public function __construct(private readonly FbrService $engine) {}

    /** Read-only capabilities. All checks are repeated under lock on a new admission. */
    public static function canSubmit(object $grant, Company $company): bool
    {
        if (! self::eligible($grant, $company) || blank($company->fbr_production_token)) {
            return false;
        }
        try {
            $scope = new InvoiceIdentity((int) $company->id, (int) $grant->branch_id, 'production', 'fbr_di', 'capabilities');
            app(PaidAdmission::class)->resolve($scope, (int) $grant->id, (int) $grant->generation);

            return true;
        } catch (DomainException) {
            return false;
        }
    }

    private static function eligible(object $grant, Company $company): bool
    {
        if (! app()->environment('production') || config('taxnest-connect.di_production_dispatch') !== true
            || ! ProductionPurchaseAdmission::usageEnabled((int) $company->id)
            || ! ProductionGrant::reviewed($grant) || SystemSetting::get('demo_mode', 'false') === 'true') {
            return false;
        }
        $branch = Branch::withoutGlobalScopes()->whereKey($grant->branch_id)->where('company_id', $company->id)
            ->lockForUpdate()->first();

        return $branch && app(ProductionDiProfile::class)->matches($company, $branch);
    }

    public function submit(?string $bearer, array $input, bool $diagnostics = false): string
    {
        abort_if(DB::transactionLevel() !== 0, 503);
        [$identity, $attempt] = ProductionGrant::run($bearer, 'fbr_di', function ($grant, $company) use ($input, $diagnostics) {
            $payload = DeveloperInvoiceDiagnostic::validatePayload(fn () => DiSandboxInvoice::normalize($input), $diagnostics);
            $identity = new InvoiceIdentity((int) $company->id, (int) $grant->branch_id, 'production', 'fbr_di', $payload['external_invoice_id']);
            $existing = DB::table('connect_invoice_inbox')->where('identity_hash', $identity->key())->lockForUpdate()->first();
            // Never turn an old intake, recovery or uncertain original into a new fiscal operation.
            if ($existing) {
                abort_unless(FrozenInvoiceSource::read($existing, $identity)
                    && hash_equals($existing->payload_hash, InvoiceIdentity::digest($payload)), 409);

                return [$identity, null];
            }
            abort_unless(self::eligible($grant, $company), 403);
            $token = $this->engine->resolveDiToken($company, 'production');
            abort_unless(preg_match('/\A[!-~]{8,512}\z/', $token), 409);
            $profile = config('taxnest-connect.di_production_profiles')[$company->id][$grant->branch_id];
            try {
                $plan = app(NativeDiStandardSale::class)->project($company, $payload, $profile['items']);
            } catch (DomainException) {
                abort(422, 'Original invoice differs from the approved production mapping.');
            }
            try {
                $inbox = app(PaidInvoiceUsage::class)->admit($identity, $payload, (int) $grant->id, (int) $grant->generation);
            } catch (DomainException) {
                abort(403, 'Paid admission unavailable.');
            }
            [$native, $wire] = $this->reserve($identity, $inbox, $payload, $plan, $profile);

            return [$identity, [$inbox, $native, $wire, $token]];
        });

        if ($attempt) {
            [$inbox, $native, $wire, $token] = $attempt;
            $result = $this->engine->submitConnectDiProduction($wire, $token, $identity->companyId);
            $this->complete($identity, $inbox, $native, $result);
        }

        return $identity->sourceInvoiceId;
    }

    private function reserve(InvoiceIdentity $identity, object $inbox, array $payload, array $plan, array $profile): array
    {
        $buyer = $payload['buyer'];
        $number = 'TNCP'.$inbox->id;
        $reference = NativeDiSandboxBinding::nativeReference($identity);
        abort_if(Invoice::withoutGlobalScopes()->where('company_id', $identity->companyId)
            ->where(fn ($q) => $q->where('invoice_number', $number)->orWhere('internal_invoice_number', $number)
                ->orWhere('client_reference', $reference))->lockForUpdate()->first(['id']), 409);
        $native = Invoice::create([
            'company_id' => $identity->companyId, 'branch_id' => $identity->branchId, 'source' => NativeDiSandboxBinding::SOURCE,
            'invoice_number' => $number, 'internal_invoice_number' => $number, 'client_reference' => $reference,
            'di_api_request_hash' => $inbox->payload_hash, 'submitted_at' => now(),
            'document_type' => $plan['document_type'], 'invoice_date' => $plan['invoice_date'],
            'buyer_name' => $buyer['name'], 'buyer_address' => $buyer['address'], 'buyer_ntn' => $buyer['tax_id'],
            'destination_province' => $buyer['province'], 'supplier_province' => $profile['seller_province'],
            'buyer_registration_type' => $buyer['registration_type'],
            'total_value_excluding_st' => $plan['totals']['value'], 'total_sales_tax' => $plan['totals']['tax'],
            'total_amount' => $plan['totals']['amount'], 'inventory_enabled_snapshot' => false,
            'inventory_environment_snapshot' => 'production', 'inventory_posting_state' => 'disabled',
        ]);
        $native->items()->createMany($plan['items']);
        $native->refresh()->load(['items' => fn ($q) => $q->orderBy('id'), 'company']);
        $wire = $this->engine->buildPayload($native, true);
        abort_if(isset($wire['scenarioId']) || $wire['sellerNTNCNIC'] !== $profile['seller_tax_id']
            || $wire['sellerBusinessName'] !== $profile['seller_name'] || $wire['sellerProvince'] !== $profile['seller_province']
            || $wire['sellerAddress'] !== $profile['seller_address'] || $wire['buyerNTNCNIC'] !== ($buyer['tax_id'] ?? '')
            || ScheduleEngine::validateFbrPayload($wire) || $this->engine->validatePayloadPreSubmission($wire)
            || DiInvoiceMath::snapshotErrors($native, $wire), 422);
        $encoded = json_encode($wire, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        DiFiscalSubmissionState::verificationRequired($native, 'production', 'connect_production_reserved');
        $native->fiscal_payload_hash = hash('sha256', $encoded);
        $native->saveQuietly();
        DB::table('connect_di_links')->insert(['inbox_id' => $inbox->id, 'native_invoice_id' => $native->id, 'created_at' => now()]);

        return [$native, $encoded];
    }

    private function complete(InvoiceIdentity $identity, object $inbox, Invoice $native, array $result): void
    {
        if ($result['state'] === 'rejected') {
            Invoice::withoutGlobalScopes()->whereKey($native->id)->where('fiscal_submission_provenance', 'connect_production_reserved')
                ->where('fiscal_payload_hash', $native->fiscal_payload_hash)->whereNull('fbr_invoice_number')
                ->update(['status' => 'failed', 'fbr_status' => 'failed', 'fiscal_submission_state' => DiFiscalSubmissionState::REJECTED,
                    'fiscal_submission_provenance' => 'explicit_regulator_rejection']);

            return;
        }
        if ($result['state'] !== 'accepted' || ! DiSandboxDispatch::issuedReference($result['reference'],
            [$identity->sourceInvoiceId, $inbox->reference, $native->client_reference, $native->invoice_number, $native->buyer_ntn])) {
            return;
        }

        // A failure reconciling a changed native record must not erase the redacted provider evidence.
        FbrLog::create(['invoice_id' => $native->id, 'status' => 'success', 'environment_used' => 'production',
            'request_payload' => $result['request_log'], 'response_payload' => $result['response_log']]);
        DiFiscalSubmissionState::accepted($native, $result['reference'], 'production', 'fbr_authoritative_acknowledgement');
        try {
            DB::transaction(fn () => app(OriginalDiAcceptance::class)->persist($inbox->id, $native), 3);
        } catch (DomainException) {
            // Ambiguous evidence remains verification_pending and cannot trigger another POST.
        }
    }
}
