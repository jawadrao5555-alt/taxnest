<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JsonException;

/**
 * Internal adapter for an already-authorized Connect inbox identity. Builds
 * only the native DI lines and their exact monetary projection; does not
 * reserve quota or a native invoice number, write inventory, or send to FBR.
 */
final class NativeDiSandboxPlan
{
    public function forOriginal(InvoiceIdentity $identity): array
    {
        if (config('taxnest-connect.enabled') !== true
            || $identity->service !== 'fbr_di' || $identity->environment !== 'sandbox'
            || ! Schema::hasTable('connect_di_links') || ! Schema::hasTable('connect_invoice_inbox')) {
            throw new DomainException('A Connect DI sandbox source is required.');
        }

        return DB::transaction(function () use ($identity): array {
            $company = Company::query()->whereKey($identity->companyId)->lockForUpdate()->first();
            $branch = DB::table('branches')->where('company_id', $identity->companyId)
                ->where('id', $identity->branchId)->where('is_active', true)->lockForUpdate()->first();
            if (! $company || ! $branch || $company->product_type !== 'di' || ! $company->isActive()
                || $company->status !== 'approved' || $company->fbr_environment !== 'sandbox') {
                throw new DomainException('The approved DI sandbox company and branch must match the original invoice.');
            }

            $inbox = DB::table('connect_invoice_inbox')->where('identity_hash', $identity->key())
                ->where('company_id', $company->id)->where('branch_id', $branch->id)
                ->where('environment', 'sandbox')->where('service', 'fbr_di')->lockForUpdate()->first();
            if (! $inbox || $inbox->status !== 'received' || $inbox->dispatch_intended
                || DB::table('connect_di_links')->where('inbox_id', $inbox->id)->lockForUpdate()->first()) {
                throw new DomainException('Only an unbound, unsent original invoice can be planned.');
            }

            try {
                $payload = json_decode(Crypt::decryptString($inbox->payload_encrypted), true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($payload) || ($payload['external_invoice_id'] ?? null) !== $identity->sourceInvoiceId
                    || ! hash_equals($inbox->payload_hash, InvoiceIdentity::digest($payload))) {
                    throw new DomainException('The original Connect invoice no longer matches.');
                }
            } catch (DecryptException | JsonException | \InvalidArgumentException $e) {
                throw new DomainException('The original Connect invoice cannot be verified.', previous: $e);
            }

            $payload = ($payload['schema_version'] ?? null) === DiSandboxInvoice::VERSION
                ? DiSandboxInvoice::normalize($payload) : UniversalInvoice::normalize($payload);
            $maps = config('taxnest-connect.di_sandbox_item_maps');
            $map = is_array($maps) ? ($maps[$company->id][$branch->id] ?? null) : null;
            if (! is_array($map) || $map === []) {
                throw new DomainException('A reviewed branch-specific DI item map is required.');
            }

            return $this->lines($company, $identity, $inbox, $payload, $map);
        }, 3);
    }

    private function lines(Company $company, InvoiceIdentity $identity, object $inbox, array $payload, array $map): array
    {
        $projection = app(NativeDiStandardSale::class)->project($company, $payload, $map);
        $plan = [
            'status' => 'plan_only',
            'environment' => 'sandbox',
            'service' => 'fbr_di',
            'reference' => $inbox->reference,
            'original_digest' => $inbox->payload_hash,
            'client_reference' => NativeDiSandboxBinding::nativeReference($identity),
        ] + $projection;

        return $plan + ['plan_digest' => InvoiceIdentity::digest($plan)];
    }
}
