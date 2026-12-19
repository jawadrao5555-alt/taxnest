<?php

namespace App\Http\Controllers\TaxNestConnect;

use App\Services\TaxNestConnect\ProductionPurchaseAdmission;
use App\Models\AdminUser;
use App\Models\Company;
use App\Models\PaymentProof;
use App\Models\ScopedProductEntitlement;
use App\Models\SubscriptionInvoice;
use App\Models\User;
use App\Services\TaxNestConnect\ConnectOwner;
use App\Services\TaxNestConnect\ActivatePaidTerm;
use App\Services\TaxNestConnect\CommercialFinance;
use App\Models\SubscriptionFinancialAdjustment as Adjustment;
use App\Services\TaxNestConnect\BankTransferClaim;
use App\Services\TaxNestConnect\BillingQuoteSnapshot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use LogicException;

final class PurchaseController
{
    public function index(Request $request): Response|JsonResponse
    {
        $owner = $this->owner($request);
        $tenant = $this->company($owner->company_id);
        $route = explode('.', $request->route()->getName())[0].'.connect.purchase.show';
        $quotes = DB::table('connect_billing_quotes')->where('company_id', $owner->company_id)->orderByDesc('id')
            ->limit(100)->get()->map(function ($quote) use ($route, $tenant) {
                $terms = BillingQuoteSnapshot::verified($quote);

                return $terms && BillingQuoteSnapshot::payable($terms)
                    && (! app()->environment('production') || ProductionPurchaseAdmission::permits($tenant, $terms['service']))
                    ? ['reference' => $quote->reference, 'terms' => $terms, 'url' => route($route, $quote->reference)]
                    : null;
            })->filter()->values();

        return $request->expectsJson() ? $this->json(['quotes' => $quotes])
            : response()->view('connect-billing.index', compact('quotes'))->header('Cache-Control', 'private, no-store');
    }

    public function customer(Request $request, string $reference): Response|JsonResponse
    {
        $owner = $this->owner($request);
        $company = $this->company($owner->company_id);
        [$quote, $terms] = $this->quote($company->id, $reference);
        $proof = $this->proof($company->id, $quote->id)->first();
        $grant = ScopedProductEntitlement::where('scope_type', 'company_installation')->where('scope_id', $company->id)
            ->where('product_key', 'taxnest_connect')->where('module_key', $terms['service'])
            ->where('source_reference', 'connect-purchase:'.$quote->reference)->first();

        $usage = null;
        if ($grant && (ProductionPurchaseAdmission::usageEnabled((int) $company->id)
            || ($terms['service'] === 'fbr_di' && config('taxnest-connect-billing.di_metering_enabled') === true))) {
            $total = DB::table('connect_accepted_usage')->where('entitlement_id', $grant->id)
                ->selectRaw('COUNT(*) AS accepted_count, COALESCE(SUM(charge_minor), 0) AS accrued_minor')->first();
            $usage = ['accepted_count' => (int) $total->accepted_count, 'accrued_minor' => (int) $total->accrued_minor];
        }
        $epoch = now()->timestamp;
        $termStatus = match (true) {
            $grant === null => null,
            $grant->revoked_at_epoch !== null && $epoch >= $grant->revoked_at_epoch => 'revoked',
            $epoch < $grant->starts_at_epoch => 'scheduled',
            $epoch >= $grant->ends_at_epoch => 'expired',
            default => 'active',
        };
        $data = ['term_status' => $termStatus, 'finance' => app(CommercialFinance::class)->history($company->id, $quote, $proof, $grant), 'usage' => $usage, 'quote' => $quote->reference, 'terms' => $terms, 'payment_status' => $proof?->status,
            'starts_at_epoch' => $grant?->starts_at_epoch, 'ends_at_epoch' => $grant?->ends_at_epoch,
            'revoked_at_epoch' => $grant?->revoked_at_epoch];
        if ($request->expectsJson()) {
            return $this->json($data);
        }

        return response()->view('connect-billing.purchase', $data + [
            'submitUrl' => route(explode('.', $request->route()->getName())[0].'.connect.purchase.proof', $reference),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function submit(Request $request, string $reference): JsonResponse|RedirectResponse
    {
        $owner = $this->owner($request);
        $input = $request->validate([
            'bank_reference' => ['required', 'string', 'regex:/\A[A-Za-z0-9][A-Za-z0-9\/-]{3,79}\z/'],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'payment_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'proof' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
        ]);
        $file = $request->file('proof');
        $digest = hash_file('sha256', $file->getRealPath());
        $bankRef = strtoupper($input['bank_reference']);
        // Store privately before writing a pointer. Each attempt has its own
        // object, so cleanup never deletes another successful upload.
        $path = $file->store('payment-proofs/'.$owner->company_id.'/connect', 'local');
        abort_unless(is_string($path) && $path !== '', 503);
        $retain = false;
        try {
            [$response, $retain] = DB::transaction(function () use ($owner, $reference, $input, $digest, $bankRef, $path) {
                $company = $this->company($owner->company_id, true);
                $storedOwner = User::whereKey($owner->id)->where('company_id', $company->id)
                    ->where('role', 'company_admin')->where('is_active', true)->lockForUpdate()->first();
                abort_unless(ConnectOwner::account($storedOwner, $company->product_type), 403);
                [$quote, $terms] = $this->quote($company->id, $reference, true);
                abort_unless((int) $input['amount_minor'] === $terms['quoted_total_minor'], 422, 'Transfer must match the signed quote amount.');
                $amount = self::amount((int) $input['amount_minor']);
                $prior = $this->proof($company->id, $quote->id)->lockForUpdate()->first();
                if ($prior) {
                    abort_unless($prior->amount === $amount && $prior->reference === $bankRef
                        && $prior->payment_date?->toDateString() === $input['payment_date']
                        && $prior->connect_evidence_hash === $digest, 409, 'This quote already has a different payment proof.');

                    return [$this->json(['payment_status' => $prior->status]), false];
                }

                abort_if($terms['expires_on'] < today()->toDateString(), 409, 'This quote has expired.');
                $proof = new PaymentProof(['company_id' => $company->id, 'amount' => $amount,
                    'payment_method' => 'bank', 'reference' => $bankRef, 'proof_path' => $path,
                    'payment_date' => $input['payment_date'], 'status' => 'pending', 'request_type' => PaymentProof::CONNECT_PURCHASE]);
                $proof->forceFill(['connect_quote_id' => $quote->id, 'connect_evidence_hash' => $digest])->save();

                return [$this->json(['payment_status' => 'pending'], 201), true];
            }, 3);

            return $request->expectsJson() ? $response
                : redirect()->route(explode('.', $request->route()->getName())[0].'.connect.purchase.show', $reference);
        } finally {
            if (! $retain) {
                Storage::disk('local')->delete($path);
            }
        }
    }

    public function reviewScreen(int $company, string $reference): Response
    {
        $this->reviewer($company);
        [$quote, $terms] = $this->quote($company, $reference);
        $reference = $quote->reference;
        $proof = $this->proof($company, $quote->id)->first();
        $active = ScopedProductEntitlement::where('scope_type', 'company_installation')->where('scope_id', $company)
            ->where('product_key', 'taxnest_connect')->where('module_key', $terms['service'])
            ->where('starts_at_epoch', '<=', now()->timestamp)->where('ends_at_epoch', '>', now()->timestamp)
            ->whereNull('revoked_at_epoch')->get();

        $term = ScopedProductEntitlement::where('scope_type', 'company_installation')->where('scope_id', $company)
            ->where('product_key', 'taxnest_connect')->where('module_key', $terms['service'])
            ->where('source_reference', 'connect-purchase:'.$reference)->first();
        $finance = app(CommercialFinance::class)->history($company, $quote, $proof, $term);

        return response()->view('connect-billing.review', compact('company', 'reference', 'terms', 'proof', 'active', 'finance'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function evidence(int $company, string $reference)
    {
        $this->reviewer($company);
        [$quote] = $this->quote($company, $reference);
        $proof = $this->proof($company, $quote->id)->firstOrFail();
        $bytes = $this->evidenceBytes($proof);

        return response($bytes, 200, ['Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="payment-proof.'.pathinfo($proof->proof_path, PATHINFO_EXTENSION).'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function review(Request $request, int $company, string $reference, ActivatePaidTerm $activation): JsonResponse|RedirectResponse
    {
        $actor = $this->reviewer($company);
        $input = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'verified_bank_reference' => ['required_if:decision,approve', 'string', 'max:80'],
            'verified_amount_minor' => ['required_if:decision,approve', 'integer', 'min:1', 'max:100000000000'],
            'reason' => ['required_if:decision,reject', 'string', 'max:255'],
            'renew_from_term' => ['nullable', 'integer', 'min:1'],
        ]);

        $response = DB::transaction(function () use ($company, $reference, $actor, $input, $activation) {
            $this->company($company, true);
            [$quote, $terms] = $this->quote($company, $reference, true);
            $proof = $this->proof($company, $quote->id)->lockForUpdate()->firstOrFail();
            if ($input['decision'] === 'reject') {
                abort_unless($proof->status === 'pending' || ($proof->status === 'rejected' && $proof->reject_reason === $input['reason']
                    && (int) $proof->verified_by === (int) $actor->id), 409);
                if ($proof->status === 'pending') {
                    $proof->update(['status' => 'rejected', 'reject_reason' => $input['reason'], 'verified_by' => $actor->id, 'verified_at' => now()]);
                }

                return $this->json(['payment_status' => 'rejected']);
            }
            abort_unless(in_array($proof->status, ['pending', 'verified'], true)
                && ($proof->status === 'pending' || (int) $proof->verified_by === (int) $actor->id)
                && ($proof->status !== 'verified' || (int) $proof->connect_renews_term_id === (int) ($input['renew_from_term'] ?? 0))
                && $terms['quoted_total_minor'] === (int) $input['verified_amount_minor']
                && $proof->amount === self::amount((int) $input['verified_amount_minor'])
                && $proof->reference === strtoupper(trim($input['verified_bank_reference'])), 409, 'Review does not match this purchase.');
            if ($proof->status === 'pending') {
                abort_if($terms['expires_on'] < today()->toDateString(), 409, 'This quote has expired.');
                $this->evidenceBytes($proof);
                if (! empty($input['renew_from_term'])) {
                    abort_if(PaymentProof::where('connect_renews_term_id', $input['renew_from_term'])->lockForUpdate()->first(['id']),
                        409, 'That term has already been renewed.');
                    $proof->forceFill(['connect_renews_term_id' => (int) $input['renew_from_term']]);
                }
                $proof->update(['status' => 'verified', 'verified_by' => $actor->id, 'verified_at' => now()]);
            }
            try {
                $term = $activation->activate($company, $proof->id);
            } catch (LogicException $error) {
                abort(409, $error->getMessage());
            }
            $document = SubscriptionInvoice::where('company_id', $company)->where('payment_proof_id', $proof->id)->sole();

            return $this->json(['payment_status' => 'verified', 'invoice_number' => $document->document_number,
                'starts_at_epoch' => $term->starts_at_epoch, 'ends_at_epoch' => $term->ends_at_epoch,
                'revoked_at_epoch' => $term->revoked_at_epoch]);
        }, 3);

        return $request->expectsJson() ? $response : redirect()->route('admin.connect.billing.proof.show', [$company, $reference]);
    }

    public function issueUsage(Request $request, int $company, string $reference, CommercialFinance $finance): JsonResponse|RedirectResponse
    {
        $this->reviewer($company);
        $input = $request->validate(['request_id' => ['required', 'uuid'], 'through_ordinal' => ['required', 'integer', 'min:1', 'max:4294967295'],
            'due_on' => ['required', 'date_format:Y-m-d']]);
        $doc = $finance->issue($company, $reference, $input['request_id'], (int) $input['through_ordinal'], $input['due_on']);

        return $request->expectsJson() ? $this->json(['number' => $doc->document_number, 'total_minor' => $doc->document_snapshot['total_minor']])
            : redirect()->route('admin.connect.billing.proof.show', [$company, $reference]);
    }

    public function settle(Request $request, int $company, string $reference, CommercialFinance $finance): JsonResponse|RedirectResponse
    {
        $this->reviewer($company);
        $input = $request->validate(['request_id' => ['required', 'uuid'], 'document_number' => ['required', 'string', 'max:64'],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:999999999999'], 'transfer_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'bank_reference' => ['required', 'string', 'regex:/\A[A-Za-z0-9][A-Za-z0-9\/-]{3,79}\z/'],
            'proof' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:2048']]);
        $bytes = $request->file('proof')->get();
        abort_unless(is_string($bytes), 409);
        $receipt = $finance->settle($company, $reference, $input, $bytes);

        return $request->expectsJson() ? $this->json(['receipt_number' => $receipt->receipt_number, 'effect' => 'recorded_external_transfer'])
            : redirect()->route('admin.connect.billing.proof.show', [$company, $reference]);
    }

    public function settlementEvidence(int $company, string $reference, string $document, CommercialFinance $finance): Response
    {
        $this->reviewer($company);
        $bytes = $finance->settlementEvidence($company, $reference, $document);

        return response($bytes, 200, ['Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="reviewed-transfer"', 'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff']);
    }

    public function adjust(Request $request, int $company, string $reference, CommercialFinance $finance): JsonResponse|RedirectResponse
    {
        $this->reviewer($company);
        $input = $request->validate(['document_number' => ['required', 'string', 'max:64'], 'kind' => ['required',
            Rule::in([Adjustment::CREDIT, Adjustment::REFUND, Adjustment::REVERSAL])], 'amount_minor' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'reason' => ['required', 'string', 'max:500'], 'request_id' => ['required', 'uuid'],
            'external_reference' => ['nullable', 'required_if:kind,refund_record', 'string', 'max:120'],
            'reverses_adjustment_id' => ['nullable', 'required_if:kind,reversal', 'prohibited_unless:kind,reversal', 'integer', 'min:1']]);
        $row = $finance->adjust($company, $reference, $input);

        return $request->expectsJson() ? $this->json(['adjustment_id' => $row->id, 'effect' => 'evidence_only'])
            : redirect()->route('admin.connect.billing.proof.show', [$company, $reference]);
    }

    private function evidenceBytes(PaymentProof $proof): string
    {
        abort_unless(! $proof->file_pruned_at && is_string($proof->proof_path)
            && preg_match('~\Apayment-proofs/'.(int) $proof->company_id.'/connect/[A-Za-z0-9]+\.(?:jpe?g|png|pdf)\z~', $proof->proof_path),
            409, 'The original proof is unavailable.');
        $bytes = Storage::disk('local')->get($proof->proof_path);
        abort_unless(is_string($bytes) && is_string($proof->connect_evidence_hash)
            && hash_equals($proof->connect_evidence_hash, hash('sha256', $bytes)), 409, 'The original proof is unavailable.');

        return $bytes;
    }

    private function quote(int $companyId, string $reference, bool $lock = false): array
    {
        $quote = DB::table('connect_billing_quotes')->where('company_id', $companyId)
            ->where('reference', strtolower($reference))->when($lock, fn ($q) => $q->lockForUpdate())->first();
        abort_unless($quote, 404);
        $terms = BillingQuoteSnapshot::verified($quote);
        abort_unless($terms !== null && BillingQuoteSnapshot::payable($terms), 409, 'Quote unavailable.');

        if (app()->environment('production')) {
            abort_unless(ProductionPurchaseAdmission::permits($this->company($companyId, $lock), $terms['service']), 404);
        }

        return [$quote, $terms];
    }

    private function company(int $id, bool $lock = false): Company
    {
        $company = Company::query()->whereKey($id)->when($lock, fn ($q) => $q->lockForUpdate())->firstOrFail();
        abort_unless($company->isActive() && $company->status === 'approved', 403);

        return $company;
    }

    private function proof(int $company, int $quote)
    {
        return PaymentProof::where('company_id', $company)->where('connect_quote_id', $quote)
            ->where('request_type', PaymentProof::CONNECT_PURCHASE);
    }

    private function gate(int $company): void
    {
        abort_unless(ProductionPurchaseAdmission::enrolled($company)
            || (BankTransferClaim::enabled() && config('taxnest-connect-billing.activation_enabled') === true), 404);
        abort_if(ConnectOwner::delegatedSession(), 403);
    }

    private function reviewer(int $company): AdminUser
    {
        $this->gate($company);

        return AdminUser::requireBillingAdministrator();
    }

    private function owner(Request $request): User
    {
        $guard = explode('.', (string) $request->route()->getName())[0];
        abort_unless(in_array($guard, ['web', 'pos', 'fbrpos', 'health', 'schoolerp'], true), 403);
        $owner = auth($guard)->user()?->fresh();
        $this->gate((int) $owner?->company_id);
        abort_unless($owner instanceof User && ConnectOwner::account($owner), 403);

        return $owner;
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }

    private static function amount(int $minor): string
    {
        return sprintf('%d.%02d', intdiv($minor, 100), $minor % 100);
    }
}
