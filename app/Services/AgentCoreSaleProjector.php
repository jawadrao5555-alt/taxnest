<?php

namespace App\Services;

use App\Http\Controllers\PosController;
use App\Models\AgentCoreEvent;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class AgentCoreSaleProjector
{
    public function project(Company $company, string $deviceUid, array $event, ?array $approvedHeldOffer = null): array
    {
        if (($event['event_type'] ?? '') !== 'sale.created') {
            return ['event_id' => $event['event_id'], 'status' => 'accepted'];
        }
        $scope = (array) ($event['scope'] ?? []);
        if ((string) ($scope['company_id'] ?? '') !== (string) $company->id ||
            (string) ($scope['device_id'] ?? '') !== $deviceUid) {
            throw ValidationException::withMessages(['scope' => ['Company/device scope mismatch.']]);
        }
        $payload = (array) ($event['payload'] ?? []);
        if (($payload['schema'] ?? '') !== 'pra.manual-immediate.v1') {
            throw ValidationException::withMessages(['payload' => ['Unsupported sale schema.']]);
        }
        $user = User::query()->where('company_id', $company->id)
            ->whereKey((int) ($scope['user_id'] ?? 0))->first();
        $allowedRoles = ['company_admin', 'pos_admin', 'pos_manager', 'pos_cashier'];
        if (!$user || !$user->is_active || $company->product_type !== 'pos' ||
            !in_array((string) ($user->pos_role ?: $user->role), $allowedRoles, true)) {
            throw ValidationException::withMessages(['scope.user_id' => ['Cashier is not authorized.']]);
        }
        $branchId = (int) ($scope['branch_id'] ?? 0);
        if (($scope['branch_id'] ?? null) === '0') {
            AgentCoreHeadOffice::assertEligible($company, $user);
            if ((empty($scope['_office_lease_id']) && empty($scope['_lease_id']))
                || !isset($payload['sale']['counter_reporting'])) {
                throw ValidationException::withMessages(['scope' => ['Missing counter authority.']]);
            }
            $branchId = null;
        } elseif ($branchId < 1 || !Schema::hasTable('branches') ||
            !DB::table('branches')->where('company_id', $company->id)->where('id', $branchId)->exists()) {
            throw ValidationException::withMessages(['scope.branch_id' => ['Branch scope mismatch.']]);
        }
        $role = app(\App\Services\BranchContextService::class)->effectiveRole($user);
        if ($branchId !== null && in_array($role, ['cashier', 'employee'], true) && (int) $user->default_branch_id !== $branchId) {
            throw ValidationException::withMessages(['scope.branch_id' => ['Cashier is not assigned to this branch.']]);
        }
        if ($branchId !== null && $role === 'manager') {
            $assigned = DB::table('branch_user')->where('user_id', $user->id)->where('branch_id', $branchId)->exists();
            if (!$assigned && (int) $user->default_branch_id !== $branchId) {
                throw ValidationException::withMessages(['scope.branch_id' => ['Manager is not assigned to this branch.']]);
            }
        }

        $sale = (array) ($payload['sale'] ?? []);
        if (!in_array($sale['payment_method'] ?? null, ['cash', 'card'], true) || empty($sale['offline_uuid'])) {
            throw ValidationException::withMessages(['payload.sale' => ['Unsupported payment or missing offline_uuid.']]);
        }
        // A counter sale lease authorizes neither Rider dispatch nor collection.
        // Do not let an immediate replay acquire those effects in storeInvoice.
        foreach (['rider_id', 'rider_assignment_revision', 'rider_settlement_id', 'rider_collection_amount',
                  'rider_partial_paid', 'delivery_credit_amount', 'delivery_status', 'assignment_ticket'] as $field) {
            if (isset($sale[$field])) {
                throw ValidationException::withMessages(['payload.sale' => ['Reconcile the original rider assignment and payment separately.']]);
            }
        }
        // A Local/PRA change while offline requires reconciliation. Replaying
        // facts can never select or disable the company's reporting channel.
        if (array_key_exists('counter_reporting', $sale)
            && ($sale['counter_reporting'] !== $user->praReportingEnabled($company)
                || ($sale['payment_method'] ?? null) !== 'cash'
                || !PosFeatureService::planAllows($company, 'offline_enabled'))) {
            throw ValidationException::withMessages(['payload.sale' => ['Counter reporting or authority changed. Review the original sale.']]);
        }
        if (!$approvedHeldOffer && collect($sale['items'] ?? [])->contains(fn($row)=>isset($row['held_offer']))) {
            PosPromotions::stale();
        }
        if ($approvedHeldOffer && !$company->inventory_enabled) PosPromotions::stale();
        if ($company->inventory_enabled) {
            if ($approvedHeldOffer) {
                $delegate = $approvedHeldOffer['delegate'] ?? $approvedHeldOffer['grants'][0]['delegate'] ?? null;
                if ($delegate !== null && (($delegate['lease_id'] ?? null) !== (string)($scope['_lease_id'] ?? '')
                    || ($delegate['user_id'] ?? null) !== (string)$user->id
                    || ($delegate['drawer'] ?? null) !== (string)($sale['terminal_id'] ?? '')
                    || ($delegate['drawer'] ?? null) !== (string)($sale['payment']['terminal_id'] ?? ''))) PosPromotions::stale();
                $checked = CounterOfferPrice::heldCash($company,$user,$scope,$sale,$approvedHeldOffer);
                $lots = $checked['grants'] ?? [$checked];
            } else {
                $lots = isset($sale['counter_offer']) ? CounterOfferPrice::verifyStock($company,$user,$event) : [];
            }
            $this->validateInventorySaleSnapshot($company, $sale, $lots);
            // Read-only expansion performs all tenant/id/quantity validation
            // before storeInvoice gets an opportunity to write anything.
            InventoryService::canonicalConsumptions((int) $company->id, $sale);
        }
        // The receipt carries sale facts, never authority to change the actor,
        // branch, queue timestamp or finalization mode of its scoped event.
        $requestData = array_replace($sale + ['order_type' => null], [
            'offline_queued_at' => $event['occurred_at'] ?? now()->toIso8601String(),
            'offline_queued_by' => $user->id,
            'offline_branch_id' => $branchId,
            'save_as_provisional' => false,
        ]);
        if (($requestData['discount_type'] ?? null) === 'fixed') {
            $requestData['discount_type'] = 'amount';
        }
        $request = Request::create('/pos/invoice/store', 'POST', $requestData);
        $request->headers->set('Accept', 'application/json');
        $request->attributes->set('agent_core_sale_branch_id', $branchId);
        if (!empty($lots)) {
            $request->attributes->set('counter_verified_lots',$lots);
        } elseif (isset($sale['counter_offer'])) {
            $request->attributes->set('counter_verified_offer', CounterOfferPrice::verify($company, $user, $event));
        }
        $saleFacts = array_diff_key($sale, array_flip([
            'offline_queued_at', 'offline_queued_by', 'offline_branch_id', 'save_as_provisional',
        ]));
        $request->attributes->set('agent_core_sale_fingerprint',
            hash('sha256', AgentCoreEventInboxService::canonicalJson($saleFacts)));
        if ($company->inventory_enabled) {
            // Request attributes are server-internal and cannot be supplied by
            // an HTTP client. They select the immutable snapshot stock path.
            $request->attributes->set('agent_core_inventory_sale', $sale);
        }
        $priorUser = Auth::guard('pos')->user();
        $hadCompany = app()->bound('currentCompanyId');
        $priorCompany = $hadCompany ? app('currentCompanyId') : null;
        $hadBranch = app()->bound('currentBranchId');
        $priorBranch = $hadBranch ? app('currentBranchId') : null;

        try {
            Auth::guard('pos')->setUser($user);
            app()->instance('currentCompanyId', $company->id);
            app()->instance('currentBranchId', $branchId);
            $expected = (float) (($payload['sale']['totals']['total_amount'] ?? null));
            $data = DB::transaction(function () use ($request, $expected, $sale, $company, $branchId, $user) {
                if ($lots = $request->attributes->get('counter_verified_lots')) {
                    CounterOfferStock::redeem($lots,$sale,$user->id,$company->id,$branchId);
                }
                $response = app(PosController::class)->storeInvoice($request);
                $decoded = method_exists($response, 'getData') ? (array) $response->getData(true) : [];
                if (($response->getStatusCode() ?? 500) >= 400 || !($decoded['success'] ?? false)) {
                    // storeInvoice owns duplicate recovery and validates replay
                    // identity. A rejected request must not be recovered by UUID alone.
                    throw ValidationException::withMessages([
                        'projection' => [(string) ($decoded['message'] ?? $decoded['error'] ?? 'Sale projection rejected.')],
                    ]);
                }
                if (!empty($lots) && !empty($decoded['replayed'])) PosPromotions::stale();
                if (abs((float) ($decoded['total_amount'] ?? 0) - $expected) > 0.001) {
                    throw ValidationException::withMessages([
                        'payload.sale.totals' => ['Authoritative total no longer matches the accepted snapshot.'],
                    ]);
                }
                return $decoded;
            });
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            if (!in_array($e->getStatusCode(), [403, 409], true)) {
                throw $e;
            }
            throw ValidationException::withMessages(['projection' => ['Receipt retry scope or sale details do not match.']]);
        } finally {
            if ($priorUser) Auth::guard('pos')->setUser($priorUser); else Auth::guard('pos')->forgetUser();
            if ($hadCompany) app()->instance('currentCompanyId', $priorCompany); else app()->forgetInstance('currentCompanyId');
            if ($hadBranch) app()->instance('currentBranchId', $priorBranch); else app()->forgetInstance('currentBranchId');
        }

        return [
            'event_id' => $event['event_id'],
            'status' => 'projected',
            'transaction_id' => $data['transaction_id'],
            'invoice_number' => $data['invoice_number'],
            'pra_status' => $data['pra_status'] ?? null,
            'replayed' => (bool) ($data['replayed'] ?? false),
            ...(!empty($data['receipt_unavailable']) ? ['receipt_unavailable' => true] : []),
        ];
    }

    private function validateInventorySaleSnapshot(Company $company, array $sale, array $lots): void
    {
        $items = $sale['items'] ?? null;
        $totals = $sale['totals'] ?? null;
        if (!is_array($items) || !$items || !is_array($totals)
            || empty($sale['business_date'])
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $sale['business_date'])) {
            throw ValidationException::withMessages(['payload.sale' => ['Complete immutable items and totals are required.']]);
        }
        $subtotal = 0;
        foreach ($items as $index => $line) {
            $tax = is_array($line) ? ($line['tax_snapshot'] ?? null) : null;
            if (!is_array($line)
                || trim((string) ($line['line_id'] ?? '')) === ''
                || !is_numeric($line['quantity'] ?? null)
                || (float) $line['quantity'] < 1
                || abs((float) $line['quantity'] - round((float) $line['quantity'])) > 0.000001
                || !is_numeric($line['unit_price'] ?? null)
                || (float) $line['unit_price'] < 0
                || !array_key_exists('recipe_snapshot', $line)
                || !is_array($line['recipe_snapshot'])
                || !is_bool($line['has_recipe'] ?? null)
                || (($line['has_recipe'] === true) !== !empty($line['recipe_snapshot']))
                || !is_array($tax)
                || !is_int($tax['rate_basis_points'] ?? null)
                || !is_bool($tax['exempt'] ?? null)
                || !is_bool($tax['inclusive'] ?? null)
                || !array_key_exists('menu_rate_basis_points', $tax)) {
                throw ValidationException::withMessages(['payload.sale.items' => ['Immutable line quantity, price, and recipe snapshot are invalid.']]);
            }
            $lineTotal = round((float) $line['quantity'] * (float) $line['unit_price'], 2);
            if ($lots) $lineTotal = $lots[$index]['net'];
            if (isset($line['line_total']) && abs((float) $line['line_total'] - $lineTotal) > 0.001) {
                throw ValidationException::withMessages(['payload.sale.items' => ['Immutable line total is inconsistent.']]);
            }
            $subtotal = round($subtotal + $lineTotal, 2);
        }
        foreach (['subtotal', 'discount_amount', 'tax_amount', 'total_amount'] as $field) {
            if (!is_numeric($totals[$field] ?? null) || !is_finite((float) $totals[$field]) || (float) $totals[$field] < 0) {
                throw ValidationException::withMessages(['payload.sale.totals' => ['Immutable totals are invalid.']]);
            }
        }
        if (abs($subtotal - (float) $totals['subtotal']) > 0.001
            || (float) $totals['discount_amount'] > $subtotal) {
            throw ValidationException::withMessages(['payload.sale.totals' => ['Immutable subtotal or discount is inconsistent.']]);
        }
        $expected = !empty($totals['tax_inclusive'])
            ? $subtotal - (float) $totals['discount_amount']
            : $subtotal - (float) $totals['discount_amount'] + (float) $totals['tax_amount'];
        if (abs(round($expected, 2) - (float) $totals['total_amount']) > 0.001) {
            throw ValidationException::withMessages(['payload.sale.totals' => ['Immutable total is inconsistent.']]);
        }
    }
}