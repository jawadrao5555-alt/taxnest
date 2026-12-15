<?php

namespace App\Services\TaxNestConnect;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\PaymentProof;
use App\Models\ScopedProductEntitlement;
use App\Services\ScopedProductEntitlementService;
use App\Services\VerifiedSubscriptionDocuments;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Activation for an already reviewed purchase. An explicitly approved early
 * renewal starts when the original active paid term ends.
 */
final class ActivatePaidTerm
{
    public function __construct(private ScopedProductEntitlementService $entitlements) {}

    public function activate(int $companyId, int $proofId): ScopedProductEntitlement
    {
        if ((! ProductionPurchaseAdmission::enrolled($companyId)
                && (! CommercialRehearsal::enabled() || config('taxnest-connect-billing.activation_enabled', false) !== true))
            || session('impersonation.readonly')) {
            throw new LogicException('Connect paid term activation is unavailable.');
        }
        AdminUser::requireBillingAdministrator();

        return DB::transaction(function () use ($companyId, $proofId): ScopedProductEntitlement {
            // Canonical lock order is company, proof, quote, documents, grant.
            $company = Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
            if ($company->status !== 'approved' || ! $company->isActive()) {
                throw new LogicException('An active Connect company installation is required.');
            }
            $document = VerifiedSubscriptionDocuments::recordConnectPurchase($companyId, $proofId);
            $purchase = $document->document_snapshot['purchase'] ?? null;
            $quote = $document->document_snapshot['connect_quote'] ?? [];
            $terms = BillingQuoteSnapshot::verified((object) [
                'snapshot' => json_encode($purchase, JSON_THROW_ON_ERROR),
                'snapshot_hash' => $quote['snapshot_hash'] ?? null,
            ]);
            $service = $terms['service'] ?? null;
            $months = $terms['term_months'] ?? null;
            $reference = $quote['reference'] ?? null;
            // Do not derive a different term from the current wall clock on retry.
            $reviewedAt = $document->document_snapshot['review']['at'] ?? null;
            if (! in_array($service, BillingQuoteSnapshot::SERVICES, true)
                || ! in_array($months, [1, 3, 6, 12], true)
                || ! is_string($reference) || ! preg_match('/\A[a-f0-9-]{36}\z/', $reference)
                || ! is_string($reviewedAt) || $reviewedAt === '') {
                throw new LogicException('Connect purchase document does not contain an exact term.');
            }
            $proof = PaymentProof::where('company_id', $companyId)->lockForUpdate()->findOrFail($proofId);
            if ($reviewedAt !== $proof->verified_at?->toIso8601String()) {
                throw new LogicException('Connect purchase review time no longer matches the original proof.');
            }
            $startsAt = CarbonImmutable::parse($reviewedAt);
            if ($proof->connect_renews_term_id) {
                $startsAt = PaidRenewal::startsAt($proof, $service, $startsAt);
            }
            $endsAt = $startsAt->addMonthsNoOverflow($months);
            $now = now();
            $source = 'connect-purchase:'.$reference;
            $scope = ScopedProductEntitlement::query()
                ->where('scope_type', 'company_installation')->where('scope_id', $companyId)
                ->where('product_key', 'taxnest_connect')->where('module_key', $service);
            $existing = (clone $scope)->where('source_reference', $source)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->starts_at_epoch !== $startsAt->timestamp || $existing->ends_at_epoch !== $endsAt->timestamp) {
                    throw new LogicException('Existing Connect grant does not match the original term.');
                }
                // A revoked or expired term may be recovered, but never revived.
                return $existing;
            }
            if ((! $proof->connect_renews_term_id && $startsAt->isAfter($now)) || ! $endsAt->isAfter($now)) {
                throw new LogicException('A new Connect term must be within its reviewed paid period.');
            }
            $overlap = (clone $scope)->where('starts_at_epoch', '<', $endsAt->timestamp)
                ->where('ends_at_epoch', '>', $startsAt->timestamp)
                ->where(fn ($q) => $q->whereNull('revoked_at_epoch')->orWhere('revoked_at_epoch', '>', $startsAt->timestamp))
                ->lockForUpdate()->first();
            if ($overlap !== null) {
                throw new LogicException('An overlapping Connect term requires a separate renewal review.');
            }

            return $this->entitlements->grant($company, 'taxnest_connect', $service, $source, $startsAt, $endsAt);
        }, 3);
    }
}
