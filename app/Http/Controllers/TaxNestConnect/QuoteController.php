<?php

namespace App\Http\Controllers\TaxNestConnect;

use App\Models\AdminUser;
use App\Models\Company;
use App\Models\Subscription;
use App\Services\ProspectiveSubscriptionPolicy;
use App\Services\ScopedProductEntitlementService;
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

    private const CONNECT_SERVICES = ['fbr_pos_ims', 'fbr_di', 'pra_eims'];

    public function index(int $company): JsonResponse
    {
        $this->authorize();
        Company::query()->findOrFail($company);

        return $this->privateResponse(['quotes' => DB::table('connect_billing_quotes')
            ->where('company_id', $company)->orderByDesc('id')->limit(100)->get()
            ->map(fn ($row) => $this->present($row))]);
    }

    public function store(Request $request, int $company): JsonResponse
    {
        $actor = $this->authorize();
        $input = $request->validate([
            'request_id' => ['required', 'uuid'],
            'service' => ['required', Rule::in(self::CONNECT_SERVICES)],
            'term_months' => ['required', 'integer', Rule::in([1, 3, 6, 12])],
            'subtotal_minor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'discount_minor' => ['required', 'integer', 'min:0', 'lte:subtotal_minor'],
            'invoice_allowance' => ['required', 'integer', 'min:1', 'max:10000000'],
            'overage_unit_minor' => ['required', 'integer', 'min:0', 'max:1000000'],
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
            'invoice_allowance' => (int) $input['invoice_allowance'],
            'overage_unit_minor' => (int) $input['overage_unit_minor'],
            'expires_on' => $input['expires_on'],
        ];
        $encoded = json_encode($snapshot, JSON_THROW_ON_ERROR);
        $requestId = strtolower($input['request_id']);

        return DB::transaction(function () use ($company, $actor, $snapshot, $encoded, $requestId) {
            // Lock the canonical tenant once to serialize quote creation. The unique
            // constraint is an independent safeguard; no subscription rows are written.
            Company::query()->whereKey($company)->lockForUpdate()->firstOrFail();
            $query = DB::table('connect_billing_quotes')->where('company_id', $company);
            $previous = (clone $query)->where('request_id', $requestId)->first();
            if ($previous !== null) {
                $saved = $this->present($previous);
                abort_unless(hash_equals($previous->snapshot_hash, hash('sha256', $encoded)), 409,
                    'This request ID was already used for different quote terms.');

                return $this->privateResponse($saved);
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
        $this->authorize();
        $tenant = Company::query()->findOrFail($company);
        $quote = DB::table('connect_billing_quotes')->where('company_id', $company)
            ->where('reference', strtolower($reference))->first();
        abort_if($quote === null, 404);
        $offer = $this->present($quote);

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
        abort_unless(in_array($service, self::CONNECT_SERVICES, true), 503, 'Stored quote service could not be verified.');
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
            'activation' => [
                'status' => 'blocked',
                'requires' => ['approved_connect_purchase_workflow', 'durable_accepted_invoice_contract'],
            ],
        ]);
    }

    private function authorize(): AdminUser
    {
        abort_unless(config('taxnest-connect-billing.enabled') === true, 404);
        abort_if(session('impersonation.readonly'), 403);
        $actor = AdminUser::requireBillingAdministrator();
        abort_unless(Schema::hasTable('connect_billing_quotes'), 503);

        return $actor;
    }

    private function present(object $row): array
    {
        try {
            $decoded = json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            abort(503, 'Stored quote terms could not be verified.');
        }

        // Some JSON engines normalize key order and whitespace. Rebuild the
        // original version 1 encoding before comparing its immutable digest.
        $keys = ['version', 'currency', 'service', 'term_months', 'subtotal_minor', 'discount_minor',
            'quoted_total_minor', 'invoice_allowance', 'overage_unit_minor', 'expires_on'];
        abort_unless(is_array($decoded) && count($decoded) === count($keys), 503,
            'Stored quote terms could not be verified.');
        $terms = [];
        foreach ($keys as $key) {
            abort_unless(array_key_exists($key, $decoded), 503, 'Stored quote terms could not be verified.');
            $terms[$key] = $decoded[$key];
        }
        abort_unless($terms['version'] === 1 && hash_equals($row->snapshot_hash,
            hash('sha256', json_encode($terms, JSON_THROW_ON_ERROR))), 503,
            'Stored quote terms could not be verified.');

        return [
            'reference' => $row->reference,
            'terms' => $terms,
            'created_at' => $row->created_at,
            'activation' => 'not_available',
        ];
    }

    private function privateResponse(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status)->header('Cache-Control', 'private, no-store');
    }
}
