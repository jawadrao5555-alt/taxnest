<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use JsonException;

/**
 * Internal, local DI rehearsal. Freeze the approved native planner output
 * against the original source once, rather than repricing a replay against
 * mutable mappings. This record confers no authority or right to dispatch and
 * is not a native Invoice. Buyer/destination and native write protections must
 * be settled before materializing a provider-facing draft.
 */
final class NativeDiSandboxDraft
{
    public function __construct(private readonly NativeDiSandboxPlan $planner) {}

    /** Call only with an independently authorized original identity and digest. */
    public function prepare(InvoiceIdentity $identity, string $originalDigest): array
    {
        if (! app()->environment(['local', 'testing'])
            || config('taxnest-connect.enabled') !== true
            || config('taxnest-connect.di_sandbox_draft_rehearsal') !== true
            || $identity->service !== 'fbr_di' || $identity->environment !== 'sandbox'
            || ! Schema::hasTable('connect_di_sandbox_drafts')
            || ! Schema::hasTable('connect_invoice_inbox') || ! Schema::hasTable('connect_di_links')) {
            throw new DomainException('The internal DI sandbox draft rehearsal is disabled.');
        }

        return DB::transaction(function () use ($identity, $originalDigest): array {
            // Same order as the Connect intake and DI planner. Use current
            // reads after the company lock, including for retries.
            $company = Company::query()->whereKey($identity->companyId)->lockForUpdate()->first();
            $branch = DB::table('branches')->where('company_id', $identity->companyId)
                ->where('id', $identity->branchId)->where('is_active', true)->lockForUpdate()->first(['id']);
            if (! $company || ! $branch || $company->product_type !== 'di' || ! $company->isActive()
                || $company->status !== 'approved' || $company->fbr_environment !== 'sandbox') {
                throw new DomainException('The approved DI sandbox company and branch must match the original invoice.');
            }

            $inbox = DB::table('connect_invoice_inbox')->where('identity_hash', $identity->key())
                ->where('company_id', $identity->companyId)->where('branch_id', $identity->branchId)
                ->where('service', 'fbr_di')->where('environment', 'sandbox')->lockForUpdate()->first();
            if (! $inbox || $inbox->status !== 'received' || $inbox->dispatch_intended
                || DB::table('connect_di_links')->where('inbox_id', $inbox->id)->lockForUpdate()->first(['inbox_id'])) {
                throw new DomainException('Only an unbound, unsent original invoice can be prepared.');
            }

            InvoiceIdentity::assertReplay($inbox->payload_hash, $originalDigest);
            $payload = $this->decrypt($inbox->payload_encrypted);
            if (($payload['external_invoice_id'] ?? null) !== $identity->sourceInvoiceId
                || ! $this->matches($payload, $originalDigest)) {
                throw new DomainException('The original Connect invoice no longer matches.');
            }

            $stored = DB::table('connect_di_sandbox_drafts')->where('inbox_id', $inbox->id)
                ->lockForUpdate()->first();
            if ($stored) {
                $plan = $this->decrypt($stored->plan_encrypted);
                if (! hash_equals($originalDigest, $stored->original_digest)
                    || ($plan['status'] ?? null) !== 'plan_only'
                    || ($plan['environment'] ?? null) !== 'sandbox'
                    || ($plan['service'] ?? null) !== 'fbr_di'
                    || ($plan['reference'] ?? null) !== $inbox->reference
                    || ($plan['original_digest'] ?? null) !== $originalDigest
                    || ($plan['client_reference'] ?? null) !== NativeDiSandboxBinding::nativeReference($identity)
                    || ($plan['plan_digest'] ?? null) !== $stored->plan_digest
                    || ! $this->matches(array_diff_key($plan, ['plan_digest' => true]), $stored->plan_digest)) {
                    throw new DomainException('The frozen DI rehearsal no longer matches the original.');
                }

                return $plan;
            }

            $plan = $this->planner->forOriginal($identity);
            DB::table('connect_di_sandbox_drafts')->insert([
                'inbox_id' => $inbox->id,
                'original_digest' => $originalDigest,
                'plan_digest' => $plan['plan_digest'],
                'plan_encrypted' => Crypt::encryptString(json_encode($plan, JSON_THROW_ON_ERROR)),
                'created_at' => now(),
            ]);

            return $plan;
        }, 3);
    }

    private function decrypt(string $encrypted): array
    {
        try {
            $value = json_decode(Crypt::decryptString($encrypted), true, flags: JSON_THROW_ON_ERROR);
            if (is_array($value)) {
                return $value;
            }
        } catch (DecryptException | JsonException) {
            // Keep storage details and source data out of the error.
        }

        throw new DomainException('The encrypted DI source or rehearsal cannot be verified.');
    }

    private function matches(array $value, string $digest): bool
    {
        try {
            return hash_equals($digest, InvoiceIdentity::digest($value));
        } catch (InvalidArgumentException | JsonException) {
            return false;
        }
    }
}
