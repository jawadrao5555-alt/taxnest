<?php

namespace App\Services\TaxNestConnect;

use App\Jobs\DispatchConnectDiSandbox;
use App\Models\Company;
use App\Models\Invoice;
use App\Services\DiFiscalSubmissionState;
use App\Services\DiInvoiceMath;
use App\Services\FbrService;
use App\Services\ScheduleEngine;
use DomainException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The API's service-specific grant transaction surrounds admission, native reservation and outbox creation. */
final class DiSandboxIntake
{
    public function submit(object $grant, array $input, bool $intakeOnly = false): array
    {
        $this->scope($grant);
        abort_unless(config('taxnest-connect.enabled') === true && config('taxnest-connect.di_sandbox_intake') === true, 404);
        abort_unless(SandboxRuntime::permitsNewWork(), 409);
        $payload = DiSandboxInvoice::normalize($input);
        $identity = $this->identity($grant, $payload['external_invoice_id']);

        return DB::transaction(function () use ($identity, $grant, $payload, $intakeOnly): array {
            $company = Company::whereKey($identity->companyId)->lockForUpdate()->first();
            $branch = DB::table('branches')->where('id', $identity->branchId)
                ->where('company_id', $identity->companyId)->where('is_active', true)->lockForUpdate()->first();
            abort_unless($company && $branch && $company->product_type === 'di' && $company->status === 'approved'
                && $company->isActive() && $company->fbr_environment === 'sandbox', 403);
            $existing = DB::table('connect_invoice_inbox')->where('identity_hash', $identity->key())->lockForUpdate()->first();
            if ($existing) {
                try {
                    InvoiceIdentity::assertReplay($existing->payload_hash, InvoiceIdentity::digest($payload));
                } catch (DomainException $e) {
                    abort(409, $e->getMessage());
                }
                abort_if(! $intakeOnly && ! $existing->dispatch_intended, 409);

                return $this->result($identity, $existing);
            }
            abort_unless($intakeOnly || self::canDispatch(), 409);
            // Only a new identity reaches this path. Reserve/bind while the source is unsent;
            // the entire transaction rolls back on any map, profile, or fiscal validation error.
            $inbox = app(InvoiceInbox::class)->receive($identity, $payload);
            if (! $intakeOnly) {
                try {
                    $plan = app(NativeDiSandboxPlan::class)->forOriginal($identity);
                } catch (DomainException $e) {
                    abort(422, $e->getMessage());
                }
                $this->reserve($identity, $grant, $inbox, $company, $branch, $payload, $plan);
                $inbox->dispatch_intended = true;
                DispatchConnectDiSandbox::dispatch($inbox->id)->afterCommit();
            }

            return $this->result($identity, $inbox);
        }, 3);
    }

    public static function canDispatch(): bool
    {
        return config('taxnest-connect.enabled') === true && config('taxnest-connect.di_sandbox_dispatch') === true
            && SandboxRuntime::permitsNewWork() && Schema::hasTable('connect_di_sandbox_dispatches') && Schema::hasTable('connect_di_sandbox_acknowledgements');
    }

    public function recover(object $grant, string $externalId): array
    {
        $this->scope($grant);
        abort_unless(preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/', $externalId), 422);
        $identity = $this->identity($grant, $externalId);
        $record = $this->records($grant)->where('identity_hash', $identity->key())->first();
        abort_unless($record, 404);

        return $this->result($identity, $record);
    }

    /** A private printable acknowledgement. Read-only, even if new admissions are switched off. */
    public function receiptHtml(object $grant, string $externalId): string
    {
        $this->scope($grant);
        $identity = $this->identity($grant, $externalId);
        $record = $this->records($grant)->where('identity_hash', $identity->key())->first();
        abort_unless($record, 404);
        $proof = $this->result($identity, $record);
        $original = FrozenInvoiceSource::read($record, $identity);
        abort_unless($original && ($original['schema_version'] ?? null) === DiSandboxInvoice::VERSION
            && $proof['status'] === 'accepted' && $proof['reported'] === true
            && is_string($proof['fiscal_number']) && $proof['fiscal_number'] !== ''
            && $proof['qr_payload'] === $proof['fiscal_number'], 409);
        $qr = \App\Support\QrImage::dataUri($proof['qr_payload']);
        abort_unless(str_starts_with($qr, 'data:image/png;base64,'), 503);
        $brand = class_exists(ReceiptBrand::class) ? ReceiptBrand::frozen($record) : null;

        return view('connect-developer.di-sandbox-receipt', compact('original', 'proof', 'qr', 'brand'))->render();
    }

    public function lookup(object $grant, string $reference): array
    {
        $this->scope($grant);
        $record = $this->records($grant)->where('reference', $reference)->first();
        abort_unless($record, 404);
        try {
            $payload = json_decode(Crypt::decryptString($record->payload_encrypted), true, flags: JSON_THROW_ON_ERROR);
            $identity = $this->identity($grant, $payload['external_invoice_id']);
        } catch (\Throwable) {
            return $this->pending($record);
        }

        return hash_equals($record->identity_hash, $identity->key()) ? $this->result($identity, $record) : $this->pending($record);
    }

    private function records(object $grant)
    {
        return DB::table('connect_invoice_inbox')
            ->when(config('taxnest-connect.enabled') !== true || config('taxnest-connect.di_sandbox_intake') !== true,
                fn ($q) => $q->where('dispatch_intended', true))
            ->where('company_id', $grant->company_id)->where('branch_id', $grant->branch_id)
            ->where('service', 'fbr_di')->where('environment', 'sandbox');
    }

    private function scope(object $grant): void
    {
        abort_unless($grant->service === 'fbr_di'
            && $grant->environment === 'sandbox', 403);
    }

    private function identity(object $grant, string $id): InvoiceIdentity
    {
        return new InvoiceIdentity((int) $grant->company_id, (int) $grant->branch_id, 'sandbox', 'fbr_di', $id);
    }

    private function reserve(InvoiceIdentity $identity, object $grant, object $inbox, Company $company, object $branch, array $payload, array $plan): void
    {
        $engine = app(FbrService::class);
        $buyer = $payload['buyer'];
        // Dedicated sandbox series. The native serializer preserves this alphanumeric reference;
        // normal DI sequence D0001 and previously issued labels remain untouched.
        $number = 'TNCSB'.$inbox->id;
        abort_if(Invoice::withoutGlobalScopes()->where('company_id', $company->id)
            ->where(fn ($q) => $q->where('invoice_number', $number)->orWhere('internal_invoice_number', $number))
            ->lockForUpdate()->first(['id']), 409);
        $invoice = Invoice::create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'source' => NativeDiSandboxBinding::SOURCE,
            'invoice_number' => $number, 'internal_invoice_number' => $number,
            'client_reference' => NativeDiSandboxBinding::nativeReference($identity),
            'di_api_request_hash' => $inbox->payload_hash, 'status' => 'draft',
            'fiscal_submission_state' => 'draft', 'fiscal_submission_environment' => 'sandbox',
            'document_type' => 'Sale Invoice', 'invoice_date' => $plan['invoice_date'],
            'buyer_name' => $buyer['name'], 'buyer_address' => $buyer['address'], 'buyer_ntn' => $buyer['tax_id'],
            'destination_province' => $buyer['province'], 'supplier_province' => $branch->province ?: $company->province,
            'buyer_registration_type' => $buyer['registration_type'], 'sandbox_buyer_role' => $buyer['role'],
            'total_value_excluding_st' => $plan['totals']['value'], 'total_sales_tax' => $plan['totals']['tax'],
            'total_amount' => $plan['totals']['amount'], 'inventory_enabled_snapshot' => false,
            'inventory_environment_snapshot' => 'sandbox', 'inventory_posting_state' => 'sandbox_no_stock',
        ]);
        $invoice->items()->createMany($plan['items']);
        $invoice->load(['items', 'company']);
        // Verify each line's native scenario. The native header picks the first line only.
        foreach ($invoice->items as $item) {
            $one = clone $invoice;
            $one->setRelation('items', new \Illuminate\Database\Eloquent\Collection([$item]));
            abort_unless($engine->sandboxScenarioId($one) === $payload['scenario_id'], 422);
        }
        $wire = $engine->buildPayload($invoice, true);
        abort_unless(self::profileMatches($company, $branch, $wire) && $wire['scenarioId'] === $payload['scenario_id'], 422);
        // These validators are local. The branch mapping already supplies its reviewed HS/UoM pair.
        abort_if(ScheduleEngine::validateFbrPayload($wire) || $engine->validatePayloadPreSubmission($wire)
            || DiInvoiceMath::snapshotErrors($invoice, $wire), 422);
        app(NativeDiSandboxBinding::class)->bind($identity, $invoice->id);
        $encoded = json_encode($wire, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $digest = hash('sha256', $encoded);
        DiFiscalSubmissionState::verificationRequired($invoice, 'sandbox', 'connect_sandbox_reserved');
        $invoice->fiscal_payload_hash = $digest;
        $invoice->save();
        DB::table('connect_di_sandbox_dispatches')->insert([
            'inbox_id' => $inbox->id, 'native_invoice_id' => $invoice->id, 'grant_id' => $grant->id,
            'grant_generation' => $grant->generation, 'original_digest' => $inbox->payload_hash, 'wire_digest' => $digest,
            'wire_encrypted' => Crypt::encryptString($encoded), 'state' => 'queued',
        ]);
        DB::table('connect_invoice_inbox')->where('id', $inbox->id)->update(['dispatch_intended' => true, 'updated_at' => now()]
            + ReceiptBrand::capture($company, $identity, $inbox->reference));
    }

    /** Compare both the reviewed branch record and the current business identity to the frozen sender. */
    public static function profileMatches(Company $company, object $branch, array $wire): bool
    {
        $profiles = config('taxnest-connect.di_sandbox_profiles', []);
        $profile = $profiles[$company->id][$branch->id] ?? [];
        $engine = app(FbrService::class);
        $origin = $branch->province ?: $company->province;
        $registration = $company->fbr_registration_no ?: $company->ntn;
        // Accept canonical IDs only on this lane, so normalization cannot silently truncate or change the seller.
        if (! is_string($registration) || ! preg_match('/\A(?:[0-9]{7}|[A-Z][0-9]{6}|[0-9]{13})\z/', $registration)
            || ! is_string($origin) || trim($origin) === '' || ! is_array($profile) || ! is_array($profile['scenarios'] ?? null)) {
            return false;
        }
        $norm = static fn ($s) => trim(preg_replace('/\s+/u', ' ', (string) $s));
        $fields = [
            'seller_tax_id' => ['sellerNTNCNIC', $registration],
            'seller_name' => ['sellerBusinessName', $norm($company->fbr_business_name ?: $company->name)],
            'seller_address' => ['sellerAddress', $norm($company->address)],
            'seller_province' => ['sellerProvince', $engine->normalizeProvince($origin)],
        ];
        foreach ($fields as $key => [$field, $expected]) {
            if ($expected === '' || ($profile[$key] ?? null) !== $expected || ($wire[$field] ?? null) !== $expected) {
                return false;
            }
        }

        return in_array($wire['sellerProvince'], DiSandboxInvoice::PROVINCES, true)
            && in_array($wire['scenarioId'] ?? null, $profile['scenarios'], true);
    }

    private function pending(object $inbox): array
    {
        return ['reference' => $inbox->reference, 'environment' => 'sandbox', 'service' => 'fbr_di',
            'status' => 'verification_pending', 'reported' => false, 'fiscal_number' => null, 'qr_payload' => null];
    }

    private function result(InvoiceIdentity $identity, object $inbox): array
    {
        $base = $this->pending($inbox);
        $native = app(NativeDiSandboxBinding::class)->recover($identity);
        if (! $native || $native['reference'] !== $inbox->reference) {
            return $base;
        }
        if (! $inbox->dispatch_intended) {
            return $native['status'] === 'received' ? array_replace($base, ['status' => 'received']) : $base;
        }
        if (! Schema::hasTable('connect_di_sandbox_dispatches')) {
            return $base;
        }
        $row = DB::table('connect_di_sandbox_dispatches as d')->join('connect_di_links as l', function ($join) {
            $join->on('d.inbox_id', '=', 'l.inbox_id')->on('d.native_invoice_id', '=', 'l.native_invoice_id');
        })->where('d.inbox_id', $inbox->id)->where('d.original_digest', $inbox->payload_hash)->first(['d.*']);
        if (! $row) {
            return $base;
        }
        if ($native['status'] === 'accepted' && $row->state === 'accepted' && $row->fiscal_reference === $native['fiscal_number']
            && Schema::hasTable('connect_di_sandbox_acknowledgements') && DB::table('connect_di_sandbox_acknowledgements')
                ->where('reference_hash', DiSandboxDispatch::referenceHash($row->fiscal_reference))
                ->where('inbox_id', $inbox->id)->where('conflicted', false)->exists()
            && ! DiSandboxDispatch::anotherSandboxInvoiceHas($row->fiscal_reference, $row->native_invoice_id)) {
            return array_replace($base, $native, ['reported' => true]);
        }
        // The native binding deliberately suppresses uncertainty. Only return a definitive rejection
        // when its saved native evidence agrees with the scoped one-shot transport result.
        if ($row->state === 'rejected' && $native['status'] === 'rejected') {
            return array_replace($base, ['status' => 'rejected']);
        }

        return $base;
    }
}
