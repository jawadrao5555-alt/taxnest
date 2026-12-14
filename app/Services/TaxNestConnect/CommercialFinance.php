<?php

namespace App\Services\TaxNestConnect;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\PaymentProof;
use App\Models\ScopedProductEntitlement;
use App\Models\SubscriptionFinancialAdjustment as Adjustment;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Services\SubscriptionFinancialAdjustmentService;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CommercialFinance
{
    /** Every mutation resolves its company, quote, term, original invoice and receipt together. */
    private function purchase(int $companyId, string $reference, bool $statement = false): array
    {
        abort_unless(CommercialRehearsal::finance() || ($statement && ProductionPurchaseAdmission::usageEnabled($companyId)), 404);
        abort_if(session()->has('impersonation') || session('impersonation.readonly'), 403);
        $actor = AdminUser::requireBillingAdministrator();
        $company = Company::whereKey($companyId)->lockForUpdate()->firstOrFail();
        abort_unless($company->isActive() && $company->status === 'approved', 403);
        $quote = DB::table('connect_billing_quotes')->where('company_id', $companyId)
            ->where('reference', strtolower($reference))->lockForUpdate()->first();
        abort_unless($quote, 404);
        $terms = BillingQuoteSnapshot::verified($quote);
        if (app()->environment('production')) {
            abort_unless(ProductionPurchaseAdmission::permits($company, $terms['service'] ?? ''), 404);
        }
        $proof = PaymentProof::where('company_id', $companyId)->where('connect_quote_id', $quote->id)
            ->where('request_type', PaymentProof::CONNECT_PURCHASE)->lockForUpdate()->first();
        $invoice = $proof ? SubscriptionInvoice::where('company_id', $companyId)->where('payment_proof_id', $proof->id)->lockForUpdate()->first() : null;
        $receipts = $invoice?->payments()->lockForUpdate()->get();
        abort_unless($receipts?->count() === 1 && PaidPurchaseEvidence::matches($companyId, $quote, $terms, $proof, $invoice, $receipts->first()),
            409, 'The reviewed original purchase and receipt are required.');
        $term = ScopedProductEntitlement::where('scope_type', 'company_installation')->where('scope_id', $companyId)
            ->where('product_key', 'taxnest_connect')->where('module_key', $terms['service'])
            ->where('source_reference', 'connect-purchase:'.$quote->reference)->lockForUpdate()->limit(2)->get();
        abort_unless($term->count() === 1, 409, 'A single original purchased term is required.');
        $term = $term->first();

        return [$actor, $quote, $terms, $invoice, $term];
    }

    /** Issue up to 100 contiguous overage accruals per invoice. No funds move. */
    public function issue(int $company, string $reference, string $requestId, int $through, string $due): SubscriptionInvoice
    {
        return DB::transaction(function () use ($company, $reference, $requestId, $through, $due) {
            [$actor, $quote, $terms, $purchase, $term] = $this->purchase($company, $reference, true);
            $statements = DB::table('connect_usage_statements');
            $prior = (clone $statements)->where('request_id', $requestId)->lockForUpdate()->first();
            if ($prior) {
                abort_unless((int) $prior->entitlement_id === (int) $term->id && (int) $prior->last_ordinal === $through, 409);
                $doc = SubscriptionInvoice::where('company_id', $company)->whereKey($prior->subscription_invoice_id)->lockForUpdate()->firstOrFail();
                abort_unless($doc->due_date?->toDateString() === $due && ($doc->document_snapshot['reviewer_id'] ?? null) === (int) $actor->id, 409);

                return $doc;
            }
            $service = $terms['service'] === 'fbr_pos_ims' ? 'fbr_pos' : $terms['service'];
            abort_unless(isset(ProductionGrant::LABELS[$service]) && $terms['overage_unit_minor'] > 0, 409, 'No billable source for this term.');
            abort_if($due < today()->toDateString(), 422, 'Choose a due date on or after today.');
            $last = (clone $statements)->where('entitlement_id', $term->id)->orderByDesc('last_ordinal')->lockForUpdate()->first();
            $first = 1 + (int) ($last->last_ordinal ?? $terms['invoice_allowance']);
            abort_unless($through >= $first && $through - $first < 100, 409, 'Choose up to 100 consecutive unbilled overage entries.');
            $rows = DB::table('connect_accepted_usage')->where('entitlement_id', $term->id)->whereBetween('ordinal', [$first, $through])
                ->orderBy('ordinal')->lockForUpdate()->get();
            abort_unless($rows->count() === $through - $first + 1, 409, 'Original accruals are incomplete.');
            $lines = [];
            $amount = 0;
            foreach ($rows as $i => $row) {
                $inbox = DB::table('connect_invoice_inbox')->where('company_id', $company)->where('environment', 'production')
                    ->where('service', $service)->where('id', $row->inbox_id)->lockForUpdate()->first();
                abort_unless($inbox, 409, 'Original accrual is unavailable.');
                try {
                    $data = json_decode(Crypt::decryptString($inbox->payload_encrypted), true, flags: JSON_THROW_ON_ERROR);
                    $key = $data['external_invoice_id'] ?? null;
                    if (! is_string($key)) {
                        throw new DomainException;
                    }
                    $identity = new InvoiceIdentity($company, (int) $inbox->branch_id, $inbox->environment, $inbox->service, $key);
                    $usage = app(PaidInvoiceUsage::class);
                    $verified = $service === 'fbr_di' ? $usage->verifyRecordedDi($identity) : $usage->verifyRecordedPos($identity);
                } catch (DecryptException|\JsonException|\InvalidArgumentException|DomainException) {
                    $verified = null;
                }
                abort_unless($verified && (int) $verified->inbox_id === (int) $row->inbox_id
                    && (int) $verified->entitlement_id === (int) $term->id && (int) $verified->ordinal === $first + $i
                    && (int) $verified->charge_minor === $terms['overage_unit_minor'], 409, 'Original provider and price evidence could not be verified.');
                $lines[] = ['reference' => $inbox->reference, 'branch_id' => (int) $inbox->branch_id, 'ordinal' => $first + $i,
                    'accepted_epoch' => (int) $verified->accepted_epoch, 'charge_minor' => (int) $verified->charge_minor, 'fiscal_hash' => $verified->fiscal_hash];
                $amount += (int) $verified->charge_minor;
            }
            abort_unless($amount > 0 && $amount <= 999999999999, 409);
            $doc = SubscriptionInvoice::create(['company_id' => $company, 'subscription_id' => null, 'payment_proof_id' => null,
                'amount' => self::decimal($amount), 'status' => 'pending', 'due_date' => $due,
                'document_number' => 'CON-USG-'.strtoupper((string) Str::uuid()),
                'document_snapshot' => ['version' => 1, 'kind' => SubscriptionInvoice::CONNECT_USAGE, 'currency' => 'PKR',
                    'company' => $purchase->document_snapshot['company'], 'purchase' => ['label' => 'TaxNest Connect '.ProductionGrant::LABELS[$service].' accepted overage',
                        'period' => ['start' => gmdate('Y-m-d', $term->starts_at_epoch), 'end' => gmdate('Y-m-d', $term->ends_at_epoch)]],
                    'amount_due' => self::decimal($amount), 'remaining_balance' => self::decimal($amount), 'connect_quote' => ['reference' => $quote->reference, 'snapshot_hash' => $quote->snapshot_hash],
                    'purchase_invoice_number' => $purchase->document_number, 'term_id' => (int) $term->id, 'service' => $terms['service'],
                    'term_start_epoch' => (int) $term->starts_at_epoch, 'term_end_epoch' => (int) $term->ends_at_epoch,
                    'invoice_allowance' => $terms['invoice_allowance'], 'overage_unit_minor' => $terms['overage_unit_minor'],
                    'total_minor' => $amount, 'first_ordinal' => $first, 'last_ordinal' => $through, 'lines' => $lines,
                    'reviewer_id' => (int) $actor->id, 'issued_at' => now()->toIso8601String(), 'due_on' => $due]]);
            $statements->insert(['entitlement_id' => $term->id, 'request_id' => $requestId, 'subscription_invoice_id' => $doc->id,
                'first_ordinal' => $first, 'last_ordinal' => $through]);

            return $doc;
        }, 3);
    }

    /** Tenant-scoped original documents. Private bank files and review notes never appear in the owner panel. */
    public function history(int $company, object $quote, ?PaymentProof $proof, ?ScopedProductEntitlement $term): ?array
    {
        if ((! CommercialRehearsal::finance() && ! ProductionPurchaseAdmission::enrolled($company)) || ! $proof || ! $term || (int) $quote->company_id !== $company
            || (int) $term->scope_id !== $company || $term->source_reference !== 'connect-purchase:'.$quote->reference) {
            return null;
        }
        $purchase = SubscriptionInvoice::where('company_id', $company)->where('payment_proof_id', $proof->id)->first();
        $receipts = $purchase?->payments()->get();
        $terms = BillingQuoteSnapshot::verified($quote);
        if ($receipts?->count() !== 1 || ! PaidPurchaseEvidence::matches($company, $quote, $terms, $proof, $purchase, $receipts->first())) {
            return null;
        }
        $statements = DB::table('connect_usage_statements')->where('entitlement_id', $term->id)->orderByDesc('last_ordinal')->limit(100)->get();
        $docs = SubscriptionInvoice::where('company_id', $company)->whereIn('id', $statements->pluck('subscription_invoice_id'))->orderByDesc('id')->get();
        $docs->prepend($purchase);
        $docs->load('payments');
        $adjustments = Adjustment::where('company_id', $company)->whereIn('subscription_invoice_id', $docs->modelKeys())->orderBy('id')
            ->get(['id', 'subscription_invoice_id', 'reverses_adjustment_id', 'kind', 'amount']);
        $next = (int) ($statements->first()->last_ordinal ?? $terms['invoice_allowance']) + 1;
        $highest = $terms['service'] !== BillingQuoteSnapshot::WHITE_LABEL ? (int) DB::table('connect_accepted_usage')->where('entitlement_id', $term->id)->max('ordinal') : 0;

        return ['next_ordinal' => $next, 'through_ordinal' => $terms['overage_unit_minor'] > 0 && $highest >= $next ? min($highest, $next + 99) : null,
            'documents' => $docs->map(function ($doc) use ($adjustments) {
                return ['number' => $doc->document_number, 'kind' => $doc->document_snapshot['kind'],
                    'invoice_id' => (int) $doc->id, 'receipt_id' => $doc->payments->count() === 1 ? (int) $doc->payments->first()->id : null,
                    'amount' => number_format($doc->amount, 2, '.', ''), 'due_on' => $doc->due_date->toDateString(),
                    'receipt' => $doc->payments->count() === 1 ? $doc->payments->first()->receipt_number : null,
                    'lines' => $doc->document_snapshot['lines'] ?? [],
                    'adjustments' => $adjustments->where('subscription_invoice_id', $doc->id)->map(fn ($a) =>
                        ['id' => $a->id, 'kind' => $a->kind, 'amount' => number_format($a->amount, 2, '.', ''), 'reverses' => $a->reverses_adjustment_id])->values()];
            })->values()];
    }

    private function document(int $company, $term, SubscriptionInvoice $purchase, string $number): SubscriptionInvoice
    {
        if ($number === $purchase->document_number) {
            return $purchase;
        }
        $doc = SubscriptionInvoice::where('company_id', $company)->where('document_number', $number)
            ->where('document_snapshot->kind', SubscriptionInvoice::CONNECT_USAGE)->lockForUpdate()->firstOrFail();
        abort_unless(DB::table('connect_usage_statements')->where('entitlement_id', $term->id)->where('subscription_invoice_id', $doc->id)
            ->lockForUpdate()->first(), 404);

        return $doc;
    }

    /** Record one externally completed transfer with its original private bank evidence. No bank or provider is contacted. */
    public function settle(int $company, string $reference, array $input, string $bytes): SubscriptionPayment
    {
        return DB::transaction(function () use ($company, $reference, $input, $bytes) {
            [$actor, , , $purchase, $term] = $this->purchase($company, $reference);
            $doc = $this->document($company, $term, $purchase, $input['document_number']);
            abort_unless(($doc->document_snapshot['kind'] ?? null) === SubscriptionInvoice::CONNECT_USAGE, 409);
            $amount = (int) $input['amount_minor'];
            $bank = strtoupper(trim($input['bank_reference']));
            $bankHash = hash('sha256', strtolower($bank));
            $hash = hash('sha256', $bytes);
            abort_unless(strlen($bytes) > 0 && strlen($bytes) <= 2 * 1024 * 1024
                && $doc->document_snapshot['total_minor'] === $amount && $amount === (int) round($doc->amount * 100), 409);
            $settlements = DB::table('connect_usage_settlements');
            $prior = (clone $settlements)->where('request_id', $input['request_id'])->orWhere('subscription_invoice_id', $doc->id)->lockForUpdate()->first();
            if ($prior) {
                abort_unless((int) $prior->subscription_invoice_id === (int) $doc->id && $prior->request_id === $input['request_id']
                    && (int) $prior->reviewer_id === (int) $actor->id && $prior->transfer_hash === $bankHash && $prior->evidence_hash === $hash
                    && $prior->transfer_on === $input['transfer_on'] && $amount === (int) $prior->amount_minor, 409);

                return $doc->payments()->lockForUpdate()->sole();
            }
            abort_if($doc->payments()->lockForUpdate()->first(['id']), 409);
            BankTransferClaim::reserveUsage($doc->id, $bank);
            $settlements->insert(['subscription_invoice_id' => $doc->id, 'request_id' => $input['request_id'], 'reviewer_id' => $actor->id,
                'transfer_hash' => $bankHash, 'evidence_hash' => $hash, 'evidence_encrypted' => Crypt::encryptString(base64_encode($bytes)),
                'transfer_on' => $input['transfer_on'], 'amount_minor' => $amount]);
            $number = 'CON-USR-'.strtoupper((string) Str::uuid());

            return $doc->payments()->create(['receipt_number' => $number, 'amount' => self::decimal($amount), 'payment_method' => 'bank',
                'paid_at' => $input['transfer_on'], 'transaction_ref' => $bank,
                'receipt_snapshot' => ['kind' => SubscriptionInvoice::CONNECT_USAGE, 'version' => 1, 'company' => $doc->document_snapshot['company'],
                    'purchase' => $doc->document_snapshot['purchase'], 'amount_due' => self::decimal($amount), 'allocated' => self::decimal($amount),
                    'remaining_balance' => '0.00', 'payment_date' => $input['transfer_on'],
                    'connect_quote' => $doc->document_snapshot['connect_quote'], 'invoice_number' => $doc->document_number, 'receipt_number' => $number,
                    'verified_received' => self::decimal($amount), 'currency' => 'PKR', 'evidence_hash' => $hash, 'transfer_on' => $input['transfer_on'],
                    'review' => ['admin_id' => (int) $actor->id, 'at' => now()->toIso8601String()]]]);
        }, 3);
    }

    public function settlementEvidence(int $company, string $reference, string $number): string
    {
        return DB::transaction(function () use ($company, $reference, $number) {
            [, , , $purchase, $term] = $this->purchase($company, $reference);
            $doc = $this->document($company, $term, $purchase, $number);
            $row = DB::table('connect_usage_settlements')->where('subscription_invoice_id', $doc->id)->first();
            abort_unless($row, 404);
            try {
                $bytes = base64_decode(Crypt::decryptString($row->evidence_encrypted), true);
            } catch (DecryptException) {
                $bytes = false;
            }
            abort_unless(is_string($bytes) && hash_equals($row->evidence_hash, hash('sha256', $bytes)), 409);

            return $bytes;
        }, 3);
    }

    /** The native engine records immutable credit/refund/reversal evidence. */
    public function adjust(int $company, string $reference, array $input): Adjustment
    {
        return DB::transaction(function () use ($company, $reference, $input) {
            [$actor, , , $purchase, $term] = $this->purchase($company, $reference);
            $invoice = $this->document($company, $term, $purchase, $input['document_number']);
            $payment = null;
            if ($input['kind'] === Adjustment::REFUND) {
                $receipts = $invoice->payments()->lockForUpdate()->get();
                abort_unless($receipts->count() === 1, 409, 'Refund evidence requires a reviewed receipt.');
                $payment = $receipts->first()->id;
            } elseif ($input['kind'] === Adjustment::REVERSAL) {
                $original = Adjustment::where('company_id', $company)->where('subscription_invoice_id', $invoice->id)
                    ->whereKey($input['reverses_adjustment_id'])->lockForUpdate()->firstOrFail();
                $payment = $original->subscription_payment_id;
            }
            try {
                return SubscriptionFinancialAdjustmentService::record([
                    'company_id' => $company, 'subscription_invoice_id' => $invoice->id, 'subscription_payment_id' => $payment,
                    'kind' => $input['kind'], 'amount' => self::decimal((int) $input['amount_minor']), 'reason' => $input['reason'],
                    'idempotency_key' => $input['request_id'], 'external_reference' => $input['external_reference'] ?? null,
                    'reverses_adjustment_id' => $input['reverses_adjustment_id'] ?? null,
                ], $actor->id);
            } catch (DomainException $e) {
                abort(409, $e->getMessage());
            }
        }, 3);
    }

    public static function decimal(int $minor): string
    {
        return sprintf('%d.%02d', intdiv($minor, 100), $minor % 100);
    }
}
