<?php

namespace App\Http\Controllers\TaxNestConnect;

use App\Services\TaxNestConnect\ProductionPurchaseAdmission;
use App\Models\AdminUser;
use App\Services\TaxNestConnect\ConnectOwner;
use App\Models\Company;
use App\Models\Subscription;
use App\Services\ProspectiveSubscriptionPolicy;
use App\Services\ScopedProductEntitlementService;
use App\Services\TaxNestConnect\BillingQuoteSnapshot;
use App\Services\TaxNestConnect\BankTransferClaim;
use App\Services\TaxNestConnect\CommercialRehearsal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class QuoteController
{
    private const CONNECT_PRODUCT = 'taxnest_connect';

    public function manage(int $company): \Illuminate\Http\Response
    {
        $this->authorize($company);
        $tenant = Company::query()->findOrFail($company);
        // Render the same verified snapshots that the machine contract exposes.
        $quotes = $this->index($company)->getData(true)['quotes'];

        return response()->view('admin.connect-quotes', [
            'tenant' => $tenant, 'quotes' => $quotes, 'requestId' => (string) Str::uuid(),
            'services' => app()->environment('production') ? [ProductionPurchaseAdmission::module($tenant)] : BillingQuoteSnapshot::SERVICES,
        ])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function saveFromForm(Request $request, int $company): \Illuminate\Http\RedirectResponse
    {
        $this->authorize($company);
        $amounts = [];
        foreach (['subtotal', 'discount', 'overage_unit'] as $field) {
            $amount = $request->input($field.'_pkr');
            if (! is_string($amount) || ! preg_match('/\A(0|[1-9][0-9]{0,9})(?:\.([0-9]{1,2}))?\z/', $amount, $m)) {
                throw ValidationException::withMessages([$field.'_pkr' => 'Enter a PKR amount with at most two decimal places.']);
            }
            $amounts[$field.'_minor'] = (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
        }
        $request->merge($amounts);
        $saved = $this->store($request, $company)->getData(true);

        return redirect()->route('admin.connect.billing.quotes.manage', [$company])
            ->with('connect_saved_quote', $saved['reference']);
    }

    public function index(int $company): JsonResponse
    {
        $this->authorize($company);
        $tenant = Company::query()->findOrFail($company);

        return $this->privateResponse(['quotes' => DB::table('connect_billing_quotes')
            ->where('company_id', $company)->orderByDesc('id')->limit(100)->get()
            ->filter(fn ($row) => ! app()->environment('production') || BillingQuoteSnapshot::verified($row) !== null)
            ->map(fn ($row) => $this->present($row))
            ->filter(fn ($offer) => ! app()->environment('production')
                || ProductionPurchaseAdmission::permits($tenant, $offer['terms']['service']))->values()]);
    }

    public function store(Request $request, int $company): JsonResponse
    {
        $actor = $this->authorize($company);
        $branding = $request->input('service') === BillingQuoteSnapshot::WHITE_LABEL;
        $input = $request->validate([
            'request_id' => ['required', 'uuid'],
            'service' => ['required', Rule::in(BillingQuoteSnapshot::SERVICES)],
            'term_months' => ['required', 'integer', Rule::in([1, 3, 6, 12])],
            'subtotal_minor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'discount_minor' => ['required', 'integer', 'min:0', 'lte:subtotal_minor'],
            'invoice_allowance' => $branding ? ['sometimes', 'integer', 'size:0'] : ['required', 'integer', 'min:1', 'max:10000000'],
            'overage_unit_minor' => $branding ? ['sometimes', 'integer', 'size:0'] : ['required', 'integer', 'min:0', 'max:1000000'],
            'expires_on' => ['required', 'date_format:Y-m-d'],
        ]);

        $snapshot = [
            'version' => 1,
            'currency' => 'PKR',
            'service' => $input['service'],
            'term_months' => (int) $input['term_months'],
            'subtotal_minor' => (int) $input['subtotal_minor'],
            'discount_minor' => (int) $input['discount_minor'],
            'quoted_total_minor' => (int) $input['subtotal_minor'] - (int) $input['discount_minor'],
            'invoice_allowance' => (int) ($input['invoice_allowance'] ?? 0),
            'overage_unit_minor' => (int) ($input['overage_unit_minor'] ?? 0),
            'expires_on' => $input['expires_on'],
        ];
        if (app()->environment('production')) {
            $snapshot['version'] = 2;
            $snapshot['environment'] = 'production';
        }
        $encoded = json_encode($snapshot, JSON_THROW_ON_ERROR);
        $requestId = strtolower($input['request_id']);
        $discountField = $request->routeIs('admin.connect.billing.quotes.save-form') ? 'discount_pkr' : 'discount_minor';

        return DB::transaction(function () use ($company, $actor, $snapshot, $encoded, $requestId, $discountField) {
            // Lock the canonical tenant once to serialize quote creation. The unique
            // constraint is an independent safeguard; no subscription rows are written.
            $tenant = Company::query()->whereKey($company)->lockForUpdate()->firstOrFail();
            if (app()->environment('production')) {
                abort_unless(ProductionPurchaseAdmission::permits($tenant, $snapshot['service']), 403);
            }
            $query = DB::table('connect_billing_quotes')->where('company_id', $company);
            $previous = (clone $query)->where('request_id', $requestId)->first();
            if ($previous !== null) {
                $saved = $this->present($previous);
                abort_unless(hash_equals($previous->snapshot_hash, hash('sha256', $encoded)), 409,
                    'This request ID was already used for different quote terms.');

                return $this->privateResponse($saved);
            }

            if (! BillingQuoteSnapshot::payable($snapshot)) {
                throw ValidationException::withMessages([$discountField => 'The discount must leave at least PKR 0.01 payable.']);
            }

            $today = today();
            $expiry = \Carbon\CarbonImmutable::createFromFormat('!Y-m-d', $snapshot['expires_on']);
            if ($expiry->lessThanOrEqualTo($today) || $expiry->greaterThan($today->copy()->addDays(365))) {
                throw ValidationException::withMessages(['expires_on' => 'Choose an expiry within the next 365 days.']);
            }

            $reference = Str::uuid()->toString();
            DB::table('connect_billing_quotes')->insert([
                'company_id' => $company,
                'created_by_admin_id' => $actor->getKey(),
                'reference' => $reference,
                'request_id' => $requestId,
                'snapshot' => $encoded,
                'snapshot_hash' => hash('sha256', $encoded),
                'created_at' => now(),
            ]);

            return $this->privateResponse($this->present($query->where('reference', $reference)->first()), 201);
        }, 3);
    }

    public function preflight(int $company, string $reference, ScopedProductEntitlementService $entitlements): JsonResponse
    {
        $this->authorize($company);
        $tenant = Company::query()->findOrFail($company);
        $quote = DB::table('connect_billing_quotes')->where('company_id', $company)
            ->where('reference', strtolower($reference))->first();
        abort_if($quote === null, 404);
        $offer = $this->present($quote);
        if (app()->environment('production')) {
            abort_unless(ProductionPurchaseAdmission::permits($tenant, $offer['terms']['service']), 404);
        }

        $existing = $tenant->activeSubscription()->first();
        $policy = ProspectiveSubscriptionPolicy::display($existing);
        // Report the existing product's lifecycle separately from the purchased Connect right.
        $phase = match (true) {
            $existing === null => null,
            $existing->hasLifecycleSnapshot() && $policy === null => 'unverified',
            $existing->hasActiveOverride() => 'override',
            $policy !== null => $policy['phase'],
            $existing->isExpired() => 'expired',
            $existing->isTrialActive() => 'trial',
            default => 'active',
        };

        $cycle = collect(['monthly', 'quarterly', 'semi_annual', 'annual'])
            ->first(fn (string $cycle) => Subscription::getMonthsForCycle($cycle) === $offer['terms']['term_months']);
        abort_if($cycle === null, 409, 'Quote term does not match a supported billing cycle.');

        $service = $offer['terms']['service'];
        abort_unless(in_array($service, BillingQuoteSnapshot::SERVICES, true), 503, 'Stored quote service could not be verified.');
        $entitlementStatus = ! Schema::hasTable('scoped_product_entitlements')
            ? 'unavailable'
            : ($entitlements->allows($tenant, self::CONNECT_PRODUCT, $service) ? 'active' : 'not_active');

        return $this->privateResponse([
            'quote' => $offer,
            'billing_cycle' => $cycle,
            'billing_cycle_label' => Subscription::getCycleLabel($cycle),
            'quote_state' => $offer['terms']['expires_on'] < today()->toDateString() ? 'expired' : 'valid',
            'existing_product_subscription' => ['phase' => $phase, 'changed' => false],
            'connect_entitlement' => ['service' => $service, 'status' => $entitlementStatus],
            'activation' => $offer['activation'] === 'review_required'
                ? ['status' => 'review_required', 'review_url' => route('admin.connect.billing.proof.show', [$company, $reference])]
                : [
                'status' => 'blocked',
                'requires' => ['approved_connect_purchase_workflow', 'durable_accepted_invoice_contract'],
            ],
        ]);
    }

    private function authorize(int $company): AdminUser
    {
        abort_unless(CommercialRehearsal::enabled() || ProductionPurchaseAdmission::enrolled($company), 404);
        abort_if(ConnectOwner::delegatedSession(), 403);
        $actor = AdminUser::requireBillingAdministrator();
        if (app()->environment('production')) {
            $tenant = Company::findOrFail($company);
            abort_unless(ProductionPurchaseAdmission::permits($tenant, ProductionPurchaseAdmission::module($tenant) ?? ''), 404);
        }
        abort_unless(Schema::hasTable('connect_billing_quotes'), 503);

        return $actor;
    }

    private function present(object $row): array
    {
        $terms = BillingQuoteSnapshot::verified($row);
        abort_if($terms === null, 503, 'Stored quote terms could not be verified.');

        return [
            'reference' => $row->reference,
            'terms' => $terms,
            'created_at' => $row->created_at,
            'activation' => BillingQuoteSnapshot::payable($terms) && (ProductionPurchaseAdmission::enrolled((int) $row->company_id)
                || (BankTransferClaim::enabled() && config('taxnest-connect-billing.activation_enabled') === true))
                ? 'review_required' : 'not_available',
        ];
    }

    private function privateResponse(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status)->header('Cache-Control', 'private, no-store');
    }
}
