<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use DomainException;

/**
 * Internal foundation only. Caller must authorize the grant and validate the
 * complete payload inside the same transaction before calling this service.
 * No fiscal dispatch or successful reporting is implied by intake.
 */
final class InvoiceInbox
{
    public function receive(InvoiceIdentity $identity, array $normalized, bool $dispatchIntended = false): object
    {
        $digest = InvoiceIdentity::digest($normalized);
        return DB::transaction(function () use ($identity, $normalized, $digest, $dispatchIntended) {
            $company = Company::whereKey($identity->companyId)->lockForUpdate()->firstOrFail();
            if ($company->status !== 'approved' || ! $company->isActive()
                || ! DB::table('branches')->where('company_id', $identity->companyId)
                    ->where('id', $identity->branchId)->where('is_active', true)->lockForUpdate()->first(['id'])) {
                throw new DomainException('Business or branch is unavailable.');
            }
            // A prior read can pin a stale MariaDB snapshot even after taking
            // the company lock. Read the winning row instead of trying another insert.
            $existing = DB::table('connect_invoice_inbox')
                ->where('identity_hash', $identity->key())->lockForUpdate()->first();
            if ($existing) {
                InvoiceIdentity::assertReplay($existing->payload_hash, $digest);
                if ($dispatchIntended && ! (bool) $existing->dispatch_intended) {
                    throw new DomainException('Intake-only invoice cannot be promoted to fiscal dispatch.');
                }
                return $existing;
            }
            $reference = (string) Str::uuid();
            DB::table('connect_invoice_inbox')->insert([
                'reference' => $reference,
                'identity_hash' => $identity->key(),
                'company_id' => $identity->companyId,
                'branch_id' => $identity->branchId,
                'environment' => $identity->environment,
                'service' => $identity->service,
                'payload_hash' => $digest,
                'payload_encrypted' => Crypt::encryptString(json_encode($normalized, JSON_THROW_ON_ERROR)),
                'status' => 'received',
                'dispatch_intended' => $dispatchIntended,
                'created_at' => now(),
                'updated_at' => now(),
            ] + ($dispatchIntended ? ReceiptBrand::capture($company, $identity, $reference) : []));
            return DB::table('connect_invoice_inbox')->where('reference', $reference)->first();
        }, 3);
    }
}
