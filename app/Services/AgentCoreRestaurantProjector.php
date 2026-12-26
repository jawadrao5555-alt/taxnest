<?php

namespace App\Services;

use App\Models\AgentCoreEvent;
use App\Models\Company;
use App\Models\PosProduct;
use App\Models\PosDeal;
use App\Models\PosPrintJob;
use App\Models\PosService;
use App\Models\PosStation;
use App\Models\PosTransaction;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\RestaurantTable;
use App\Support\PosKitchenLines;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Projects the Local Core restaurant vocabulary without an HTTP/auth context.
 *
 * Lease and event-envelope verification deliberately live outside this class.
 * Every mutable domain row is nevertheless tenant constrained and locked here.
 */
final class AgentCoreRestaurantProjector
{
    use ProjectsHeldOffer;

    private const OPEN = ['held', 'preparing', 'ready'];

    public function __construct(
        private AgentCoreAggregateMap $aggregates,
        private AgentCoreSaleProjector $sales,
    ) {}

    public function project(Company $company, AgentCoreEvent $event, array $data, array $scope = []): AgentCoreProjectionOutcome
    {
        $envelope = (array) ($event->payload ?? []);
        if (isset($data['payload']['data']) && is_array($data['payload']['data'])) {
            $scope = (array) ($data['scope'] ?? $scope);
            $data = $data['payload']['data'];
        } elseif (isset($data['data']) && is_array($data['data'])) {
            $data = $data['data'];
        }
        $scope = $scope ?: (array) ($event->event_scope ?? []);
        if (\App\Support\PosFulfillment::isMixed($data['items'] ?? [], $data['order_type'] ?? null)) {
            return $this->reject($event, 'mixed_service_requires_online', 'Mixed service must be saved online; this Local Core event has not changed the bill.');
        }
        $command = (string) ($envelope['command_type'] ?? $data['command_type'] ?? '');
        $aggregate = (string) ($envelope['aggregate_id'] ?? $data['aggregate_id'] ?? '');
        $revision = (int) ($envelope['aggregate_revision'] ?? $data['aggregate_revision'] ?? 0);

        if ((string) ($scope['company_id'] ?? $company->id) !== (string) $company->id || (empty($scope['branch_id'])
            && !(($scope['branch_id'] ?? null) === '0' && !empty($scope['_lease_id'])))) {
            return $this->reject($event, 'scope_mismatch', 'Canonical company and branch scope do not match.');
        }
        if (!Schema::hasTable('restaurant_orders') || !Schema::hasTable('restaurant_order_items')) {
            return $this->retry($event, 'restaurant-schema', 'Restaurant projection schema is unavailable.');
        }
        if ($aggregate === '' || $revision < 1) {
            return $this->reject($event, 'invalid_envelope', 'A canonical aggregate id and revision are required.');
        }
        if ($command === 'order.line.add' && $this->branchId($event) === 0
            && (!$company->restaurant_mode || ($scope['branch_id'] ?? null) !== '0'
                || !is_string($data['repeat_line_id'] ?? null) || $data['repeat_line_id'] === ''
                || array_diff(array_keys($data), ['business_date', 'repeat_line_id', 'repeat_quantity', 'addition_note']))) {
            return $this->reject($event, 'repeat_conflict', 'Head office may repeat only the original kitchen item.');
        }
        $nextRevision = $this->nextRevision($company, $event, $aggregate, $scope);
        if ($revision < $nextRevision) {
            return $this->reject($event, 'revision_conflict', 'Aggregate revision is stale.');
        }
        if ($revision > $nextRevision) {
            return $this->retry($event, 'aggregate-revision:' . $event->device_uid . ':' . $aggregate . ':' . $nextRevision, 'An earlier aggregate revision is not projected yet.');
        }
        $domainAggregate = $aggregate;
        if (in_array($command, ['table.claim', 'table.release'], true)) {
            $domainAggregate = (string) ($data['order_id'] ?? '');
            if ($domainAggregate === '' && $command === 'table.release') {
                $domainAggregate = $this->mappedTableOrderAggregate($company, $event, $aggregate) ?? '';
            }
            $data['table_aggregate_id'] = $aggregate;
        }
        if ($command === 'table.shift') {
            $domainAggregate = (string) ($data['order_id'] ?? '');
            $data['source_table_aggregate_id'] = $aggregate;
            $data['target_table_aggregate_id'] = (string) ($data['target_table_id'] ?? '');
        }
        if ($revision === 1 && str_starts_with($command, 'order.')
            && !in_array($command, ['order.hold', 'order.open', 'order.opened'], true)) {
            return $this->missingOrder($event, $domainAggregate);
        }

        try {
            return match ($command) {
                'order.hold' => $this->hold($company, $event, $data, $scope, $domainAggregate),
                'order.open', 'order.opened' => $this->open($company, $event, $data, $scope, $domainAggregate),
                'order.amend', 'order.amended' => $this->amend($company, $event, $data, $scope, $domainAggregate),
                'order.line.correct' => $this->repeatLine($company, $event, $data, $scope, $domainAggregate),
                'order.line.add' => isset($data['repeat_line_id'])
                    ? $this->repeatLine($company, $event, $data, $scope, $domainAggregate)
                    : $this->addLine($company, $event, $data, $scope, $domainAggregate),
                'order.line.consume' => $this->consumeLine($company, $event, $data, $scope, $domainAggregate),
                'order.claim', 'order.claimed' => $this->claim($company, $event, $data, $scope, $domainAggregate),
                'order.settle', 'order.settled' => $this->settle($company, $event, $data, $scope, $domainAggregate),
                'order.cancel', 'order.cancelled' => $this->cancel($company, $event, $data, $scope, $domainAggregate),
                'table.claim', 'table.assign', 'table.assigned' => $this->assignTable($company, $event, $data, $scope, $domainAggregate, false),
                'table.shift', 'table.shifted' => $this->assignTable($company, $event, $data, $scope, $domainAggregate, true),
                'table.release', 'table.released' => $this->releaseTable($company, $event, $data, $scope, $domainAggregate),
                'kot.request', 'kot.requested' => $this->requestKot($company, $event, $data, $scope, $aggregate),
                'kot.print', 'kot.printed' => $this->markKotPrinted($company, $event, $data, $scope, $aggregate),
                'print.complete' => $this->localKotPrinted($company, $event, $data, $scope, $aggregate),
                'print.fail' => $this->localKotHandedBack($company, $event, $data, $scope, $aggregate),
                default => $this->reject($event, 'unsupported_command', 'Unsupported restaurant command.'),
            };
        } catch (RestaurantProjectionConflict $conflict) {
            return $this->reject($event, 'table_conflict', $conflict->getMessage());
        } catch (ValidationException $exception) {
            $errors = $exception->errors();
            $messages = reset($errors);
            return $this->reject($event, 'sale_rejected', (string) ($messages[0] ?? 'Sale projection was rejected.'));
        } catch (\Throwable $exception) {
            report($exception);
            return $this->retry($event, 'restaurant-projection', 'Restaurant projection failed transiently and may be retried.');
        }
    }

    // A signed command authenticates its sender. The immediate-cash proof
    // does not grant pricing or replacement rights on a held order.
    private function unsupportedHeldTerms(array $row): bool
    {
        $fields = ['promotion_quote','promotion_snapshot','counter_offer','cash_offer','cash_proof',
            'held_offer_policy','replacement_product_id','replacement_line','replacement_ticket','substitution'];
        foreach ([$row, $row['totals'] ?? [], ...array_values((array)($row['lines'] ?? [])),
            ...array_values((array)($row['items'] ?? []))] as $part) {
            if (!is_array($part)) continue;
            foreach ($fields as $key) if (isset($part[$key])) return true;
        }
        return false;
    }

    private function hold(Company $company, AgentCoreEvent $event, array $data, array $scope, string $aggregate): AgentCoreProjectionOutcome
    {
        $snapshot = (array) ($data['order_snapshot'] ?? []);
        if ($this->unsupportedHeldTerms($data) || $this->unsupportedHeldTerms($snapshot)) {
            return $this->reject($event,'held_terms_unavailable','No signed held promotion or replacement authority.');
        }
        $userId = $this->scopeUser($company, $scope);
        $businessDate = (string) ($snapshot['business_date'] ?? '');
        $type = (string) ($snapshot['order_type'] ?? 'dine_in');
        if (!$snapshot || (string) ($snapshot['order_id'] ?? '') !== $aggregate
            || !$userId || !$this->date($businessDate)) {
            return $this->reject($event, 'invalid_order_snapshot', 'A complete order snapshot, business date, and tenant user are required.');
        }
        if (!in_array($type, ['dine_in', 'takeaway', 'delivery'], true)) {
            return $this->reject($event, 'invalid_order_type', 'Order type is invalid.');
        }
        $lineInput = $snapshot['lines'] ?? null;
        if (!is_array($lineInput) || $lineInput === []) {
            return $this->reject($event, 'lines_required', 'A held order snapshot must contain all immutable lines.');
        }
        foreach ($lineInput as $line) {
            if (!is_array($line) || trim((string) ($line['line_id'] ?? '')) === '') {
                return $this->reject($event, 'invalid_line', 'Every held line requires an opaque line_id.');
            }
        }
        $heldGrant = null;
        if (array_column($lineInput,'held_offer')) {
            $tickets = $data['kot_document']['lines'] ?? null;
            if (!array_is_list($lineInput) || $type !== 'takeaway' || !empty($snapshot['table_id'])
                || !empty($snapshot['server_table_id']) || !is_array($tickets) || count($tickets) !== count($lineInput)) {
                PosPromotions::stale();
            }
            foreach ($lineInput as $index=>$candidate) {
                $row = $tickets[$index] ?? [];
                if (($row['line_id'] ?? null) !== $candidate['line_id'] || ($row['name'] ?? '') !== ($candidate['name'] ?? null)
                    || ($row['special_notes'] ?? '') !== ($candidate['special_notes'] ?? $candidate['notes'] ?? '')
                    || ($row['quantity'] ?? null) !== ($candidate['quantity'] ?? null)) PosPromotions::stale();
            }
            $heldGrant = $this->heldTermsForLines($company,$event,$lineInput,$businessDate);
            $this->heldOperator($company,$event,['held_grant'=>$heldGrant,'held_by'=>$userId,
                'device_uid'=>$event->device_uid,'order_snapshot'=>$snapshot]);
            foreach ($this->heldTotals($heldGrant) as $key=>$amount) {
                if (($snapshot['totals'][$key] ?? null) !== $amount) PosPromotions::stale();
            }
            if (($snapshot['totals']['tax_inclusive'] ?? null) !== ($heldGrant['stock_mode'] !== 'exclusive')) PosPromotions::stale();
        }
        $lineIds = array_map(fn (array $line) => (string) $line['line_id'], $lineInput);
        if (count($lineIds) !== count(array_unique($lineIds))) {
            return $this->reject($event, 'invalid_line', 'Held line identifiers must be unique.');
        }
        $lines = $this->resolveLines($company, $event, $lineInput, $type);
        if ($lines instanceof AgentCoreProjectionOutcome) return $lines;
        $totals = (array) ($snapshot['totals'] ?? []);
        $calculatedSubtotal = round(array_sum(array_column($lines, 'subtotal')), 2);
        $snapshotSubtotal = isset($totals['subtotal_cents'])
            ? ((int) $totals['subtotal_cents']) / 100 : ($totals['subtotal'] ?? null);
        $discount = isset($totals['discount_cents'])
            ? ((int) $totals['discount_cents']) / 100 : round((float) ($totals['discount_amount'] ?? 0), 2);
        $tax = isset($totals['tax_cents'])
            ? ((int) $totals['tax_cents']) / 100 : round((float) ($totals['tax_amount'] ?? 0), 2);
        $total = isset($totals['total_cents'])
            ? ((int) $totals['total_cents']) / 100 : round((float) ($totals['total_amount'] ?? ($calculatedSubtotal - $discount + $tax)), 2);
        $expectedTotal = round($calculatedSubtotal - $discount + $tax, 2);
        if ($heldGrant) {
            $expectedTotal = $heldGrant['total'];
        } elseif (($totals['tax_inclusive'] ?? false) === true) {
            // Cash menu prices already include tax. Rebuild the exact split with
            // the same helper as storeInvoice before writing any order or KOT.
            $basis = $lineInput[0]['tax_snapshot']['rate_basis_points'] ?? null;
            if (!is_int($basis) || $basis < 0 || $discount < 0 || $discount > $calculatedSubtotal
                || !Schema::hasColumn('pos_transactions', 'tax_inclusive')
                || !in_array($company->posTaxPricingMode(), ['inclusive', 'inclusive_card_save'], true)) {
                return $this->reject($event, 'inclusive_context', 'Reconcile the original menu pricing mode.');
            }
            $taxable = 0.0;
            foreach ($lineInput as $index => $line) {
                $facts = $line['tax_snapshot'] ?? [];
                if (($facts['inclusive'] ?? false) !== true || !is_bool($facts['exempt'] ?? null)
                    || ($facts['rate_basis_points'] ?? null) !== $basis
                    || ($facts['menu_rate_basis_points'] ?? $basis) !== $basis) {
                    return $this->reject($event, 'inclusive_context', 'Inconsistent inclusive cash pricing.');
                }
                if (!$facts['exempt']) $taxable += (float) $lines[$index]['subtotal'];
            }
            $header = PosTaxMath::inclusiveHeader($calculatedSubtotal, $taxable, $discount, $basis / 100);
            if (abs($header['tax_amount'] - $tax) > 0.009) {
                return $this->reject($event, 'totals_mismatch', 'Frozen inclusive tax does not match the menu.');
            }
            $expectedTotal = $header['total_amount'];
        }
        if ($snapshotSubtotal === null
            || abs((float) $snapshotSubtotal - $calculatedSubtotal) > 0.009
            || abs($total - $expectedTotal) > 0.009) {
            return $this->reject($event, 'totals_mismatch', 'Frozen order totals do not match the immutable lines.');
        }

        $tableAggregate = (string) ($snapshot['table_id'] ?? '');
        $tableId = $this->numericId($snapshot['server_table_id'] ?? null)
            ?? $this->numericId($tableAggregate)
            ?? ($tableAggregate !== '' ? $this->mappedTableId($company, $event, $tableAggregate) : null);
        if ($tableAggregate !== '' && !$tableId) {
            return $this->retry($event, 'restaurant-table:' . $event->device_uid . ':' . $tableAggregate, 'The Local Core table mapping is not projected yet.');
        }
        $snapshotHash = hash('sha256', json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));

        $kotDocument = $data['kot_document'] ?? null;
        $confirmBeforeRetry = $heldGrant !== null || ($data['handoff_policy'] ?? null) === 'confirm_before_retry';
        return DB::transaction(function () use (
            $company, $event, $aggregate, $snapshot, $snapshotHash, $userId, $type,
            $lines, $lineInput, $discount, $tax, $total, $totals, $tableId, $tableAggregate, $kotDocument, $confirmBeforeRetry, $heldGrant
        ): AgentCoreProjectionOutcome {
            Company::whereKey($company->id)->lockForUpdate()->first();
            $existingMap = $this->aggregates->resolve(
                (int) $company->id, $this->branchId($event),
                'restaurant_order', $aggregate, 'restaurant_order'
            );
            if ($existingMap) {
                $order = RestaurantOrder::where('company_id', $company->id)->find((int) $existingMap->cloud_id);
                if ($order && hash_equals((string) (($existingMap->metadata ?? [])['snapshot_hash'] ?? ''), $snapshotHash)) {
                    return $this->done($event, [
                        'order_id' => $order->id, 'order_aggregate_id' => $aggregate,
                        'order_status' => $order->status, 'replayed' => true,
                    ]);
                }
                return $this->reject($event, 'aggregate_conflict', 'Order aggregate was already held with a different snapshot.');
            }

            $order = new RestaurantOrder($this->orderFields($snapshot, $type, $userId));
            if (isset($snapshot['delivery_handoff'])) {
                $contact = $snapshot['customer_ref'] ?? [];
                $customer = \App\Models\PosCustomer::where('company_id', $company->id)
                    ->where('is_active', true)->lockForUpdate()->find($this->numericId($contact['id'] ?? null));
                if ($type !== 'delivery' || $tableId || $snapshot['delivery_handoff'] !== 'cloud_collection_v1'
                    || ($snapshot['delivery_collection_mode'] ?? null) !== 'rider'
                    || !$customer || !$customer->phone || !$customer->address
                    || $customer->phone !== ($contact['phone'] ?? null) || $customer->name !== ($contact['name'] ?? null)
                    || $customer->address !== ($snapshot['delivery_address'] ?? null)
                    || \App\Support\PosFulfillment::isMixed($lineInput, $type)
                    || !Schema::hasColumn('restaurant_orders','delivery_collection_mode')) {
                    return $this->reject($event, 'delivery_conflict', 'Reconcile the original delivery contact before collection.');
                }
                $order->fill(['customer_id' => $customer->id, 'customer_name' => $customer->name,
                    'customer_phone' => $customer->phone, 'delivery_collection_mode' => 'rider']);
            }
            if (Schema::hasColumn('restaurant_orders', 'held_billing_stream')) {
                $cashier = \App\Models\User::where('company_id', $company->id)->findOrFail($userId);
                $billing = $cashier->posBillingScopeExplicit();
                $order->held_billing_stream = $billing === 'both' ? null : $billing;
            }
            $order->company_id = $company->id;
            $order->order_number = (string) ($snapshot['order_number']
                ?? ('LC-' . $company->id . '-' . substr(hash('sha256', $event->device_uid . '|' . $aggregate), 0, 20)));
            $order->status = 'held';
            $order->source = 'agent_core';
            $order->save();
            if ($heldGrant) {
                $reservations = $heldGrant['grants'] ?? [$heldGrant];
                usort($reservations,fn($a,$b)=>$a['lot'] <=> $b['lot']);
                foreach ($reservations as $lot) CounterOfferStock::reserveHeld($order->id,$lot);
            }
            foreach ($lines as $index => $line) {
                unset($line['id']);
                $item = new RestaurantOrderItem($line);
                $item->order_id = $order->id;
                $item->save();
                $localLineId = (string) $lineInput[$index]['line_id'];
                $this->aggregates->bind(
                    (int) $company->id, $this->branchId($event), 'restaurant_order_line',
                    $this->lineAggregate($aggregate, $localLineId),
                    'restaurant_order_item', (int) $item->id,
                    ['order_aggregate_id' => $aggregate, 'line_id' => $localLineId],
                );
            }
            $this->recalculate($order, array_merge($snapshot, [
                'discount_amount' => $discount,
                'tax_amount' => $tax,
                'total_cents' => (int) round($total * 100),
            ]));
            // Offline KOT (Sep 2026): when the hold carried a kot_document the
            // shop PC is printing the kitchen slip itself from its local
            // print_queue. Record a LOCAL HANDOFF for the kitchen lines (the
            // cloud KOT paths skip them while it is fresh) — but do NOT stamp
            // them printed: that happens only on the shop PC's durable
            // print.complete ack (localKotPrinted), or the cloud prints them
            // itself when the handoff is given back / times out.
            $handoffIds = [];
            if (is_array($kotDocument) && !empty($kotDocument['lines'])) {
                $handoffIds = PosKitchenLines::scope($order->items())->pluck('id')->map(fn ($id) => (int) $id)->all();
                if ($handoffIds) {
                    $handoff = KotPrintService::openLocalHandoff(
                        $company, $order, $aggregate, $handoffIds, (string) $event->device_uid,
                        $userId, now(), $confirmBeforeRetry,
                    );
                    if ($confirmBeforeRetry && !$handoff) {
                        // Roll back the projection instead of publishing an
                        // apparently unowned kitchen slip to automatic pickup.
                        throw new \RuntimeException('Local KOT ownership unavailable.');
                    }
                }
            }
            if ($tableId) {
                $error = $this->lockedAssign($company, $order, $tableId, false);
                if ($error !== null) throw new RestaurantProjectionConflict($error);
                if ($tableAggregate !== '') {
                    $this->aggregates->bind(
                        (int) $company->id, $this->branchId($event),
                        'restaurant_table', $tableAggregate, 'restaurant_table', $tableId,
                    );
                }
            }
            $this->aggregates->bind(
                (int) $company->id, $this->branchId($event), 'restaurant_order', $aggregate,
                'restaurant_order', (int) $order->id, [
                    'business_date' => (string) $snapshot['business_date'],
                    'device_uid' => (string) $event->device_uid,
                    'aggregate_revision' => (int) (((array) $event->payload)['aggregate_revision'] ?? 1),
                    'local_kot_item_ids' => $handoffIds,
                    'held_by' => $userId,
                    ...($heldGrant ? ['held_grant'=>$heldGrant] : []),
                    'snapshot_hash' => $snapshotHash,
                    'order_snapshot' => $snapshot,
                ],
            );
            return $this->done($event, [
                'order_id' => $order->id, 'order_aggregate_id' => $aggregate,
                'order_status' => 'held', 'replayed' => false,
            ]);
        });
    }

    private function open(Company $company, AgentCoreEvent $event, array $data, array $scope, string $aggregate): AgentCoreProjectionOutcome
    {
        $canonical = (string) (($event->payload ?? [])['command_type'] ?? '') === 'order.open';
        $orderId = $canonical ? null : $this->numericId($data['order_id'] ?? $aggregate);
        $userId = $this->scopeUser($company, $scope);
        $businessDate = (string) ($data['business_date'] ?? '');
        if (!$userId || !$this->date($businessDate)) {
            return $this->reject($event, 'invalid_order', 'business_date and a tenant user are required.');
        }
        if ($orderId && RestaurantOrder::where('company_id', $company->id)->whereKey($orderId)->exists()) {
            return $this->reject($event, 'already_exists', 'Order already exists.');
        }
        $type = (string) ($data['order_type'] ?? 'dine_in');
        if (!in_array($type, ['dine_in', 'takeaway', 'delivery'], true)) {
            return $this->reject($event, 'invalid_order_type', 'Order type is invalid.');
        }
        $lines = $this->resolveLines($company, $event, (array) ($data['lines'] ?? $data['items'] ?? []), $type);
        if ($lines instanceof AgentCoreProjectionOutcome) {
            return $lines;
        }
        $tableAggregate = (string) ($data['table_id'] ?? '');
        $openTableId = $this->numericId($data['server_table_id'] ?? null)
            ?? $this->numericId($tableAggregate)
            ?? ($tableAggregate !== '' ? $this->mappedTableId($company, $event, $tableAggregate) : null);
        if ($tableAggregate !== '' && !$openTableId) {
            return $this->retry($event, 'restaurant-table:' . $event->device_uid . ':' . $tableAggregate, 'The Local Core table mapping is not projected yet.');
        }

        return DB::transaction(function () use ($company, $event, $data, $scope, $aggregate, $orderId, $userId, $type, $lines, $openTableId): AgentCoreProjectionOutcome {
            // Serializes first-writer mapping creation, including two devices
            // concurrently opening the same opaque aggregate in this tenant.
            Company::whereKey($company->id)->lockForUpdate()->first();
            if ($this->mappedOrderId($company, $event, $aggregate)) {
                return $this->reject($event, 'already_exists', 'Order aggregate is already mapped.');
            }
            $order = new RestaurantOrder($this->orderFields($data, $type, $userId));
            if ($orderId) $order->id = $orderId;
            $order->company_id = $company->id;
            $order->order_number = (string) ($data['order_number'] ?? ('LC-' . $company->id . '-' . substr(hash('sha256', $event->device_uid . '|' . $aggregate), 0, 20)));
            $order->status = 'held';
            $order->source = (string) ($data['source'] ?? 'agent_core');
            $order->save();
            $this->replaceLines($order, $lines);
            $this->recalculate($order, $data);

            if ($openTableId) {
                $assigned = $this->lockedAssign($company, $order, $openTableId, false);
                if ($assigned !== null) {
                    throw new RestaurantProjectionConflict($assigned);
                }
            }
            $this->aggregates->bind(
                (int) $company->id, $this->branchId($event), 'restaurant_order', $aggregate,
                'restaurant_order', (int) $order->id, [
                    'business_date' => (string) $data['business_date'],
                    'device_uid' => (string) $event->device_uid,
                ],
            );
            return $this->done($event, [
                'order_id' => $order->id, 'order_aggregate_id' => $aggregate,
                'order_status' => $order->status,
            ]);
        });
    }

    // The printer may have received the original before its durable ACK.
    // Keep original line IDs stable throughout that uncertainty.
    private function kitchenHandoff(Company $company, AgentCoreEvent $event, string $aggregate, RestaurantOrder $order): bool
    {
        $mapping = $this->aggregates->resolve($company->id, $this->branchId($event), 'restaurant_order', $aggregate, 'restaurant_order');
        return !empty($mapping?->metadata['local_kot_item_ids']) || $order->items()->whereNotNull('kot_printed_at')->exists();
    }

    private function amend(Company $company, AgentCoreEvent $event, array $data, array $scope, string $aggregate): AgentCoreProjectionOutcome
    {
        if (!array_key_exists('lines', $data) && !array_key_exists('items', $data)) {
            return $this->reject($event, 'lines_required', 'An amendment must contain the complete canonical line set.');
        }
        $order = $this->order($company, $event, $data, $aggregate);
        if (!$order) return $this->missingOrder($event, $aggregate);
        $lines = $this->resolveLines($company, $event, (array) ($data['lines'] ?? $data['items']), $order->order_type);
        if ($lines instanceof AgentCoreProjectionOutcome) return $lines;

        return DB::transaction(function () use ($company, $event, $data, $aggregate, $lines): AgentCoreProjectionOutcome {
            $order = $this->lockedOrder($company, $event, $data, $aggregate);
            if (!$order || !in_array($order->status, self::OPEN, true)) {
                return $this->reject($event, 'order_closed', 'Only an open order may be amended.');
            }
            if ($this->kitchenHandoff($company, $event, $aggregate, $order)) {
                return $this->reject($event, 'kot_lines_immutable', 'Reconcile the original kitchen ticket before replacing lines.');
            }
            $this->replaceLines($order, $lines);
            $order->fill($this->orderFields($data, $order->order_type, (int) $order->created_by))->save();
            $this->recalculate($order, $data);
            return $this->done($event, ['order_id' => $order->id, 'order_status' => $order->status]);
        });
    }

    // A signed quantity reduction cannot change a recipe, convert it to a
    // direct product, or release ingredients already marked as prepared.
    private function correctionRecipeMatches(Company $company, array $line): bool
    {
        $product = (int)($line['product_id'] ?? 0);
        $parts = $line['recipe_snapshot'] ?? [];
        $current = CounterRecipeStock::current($company->id,$product);
        if (!$current && !$parts) return empty($line['has_recipe']);
        if (!$company->inventory_enabled || ($line['has_recipe'] ?? null) !== true
            || !empty($line['direct_consumption_snapshot']) || !is_array($parts)
            || count($parts) !== count($current)) return false;
        $ids = [];
        foreach ($current as $i=>$row) {
            $part = $parts[$i] ?? [];
            if (($part['stock_id'] ?? null) !== $row['stock_id']
                || ($part['version'] ?? null) !== $row['version']
                || (!is_int($part['quantity'] ?? null) && !is_float($part['quantity'] ?? null))
                || (float)$part['quantity'] !== $row['quantity']) return false;
            $ids[] = (int) substr($row['stock_id'],strlen('ingredient-'));
        }
        return count($ids) === DB::table('ingredients')->where('company_id',$company->id)
            ->where('is_active',true)->whereIn('id',$ids)->count();
    }

    /** Repeat one or two original units. Never take a client price, recipe or order replacement. */
    private function repeatLine(Company $company, AgentCoreEvent $event, array $data, array $scope, string $aggregate): AgentCoreProjectionOutcome
    {
        return DB::transaction(function () use ($company, $event, $data, $scope, $aggregate) {
            $order = $this->lockedOrder($company, $event, [], $aggregate);
            if (!$order) return $this->missingOrder($event, $aggregate);
            $branch = $this->branchId($event);
            $mapping = $this->aggregates->resolve($company->id, $branch, 'restaurant_order', $aggregate, 'restaurant_order');
            $meta = $mapping?->metadata ?? [];
            if (!empty($meta['held_grant'])) {
                return $this->editHeldOffer($company,$event,$order,$mapping,$data,$aggregate);
            }
            $snapshot = $meta['amended_snapshot'] ?? $meta['order_snapshot'] ?? [];
            $revision = $meta['aggregate_revision'] ?? null;
            $line = $snapshot['lines'][0] ?? [];
            $price = $line['unit_price_cents'] ?? 0;
            $initial = $line['quantity'] ?? null;
            if (!is_int($initial) || $initial < 1 || $initial >= 200 || !is_int($revision) || $revision < 1 || $revision >= 200) {
                return $this->reject($event, 'repeat_conflict', 'Reconcile the original quantity.');
            }
            $correcting = ($event->payload['command_type'] ?? null) === 'order.line.correct';
            if ($this->unsupportedHeldTerms($snapshot) || (!$correcting &&
                array_diff(array_keys($data), ['business_date','repeat_line_id','repeat_quantity','addition_note']))) {
                return $this->reject($event,'repeat_conflict','Only a repeat of the original item is authorized.');
            }
            $voidAll = $correcting && ($data['reduce_by'] ?? null) === $initial;
            if ($correcting) {
                $fields = ['business_date','repeat_line_id','reduce_by','confirmed_unprepared'];
                if ($voidAll) {
                    array_push($fields,'void_reason','prepared_quantity');
                    if (($data['prepared_quantity'] ?? null) !== 0 || !is_string($data['void_reason'] ?? null)
                        || trim($data['void_reason']) !== $data['void_reason']
                        || !preg_match('/\A[\p{L}\p{M}\p{N} ,.!?()-]{3,160}\z/u',$data['void_reason'])) {
                        return $this->reject($event,'void_conflict','Record the reason and confirm no preparation.');
                    }
                }
                $operator = \App\Models\User::where('company_id', $company->id)->find($this->scopeUser($company, $scope));
                if (!PosAccessService::localCoreActionAllowed($operator, $company, 'order.line.correct')
                    || $revision !== 1 || $order->status !== 'held' || !$this->correctionRecipeMatches($company,$line)
                    || $order->assigned_cashier_id || $order->awaitingOnlinePayment()
                    || !is_int($data['reduce_by'] ?? null) || $data['reduce_by'] < 1 || $data['reduce_by'] > $initial
                    || ($data['confirmed_unprepared'] ?? null) !== true || !is_string($data['repeat_line_id'] ?? null)
                    || array_diff(array_keys($data), $fields)) {
                    return $this->reject($event, 'correction_conflict', 'Check the original quantity and correction authority.');
                }
            }
            $count = array_key_exists('repeat_quantity', $data) ? $data['repeat_quantity'] : 1;
            if (!in_array($count, [1, 2], true)) {
                return $this->reject($event, 'repeat_conflict', 'Check the requested addition.');
            }
            $units = $initial;
            foreach (array_slice($snapshot['lines'], 1) as $addition) {
                if (!in_array($addition['quantity'] ?? null, [1, 2], true)) {
                    return $this->reject($event, 'repeat_conflict', 'Check the previous kitchen quantity.');
                }
                $units += $addition['quantity'];
            }
            $facts = $line['tax_snapshot'] ?? [];
            $basis = $facts['rate_basis_points'] ?? null;
            $inclusive = ($snapshot['totals']['tax_inclusive'] ?? false) === true;
            $old = $order->items()->orderBy('id')->lockForUpdate()->get();
            $actor = $this->scopeUser($company, $scope);
            if (!$actor || ($branch === 0 && ($event->event_scope['branch_id'] ?? null) !== '0') || empty($event->event_scope['_lease_id']) ||
                ($meta['held_by'] ?? null) !== $actor || ($meta['device_uid'] ?? null) !== $event->device_uid ||
                $units + $count > 200 ||
                ($event->payload['aggregate_revision'] ?? null) !== $revision + 1 ||
                !in_array($order->status, self::OPEN, true) || !in_array($order->order_type, ['takeaway','dine_in'], true) ||
                $order->order_type !== ($snapshot['order_type'] ?? null) ||
                (string) $order->table_id !== (string) ($snapshot['table_id'] ?? null) ||
                count($snapshot['lines'] ?? []) !== $revision || $old->count() !== $revision ||
                // The counter may repeat only a completed original. A mapped
                // handoff by itself says nothing about dispatch or later edits.
                !$old->first()->kot_printed_at || $old->first()->skip_kitchen ||
                ($correcting && ($old->first()->was_made || (float)$old->first()->prepared_quantity > 0)) ||
                $old->first()->item_type !== 'product' ||
                (string) $old->first()->item_id !== (string) ($line['product_id'] ?? '') ||
                round($old->first()->unit_price * 100) != $price ||
                (string) $old->first()->special_notes !== (string) ($line['notes'] ?? $line['special_notes'] ?? '') ||
                ($meta['local_kot_item_ids'] ?? []) !== [(int) $old->first()->id] ||
                ($line['item_type'] ?? null) !== 'product' ||
                !empty($line['promotion_quote']) || !empty($line['promotion_snapshot']) || !empty($line['skip_kitchen']) ||
                !empty($line['deal_snapshot']) || !empty($line['item_discount']['amount_cents']) ||
                !is_int($price) || $price <= 0 || $price % 100 ||
                !is_int($basis) || $basis < 0 || !is_bool($facts['exempt'] ?? null) ||
                ($facts['inclusive'] ?? false) !== $inclusive ||
                ($inclusive && (($facts['menu_rate_basis_points'] ?? $basis) !== $basis ||
                    !in_array($company->posTaxPricingMode(), ['inclusive', 'inclusive_card_save'], true))) ||
                (!$inclusive && !$facts['exempt'] && $basis !== 0) ||
                !empty($snapshot['totals']['discount_cents']) || ($snapshot['totals']['total_cents'] ?? null) !== $price * $units ||
                ($snapshot['totals']['subtotal_cents'] ?? null) !== $price * $units || $old->first()->quantity != $initial ||
                round($old->first()->subtotal * 100) != $price * $initial || round($order->total_amount * 100) != $price * $units ||
                round($order->subtotal * 100) != $price * $units || (float) $order->discount_amount ||
                ($data['business_date'] ?? null) !== $snapshot['business_date'] ||
                $data['repeat_line_id'] !== $line['line_id'] ||
                $this->mappedLineId($company, $event, $aggregate, $line['line_id']) !== (int) $old->first()->id) {
                return $this->reject($event, 'repeat_conflict', 'Reconcile the original held order before adding an item.');
            }
            // Recompute from the entire frozen menu amount. Multiplying a
            // rounded per-unit tax would drift over successive additions.
            $taxAt = static function (int $units) use ($inclusive, $facts, $price, $basis): int {
                if (!$inclusive || $facts['exempt']) return 0;
                $gross = $price * $units / 100;
                return (int) round(PosTaxMath::inclusiveHeader($gross, $gross, 0, $basis / 100)['tax_amount'] * 100);
            };
            if (($snapshot['totals']['tax_cents'] ?? 0) !== $taxAt($units)
                || round($order->tax_amount * 100) != $taxAt($units)) {
                return $this->reject($event, 'repeat_conflict', 'Reconcile the original menu tax.');
            }
            // A later repeat cannot pass a missing acknowledgement, changed
            // kitchen instruction or replaced item from any previous batch.
            if (!$this->additionsConfirmed($company,$event,$aggregate,(int)$order->id,$snapshot)) {
                return $this->reject($event,'repeat_conflict','Confirm each prior addition before another ticket.');
            }
            foreach ($old->slice(1) as $index => $prior) {
                $expected = $snapshot['lines'][$index]['line_id'] ?? '';
                if (!$prior->kot_printed_at || $prior->skip_kitchen || $prior->quantity != $snapshot['lines'][$index]['quantity'] ||
                    $prior->item_type !== 'product' || $prior->item_id != $old->first()->item_id ||
                    (string) $prior->special_notes !== (string) ($snapshot['lines'][$index]['notes'] ?? $snapshot['lines'][$index]['special_notes'] ?? '') ||
                    round($prior->unit_price * 100) != $price || round($prior->subtotal * 100) != $price * $prior->quantity ||
                    $this->mappedLineId($company, $event, $aggregate, $expected) !== (int) $prior->id) {
                    return $this->reject($event, 'repeat_conflict', 'Reconcile the previous addition before another kitchen ticket.');
                }
            }
            if ($correcting) {
                // Preserve order_snapshot, the signed Hold and the first ticket forever.
                // Only the current view and effective settlement snapshot change.
                $ticket = 'extra-'.substr(hash('sha256', $aggregate.'|2'), 0, 32);
                $item = $old->first();
                if ($voidAll && !$this->canStopKitchen($company,$event,$order,$meta,$aggregate,$actor)) {
                    return $this->reject($event,'void_conflict','Verify the original unpaid takeaway and kitchen handoff.');
                }
                $kept = $initial - $data['reduce_by'];
                $amount = $price * $kept;
                $line['quantity'] = $kept;
                foreach (['line_subtotal_cents','net_line_cents'] as $key) {
                    if (isset($line[$key])) {
                        if ($line[$key] !== $price * $initial) return $this->reject($event, 'correction_conflict', 'Original amount changed.');
                        $line[$key] = $amount;
                    }
                }
                $snapshot['lines'][0] = $line;
                foreach (['subtotal_cents','gross_subtotal_cents','total_cents'] as $key) {
                    if (isset($snapshot['totals'][$key])) $snapshot['totals'][$key] = $amount;
                }
                $snapshot['totals']['tax_cents'] = $taxAt($kept);
                $job = KotPrintService::openLocalHandoff($company, $order, $ticket, [(int)$item->id], $event->device_uid, $actor, now(), true);
                if (!$job || (int)$job->restaurant_order_id !== (int)$order->id || $job->printed_item_ids !== [(int)$item->id]
                    || $job->status !== KotPrintService::LOCAL_STATUS) {
                    throw ValidationException::withMessages(['kot' => 'Reconcile the original correction.']);
                }
                $this->aggregates->bind($company->id, $branch, 'restaurant_addition', $ticket, 'restaurant_order_item', $item->id,
                    ['parent' => $aggregate, 'device_uid' => $event->device_uid, 'correction' => true, 'actor' => $actor]);
                if ($voidAll) {
                    $meta['void_ticket'] = $ticket;
                    $meta['void_reason'] = $data['void_reason'];
                    $meta['aggregate_revision'] = 2;
                    $mapping->update(['metadata'=>$meta]);
                    return $this->done($event,['order_id'=>$order->id,'void_pending'=>$ticket]);
                }
                $item->update(['quantity'=>$kept, 'subtotal'=>$amount/100]);
                $order->update(['subtotal'=>$amount/100,'total_amount'=>$amount/100,'tax_amount'=>$taxAt($kept)/100]);
                $meta['amended_snapshot'] = $snapshot;
                $meta['aggregate_revision'] = 2;
                $meta['correction_ticket'] = $ticket;
                $mapping->update(['metadata'=>$meta]);
                return $this->done($event, ['order_id'=>$order->id, 'correction'=>$ticket,'quantity'=>$kept]);
            }
            if (array_key_exists('addition_note', $data)) {
                $note = $data['addition_note'];
                if (!is_string($note) || $note !== trim($note) || !preg_match('/\A[\p{L}\p{M}\p{N} ,.!?()-]{1,80}\z/u', $note)) {
                    return $this->reject($event, 'repeat_conflict', 'Check the extra item instructions.');
                }
                // The signed delta may extend, never replace, the printed instructions.
                $original = $line['special_notes'] ?? '';
                if (!is_string($original) || ($line['notes'] ?? $original) !== $original ||
                    ($original !== '' && (!str_starts_with($note, $original.', ') ||
                        trim(substr($note, strlen($original) + 2)) === ''))) {
                    return $this->reject($event, 'repeat_conflict', 'Check the extra item instructions.');
                }
                $line['notes'] = $line['special_notes'] = $note;
            }
            $ticket = 'extra-'.substr(hash('sha256', $aggregate.'|'.($revision + 1)), 0, 32);
            $line['line_id'] = $line['line_uid'] = $ticket;
            $line['quantity'] = $count;
            foreach (['line_subtotal_cents', 'net_line_cents'] as $key) {
                if (isset($line[$key])) {
                    if ($line[$key] !== $price * $initial) return $this->reject($event, 'repeat_conflict', 'Check the original menu amount.');
                    $line[$key] = $price * $count;
                }
            }
            $added = $this->addLine($company, $event, $line, $scope, $aggregate);
            if ($added->status !== 'projected') return $added;
            $item = $added->result['order_item_id'];
            $job = KotPrintService::openLocalHandoff($company, $order, $ticket, [$item], $event->device_uid, $actor, now(), true);
            if (!$job || (int) $job->restaurant_order_id !== (int) $order->id || $job->printed_item_ids !== [$item]) {
                throw ValidationException::withMessages(['kot' => 'Reconcile the additional kitchen ticket.']);
            }
            $this->aggregates->bind($company->id, $branch, 'restaurant_addition', $ticket, 'restaurant_order_item', $item,
                ['parent' => $aggregate, 'device_uid' => $event->device_uid, 'print_ack_event'=>null]);
            $snapshot['lines'][] = $line;
            foreach (['subtotal_cents','gross_subtotal_cents','total_cents'] as $key) {
                if (isset($snapshot['totals'][$key])) $snapshot['totals'][$key] += $price * $count;
            }
            $snapshot['totals']['tax_cents'] = $taxAt($units + $count);
            if ($inclusive) $order->update(['tax_amount' => $snapshot['totals']['tax_cents'] / 100]);
            $meta['amended_snapshot'] = $snapshot;
            $meta['aggregate_revision'] = $revision + 1;
            $mapping->update(['metadata' => $meta]);
            return $added;
        });
    }

    private function addLine(Company $company, AgentCoreEvent $event, array $data, array $scope, string $aggregate): AgentCoreProjectionOutcome
    {
        $order = $this->order($company, $event, $data, $aggregate);
        if (!$order) return $this->missingOrder($event, $aggregate);
        if (isset($data['held_offer']) || $this->unsupportedHeldTerms($data)) {
            return $this->reject($event,'held_terms_unavailable','Reconcile the original menu item.');
        }
        $lineId = (string) ($data['line_id'] ?? '');
        if ($lineId === '') return $this->reject($event, 'invalid_line', 'line_id is required.');
        $resolved = $this->resolveLines($company, $event, [$data], $order->order_type);
        if ($resolved instanceof AgentCoreProjectionOutcome) return $resolved;

        return DB::transaction(function () use ($company, $event, $data, $aggregate, $lineId, $resolved): AgentCoreProjectionOutcome {
            $order = $this->lockedOrder($company, $event, $data, $aggregate);
            if (!$order || !in_array($order->status, self::OPEN, true)) {
                return $this->reject($event, 'order_closed', 'Only an open order may receive a line.');
            }
            if ($this->mappedLineId($company, $event, $aggregate, $lineId)) {
                return $this->reject($event, 'already_exists', 'Order line already exists.');
            }
            $line = $resolved[0];
            unset($line['id']);
            $item = new RestaurantOrderItem($line);
            $item->order_id = $order->id;
            $item->save();
            $this->aggregates->bind(
                (int) $company->id, $this->branchId($event), 'restaurant_order_line',
                $this->lineAggregate($aggregate, $lineId), 'restaurant_order_item', (int) $item->id,
                ['order_aggregate_id' => $aggregate, 'line_id' => $lineId],
            );
            $oldSubtotal = (float) $order->subtotal;
            $newSubtotal = round((float) $order->items()->sum('subtotal'), 2);
            $order->update([
                'subtotal' => $newSubtotal,
                'total_amount' => round((float) $order->total_amount + ($newSubtotal - $oldSubtotal), 2),
            ]);
            return $this->done($event, [
                'order_id' => $order->id, 'order_item_id' => $item->id,
                'local_line_id' => $lineId, 'order_status' => $order->status,
            ]);
        });
    }

    private function consumeLine(Company $company, AgentCoreEvent $event, array $data, array $scope, string $aggregate): AgentCoreProjectionOutcome
    {
        $order = $this->order($company, $event, $data, $aggregate);
        if (!$order) return $this->missingOrder($event, $aggregate);
        $lineId = (string) ($data['line_id'] ?? '');
        $itemId = $this->mappedLineId($company, $event, $aggregate, $lineId);
        if (!$itemId) {
            return $this->retry($event, 'restaurant-line:' . $event->device_uid . ':' . $aggregate . ':' . $lineId, 'The Local Core line mapping is not projected yet.');
        }
        return DB::transaction(function () use ($company, $event, $data, $aggregate, $itemId, $lineId): AgentCoreProjectionOutcome {
            $order = $this->lockedOrder($company, $event, $data, $aggregate);
            if (!$order || !in_array($order->status, self::OPEN, true)) {
                return $this->reject($event, 'order_closed', 'Only an open order line may be consumed.');
            }
            $item = $order->items()->lockForUpdate()->find($itemId);
            if (!$item) return $this->retry($event, 'restaurant-line:' . $lineId, 'Mapped order line is not available yet.');
            // Stock consumption is already authoritative in Local Core. The
            // restaurant projection records the durable line resolution without
            // deleting the bill/KOT line or deducting inventory a second time.
            return $this->done($event, [
                'order_id' => $order->id, 'order_item_id' => $item->id,
                'local_line_id' => $lineId, 'consumed' => true,
            ]);
        });
    }

    private function claim(Company $company, AgentCoreEvent $event, array $data, array $scope, string $aggregate): AgentCoreProjectionOutcome
    {
        if (!$this->order($company, $event, $data, $aggregate)) return $this->missingOrder($event, $aggregate);
        $userId = $this->scopeUser($company, $scope);
        if (!$userId) return $this->reject($event, 'invalid_user', 'Claiming user is outside the company.');
        return DB::transaction(function () use ($company, $event, $data, $aggregate, $userId): AgentCoreProjectionOutcome {
            $order = $this->lockedOrder($company, $event, $data, $aggregate);
            if (!$order || !in_array($order->status, self::OPEN, true)) {
                return $this->reject($event, 'order_closed', 'Order is not claimable.');
            }
            if ($order->assigned_cashier_id && (int) $order->assigned_cashier_id !== $userId) {
                return $this->reject($event, 'already_claimed', 'Order was claimed by another cashier.');
            }
            $order->assigned_cashier_id = $userId;
            $order->save();
            return $this->done($event, ['order_id' => $order->id, 'claimed_by' => $userId]);
        });
    }

    private function settle(Company $company, AgentCoreEvent $event, array $data, array $scope, string $aggregate): AgentCoreProjectionOutcome
    {
        if (!$this->order($company, $event, $data, $aggregate)) return $this->missingOrder($event, $aggregate);
        $canonical = !$this->legacyCommand($event);
        $sale = $canonical
            ? (array) ($data['sale_snapshot'] ?? [])
            : (array) ($data['sale'] ?? $data['sale_snapshot'] ?? []);
        if ($this->unsupportedHeldTerms($data) || $this->unsupportedHeldTerms($sale)) {
            return $this->reject($event,'held_terms_unavailable','Check the original non-promotional order.');
        }
        if ($canonical && !$sale) {
            return $this->reject($event, 'sale_snapshot_required', 'Settlement requires the complete immutable sale snapshot.');
        }
        $data['business_date'] ??= $this->mappedBusinessDate($company, $event, $aggregate);
        if (empty($data['business_date'])) return $this->missingOrder($event, $aggregate);
        // A terminal outcome is a normal return to the inbox, but it must
        // roll back any checkout, inventory or mapping already written here.
        $project = function () use ($company, $event, $data, $scope, $aggregate, $canonical, $sale): AgentCoreProjectionOutcome {
            $order = $this->lockedOrder($company, $event, $data, $aggregate);
            if (!$order || !in_array($order->status, self::OPEN, true)) {
                return $this->reject($event, 'already_closed', 'Order was already settled or cancelled.');
            }
            $actor = \App\Models\User::where('company_id', $company->id)->find($this->scopeUser($company, $scope));
            if ((!empty($data['online_payment_confirmed']) || in_array($sale['payment_method'] ?? $data['payment_method'] ?? null, ['qr_payment', 'online'], true)) && PosOnlinePaymentPolicy::requiresApproval($actor, (int) $company->id)) {
                return $this->reject($event, 'online_payment_admin_approval_required', __('online_payment_policy.denied'));
            }
            if ($order->awaitingOnlinePayment() && empty($data['online_payment_confirmed'])) {
                return $this->reject($event, 'online_payment_awaited', 'Online payment must be confirmed before settlement.');
            }
            $grant = null;
            if ($canonical) {
                $meta = $this->aggregates->resolve($company->id,$this->branchId($event),'restaurant_order',$aggregate,'restaurant_order')?->metadata ?? [];
                $grant = $meta['held_grant'] ?? null;
                if ($grant) {
                    $this->originalHeldItems($company,$event,$order,$meta,$aggregate);
                    if (!empty($data['online_payment_confirmed']) || !in_array($meta['aggregate_revision'],[1,3],true)
                        || ($meta['aggregate_revision'] === 3 && empty($meta['receipt_event']))
                        || ($event->payload['aggregate_revision'] ?? null) !== $meta['aggregate_revision']+1
                        || ($sale['order_type'] ?? null) !== 'takeaway') PosPromotions::stale();
                } elseif (isset($sale['items'][0]['held_offer'])) PosPromotions::stale();
                if (!$this->saleMatchesHeldSnapshot($company, $event, $aggregate, $sale)) {
                    return $this->reject($event, 'sale_snapshot_conflict', 'Sale snapshot does not match the frozen held order.');
                }
                $saleEvent = [
                    'event_id' => (string) $event->event_id . ':sale',
                    'event_type' => 'sale.created',
                    'occurred_at' => ($event->occurred_at ?: now())->toIso8601String(),
                    'idempotency_key' => 'restaurant-settlement:' . (string) $event->event_id,
                    'scope' => $scope,
                    'payload' => ['schema' => 'pra.manual-immediate.v1', 'sale' => $sale],
                ];
                if ($grant) {
                    CounterOfferStock::releaseHeld($order->id,$grant['grants'] ?? [$grant]);
                    $saleResult = $this->sales->project($company,(string)$event->device_uid,$saleEvent,$grant);
                } else {
                    $saleResult = $this->sales->project($company,(string)$event->device_uid,$saleEvent);
                }
                $transactionId = $this->numericId($saleResult['transaction_id'] ?? null);
                if (!$transactionId) {
                    throw new \RuntimeException('Authoritative sale projection did not return a transaction.');
                }
                $this->aggregates->bind(
                    (int) $company->id, $this->branchId($event), 'restaurant_sale', $aggregate,
                    'pos_transaction', $transactionId, [
                        'offline_uuid' => (string) ($sale['offline_uuid'] ?? ''),
                        'event_id' => (string) $event->event_id,
                    ],
                );
            } else {
                $transactionId = $this->numericId($data['transaction_id'] ?? null);
                if (!$transactionId) {
                    return $this->retry($event, 'pos-transaction:' . $event->device_uid . ':' . $aggregate, 'The POS transaction required for settlement is not projected yet.');
                }
            }
            $txn = PosTransaction::withoutGlobalScope('hide_archived')
                ->where('company_id', $company->id)->lockForUpdate()->find($transactionId);
            if (!$txn || !$this->transactionInScope($txn, $scope)) {
                return $this->reject($event, 'transaction_scope', 'Transaction does not exist in this branch scope.');
            }
            if (in_array($txn->payment_method, ['qr_payment', 'online'], true) && PosOnlinePaymentPolicy::requiresApproval($actor, (int) $company->id)) {
                return $this->reject($event, 'online_payment_admin_approval_required', __('online_payment_policy.denied'));
            }
            if (RestaurantOrder::where('company_id', $company->id)->where('pos_transaction_id', $txn->id)
                ->where('id', '!=', $order->id)->exists()) {
                return $this->reject($event, 'transaction_used', 'Transaction already settles another order.');
            }
            if (!empty($data['business_date']) && (string) ($txn->business_date ?? '') !== (string) $data['business_date']) {
                return $this->reject($event, 'business_date_mismatch', 'Settlement transaction belongs to a different business date.');
            }
            $menuSubtotal = (float) $txn->subtotal;
            if ($canonical && ($sale['totals']['tax_inclusive'] ?? false) === true) {
                if (!$txn->tax_inclusive || $txn->payment_method !== 'cash'
                    || abs((float) $txn->tax_amount - (float) $order->tax_amount) > 0.009
                    || abs((float) $txn->total_amount - (float) $order->total_amount) > 0.009) {
                    return $this->reject($event, 'settlement_drift', 'Inclusive cash split no longer matches the locked order.');
                }
                $menuSubtotal += (float) $txn->tax_amount;
            }
            if ($grant && (abs((float)$txn->tax_amount-$grant['tax']) > 0.009 ||
                abs((float)$txn->total_amount-$grant['total']) > 0.009)) PosPromotions::stale();
            if (abs($menuSubtotal - (float) ($grant['net'] ?? $order->items()->sum('subtotal'))) > 0.009) {
                return $this->reject($event, 'settlement_drift', 'Transaction lines no longer match the locked order.');
            }
            $canonicalTotal = isset($data['total_cents'])
                ? ((int) $data['total_cents']) / 100
                : (isset($sale['totals']['total_amount']) ? (float) $sale['totals']['total_amount'] : null);
            if ($canonicalTotal !== null && abs((float) $txn->total_amount - $canonicalTotal) > 0.009) {
                return $this->reject($event, 'settlement_drift', 'Transaction total does not match the canonical settlement.');
            }
            $fields = [
                'status' => 'completed', 'pos_transaction_id' => $txn->id,
                'payment_method' => $txn->payment_method,
                'tax_amount' => $txn->tax_amount, 'total_amount' => $txn->total_amount,
            ];
            if (Schema::hasColumn('restaurant_orders', 'online_payment_awaited_at')) $fields['online_payment_awaited_at'] = null;
            $order->update($fields);
            $this->freeTableIfUnused($company, $order);
            return $this->done($event, ['order_id' => $order->id, 'order_status' => 'completed', 'transaction_id' => $txn->id]);
        };
        try {
            return DB::transaction(function () use ($project) {
                $outcome = $project();
                if (!$outcome->isAcknowledged()) throw new RestaurantSettlementRollback($outcome);
                return $outcome;
            });
        } catch (RestaurantSettlementRollback $rollback) {
            return $rollback->outcome;
        }
    }

    private function canStopKitchen(Company $company, AgentCoreEvent $event, RestaurantOrder $order,
        array $meta, string $aggregate, int $actor): bool
    {
        $user = \App\Models\User::where('company_id',$company->id)->find($actor);
        $snapshot = $meta['order_snapshot'] ?? [];
        $line = $snapshot['lines'][0] ?? [];
        $items = $order->items()->lockForUpdate()->get();
        $item = $items->first();
        return $this->branchId($event) > 0 && !empty($event->event_scope['_lease_id']) && $user
            && PosAccessService::localCoreActionAllowed($user,$company,'order.line.correct')
            && PosAccessService::localCoreActionAllowed($user,$company,'order.cancel')
            && ($meta['held_by'] ?? null) === $actor && ($meta['device_uid'] ?? null) === $event->device_uid
            && $order->status === 'held' && $order->order_type === 'takeaway' && !$order->table_id
            && !$order->pos_transaction_id && !$order->assigned_cashier_id && !$order->awaitingOnlinePayment()
            && !$order->cancellation_reason && !(float)$order->discount_amount
            && Schema::hasColumns('restaurant_order_items',['was_made','prepared_quantity'])
            && Schema::hasColumn('restaurant_orders','cancellation_reason')
            && $items->count() === 1 && $item->prepared_quantity === null && $item->was_made === null
            && $this->correctionRecipeMatches($company,$line) && $item->kot_printed_at && !$item->skip_kitchen
            && ($meta['local_kot_item_ids'] ?? null) === [(int)$item->id]
            && $item->item_type === 'product' && (string)$item->item_id === (string)($line['product_id'] ?? '')
            && $item->quantity == $line['quantity'] && round($item->unit_price*100) == $line['unit_price_cents']
            && (string)$item->special_notes === (string)($line['notes'] ?? $line['special_notes'] ?? '')
            && round($item->subtotal*100) == $line['quantity']*$line['unit_price_cents']
            && round($order->subtotal*100) == $snapshot['totals']['subtotal_cents']
            && round($order->total_amount*100) == $snapshot['totals']['total_cents']
            && $this->localHandoffRow($company,$aggregate)?->status === 'done';
    }

    private function cancel(Company $company, AgentCoreEvent $event, array $data, array $scope, string $aggregate): AgentCoreProjectionOutcome
    {
        if (!$this->order($company, $event, $data, $aggregate)) return $this->missingOrder($event, $aggregate);
        return DB::transaction(function () use ($company, $event, $data, $scope, $aggregate): AgentCoreProjectionOutcome {
            $order = $this->lockedOrder($company, $event, $data, $aggregate);
            if (!$order || !in_array($order->status, self::OPEN, true)) {
                return $this->reject($event, 'order_closed', 'Only an open order may be cancelled.');
            }
            $mapping = $this->aggregates->resolve($company->id,$this->branchId($event),'restaurant_order',$aggregate,'restaurant_order');
            $meta = $mapping?->metadata ?? [];
            if (isset($meta['void_ticket']) || array_key_exists('void_ticket',$data)) {
                $ticket = $meta['void_ticket'] ?? null;
                $actor = $this->scopeUser($company,$scope);
                if (!$ticket || !$actor || ($event->payload['command_type'] ?? null) !== 'order.cancel'
                    || ($event->payload['aggregate_revision'] ?? null) !== 3 || $meta['aggregate_revision'] !== 2
                    || ($data['void_ticket'] ?? null) !== $ticket || ($data['prepared_quantity'] ?? null) !== 0
                    || ($data['business_date'] ?? null) !== $meta['order_snapshot']['business_date']
                    || ($data['kitchen_received'] ?? null) !== true
                    || array_diff(array_keys($data),['void_ticket','business_date','prepared_quantity','kitchen_received'])
                    || !$this->canStopKitchen($company,$event,$order,$meta,$aggregate,$actor)
                    || $this->localHandoffRow($company,$ticket)?->status !== 'done') {
                    return $this->reject($event,'void_conflict','Check kitchen confirmation and original order.');
                }
                PosCancellationEvidence::record($order,\Illuminate\Http\Request::create('/','POST',[
                    'cancellation_reason'=>$meta['void_reason'],'prepared_quantities'=>[$meta['local_kot_item_ids'][0]=>0],
                ]));
                $meta['aggregate_revision'] = 3;
                $mapping->update(['metadata'=>$meta]);
            } elseif ($this->kitchenHandoff($company, $event, $aggregate, $order)) {
                return $this->reject($event, 'kot_lines_immutable', 'Reconcile the original kitchen ticket before cancelling.');
            }
            $fields = ['status' => 'cancelled'];
            if (Schema::hasColumn('restaurant_orders', 'cancelled_at')) $fields['cancelled_at'] = now();
            if (Schema::hasColumn('restaurant_orders', 'cancelled_by')) $fields['cancelled_by'] = $this->scopeUser($company, $scope);
            $order->update($fields);
            $this->freeTableIfUnused($company, $order);
            return $this->done($event, ['order_id' => $order->id, 'order_status' => 'cancelled']);
        });
    }

    private function assignTable(Company $company, AgentCoreEvent $event, array $data, array $scope, string $aggregate, bool $shift): AgentCoreProjectionOutcome
    {
        if (!$this->order($company, $event, $data, $aggregate)) return $this->missingOrder($event, $aggregate);
        $tableAggregate = (string) ($data['target_table_aggregate_id'] ?? $data['table_aggregate_id'] ?? '');
        $tableId = $this->numericId($data['server_table_id'] ?? $data['table_id'] ?? $data['target_table_id'] ?? null)
            ?? ($tableAggregate !== '' ? $this->numericId($tableAggregate) : null)
            ?? ($tableAggregate !== '' ? $this->mappedTableId($company, $event, $tableAggregate) : null);
        if (!$tableId) {
            return $this->retry($event, 'restaurant-table:' . $event->device_uid . ':' . $tableAggregate, 'The Local Core table mapping is not projected yet.');
        }
        $sourceAggregate = (string) ($data['source_table_aggregate_id'] ?? '');
        $sourceTableId = $sourceAggregate !== '' ? (
            $this->numericId($sourceAggregate) ?? $this->mappedTableId($company, $event, $sourceAggregate)
        ) : null;
        if ($shift && $sourceAggregate !== '' && !$sourceTableId) {
            return $this->retry($event, 'restaurant-table:' . $event->device_uid . ':' . $sourceAggregate, 'The Local Core source table mapping is not projected yet.');
        }
        return DB::transaction(function () use ($company, $event, $data, $aggregate, $tableAggregate, $tableId, $shift, $sourceTableId): AgentCoreProjectionOutcome {
            $order = $this->lockedOrder($company, $event, $data, $aggregate);
            if (!$order || !in_array($order->status, self::OPEN, true)) {
                return $this->reject($event, 'order_closed', 'Only an open order may use a table.');
            }
            if ($shift && !$order->table_id) return $this->reject($event, 'table_missing', 'Order has no table to shift.');
            if ($shift && $sourceTableId && (int) $order->table_id !== $sourceTableId) {
                return $this->reject($event, 'table_conflict', 'Order is no longer associated with the source table.');
            }
            if ((int) $order->table_id === $tableId) return $this->reject($event, 'same_table', 'Order is already assigned to this table.');
            if ($error = $this->lockedAssign($company, $order, $tableId, $shift)) {
                return $this->reject($event, 'table_conflict', $error);
            }
            if ($tableAggregate !== '') {
                $this->aggregates->bind(
                    (int) $company->id, $this->branchId($event), 'restaurant_table',
                    $tableAggregate, 'restaurant_table', $tableId,
                );
            }
            return $this->done($event, ['order_id' => $order->id, 'table_id' => $tableId, 'table_aggregate_id' => $tableAggregate ?: null]);
        });
    }

    private function releaseTable(Company $company, AgentCoreEvent $event, array $data, array $scope, string $aggregate): AgentCoreProjectionOutcome
    {
        if (!$this->order($company, $event, $data, $aggregate)) return $this->missingOrder($event, $aggregate);
        return DB::transaction(function () use ($company, $event, $data, $aggregate): AgentCoreProjectionOutcome {
            $order = $this->lockedOrder($company, $event, $data, $aggregate);
            if (!$order || !$order->table_id) return $this->reject($event, 'table_missing', 'Order has no assigned table.');
            $old = (int) $order->table_id;
            $order->table_id = null;
            $order->save();
            $this->freeTable($company, $old);
            return $this->done($event, ['order_id' => $order->id, 'released_table_id' => $old]);
        });
    }

    private function requestKot(Company $company, AgentCoreEvent $event, array $data, array $scope, string $aggregate): AgentCoreProjectionOutcome
    {
        $order = $this->order($company, $event, $data, $aggregate);
        if (!$order) return $this->missingOrder($event, $aggregate);
        if (!in_array($order->status, self::OPEN, true)) {
            return $this->reject($event, 'order_closed', 'KOT requires an open order.');
        }
        $delta = (bool) ($data['delta'] ?? false);
        $queued = KotPrintService::enqueueForOrder($company, $order, $this->scopeUser($company, $scope), $delta);
        if (!($queued['printed'] ?? false)) {
            $reason = (string) ($queued['reason'] ?? 'error');
            return in_array($reason, ['agent_offline', 'error'], true)
                ? $this->retry($event, 'kot-printer', "KOT enqueue failed: {$reason}.")
                : $this->reject($event, 'kot_unavailable', "KOT was not queued: {$reason}.");
        }
        return $this->done($event, ['order_id' => $order->id, 'print_job_ids' => array_values($queued['job_ids'] ?? [])]);
    }

    private function markKotPrinted(Company $company, AgentCoreEvent $event, array $data, array $scope, string $aggregate): AgentCoreProjectionOutcome
    {
        if (!$this->order($company, $event, $data, $aggregate)) return $this->missingOrder($event, $aggregate);
        return DB::transaction(function () use ($company, $event, $data, $aggregate): AgentCoreProjectionOutcome {
            $order = $this->lockedOrder($company, $event, $data, $aggregate);
            if (!$order) return $this->reject($event, 'not_found', 'Order does not exist in this scope.');
            $items = PosKitchenLines::scope($order->items()->lockForUpdate());
            $ids = array_values(array_unique(array_map('intval', (array) ($data['line_ids'] ?? $data['item_ids'] ?? []))));
            if ($ids) $items->whereIn('id', $ids);
            if (array_key_exists('station_id', $data)) {
                $candidate = $items->get();
                $stations = PosStation::activeFor($company->id);
                $map = PosStation::mapItems($company->id, $stations, $candidate);
                $stationIds = $candidate->filter(fn ($item) => ($map[$item->id] ?? PosStation::DEFAULT_ID) === (int) $data['station_id'])->pluck('id');
                $items = PosKitchenLines::scope($order->items()->lockForUpdate())->whereIn('id', $stationIds);
            }
            $stampIds = $items->pluck('id');
            if ($stampIds->isEmpty()) return $this->reject($event, 'no_kitchen_lines', 'No matching kitchen lines were printed.');
            $batch = max(1, (int) ($data['batch_no'] ?? ((int) $order->kot_print_count + 1)));
            RestaurantOrderItem::where('order_id', $order->id)->whereIn('id', $stampIds)
                ->update(['kot_printed_at' => $event->occurred_at ?: now(), 'kot_batch_no' => $batch]);
            $order->update(['kot_sent_at' => $event->occurred_at ?: now(), 'kot_print_count' => max((int) $order->kot_print_count, $batch)]);
            return $this->done($event, ['order_id' => $order->id, 'printed_line_ids' => $stampIds->map(fn ($id) => (int) $id)->values()->all()]);
        });
    }

    /**
     * Offline KOT ack (Sep 2026): the shop PC printed the kitchen slip it
     * took over in an offline hold. Event aggregate = the local print job
     * `kot:<order aggregate>`; the cloud handoff row shares that token.
     * KotPrintService::acknowledgeLocalHandoff does the durable work: stamp
     * only still-unstamped lines (idempotent on replay), close the handoff,
     * void/trim any still-pending cloud KOT that was about to reprint these
     * lines (expired-handoff recovery, safety net). A handoff row that never
     * existed (pre-migration cloud) still stamps the order's lines — the
     * paper is in the kitchen either way.
     */
    private function additionTicket(Company $company, AgentCoreEvent $event, string $ticket, bool $printed): AgentCoreProjectionOutcome
    {
        $map = $this->aggregates->resolve($company->id, $this->branchId($event), 'restaurant_addition', $ticket, 'restaurant_order_item');
        if (!$map) return $this->retry($event, 'kot-addition:'.$ticket, 'Sync the original addition first.');
        if (($map->metadata['device_uid'] ?? null) !== $event->device_uid) {
            return $this->reject($event, 'scope_mismatch', 'Only the original counter can acknowledge this ticket.');
        }
        return DB::transaction(function () use ($company, $event, $map, $ticket, $printed) {
            $order = $this->lockedOrder($company, $event, [], $map->metadata['parent']);
            // Serialize duplicate acknowledgements under the parent order lock.
            $map = $map->newQuery()->whereKey($map->id)->lockForUpdate()->firstOrFail();
            $id = (int) $map->cloud_id;
            if (!$order || !$order->items()->whereKey($id)->exists()) {
                return $this->retry($event, 'kot-addition:'.$ticket, 'Reconcile the original kitchen item.');
            }
            if (isset($map->metadata['held_lease'])) {
                if ((string)($event->event_scope['_lease_id'] ?? '') !== $map->metadata['held_lease']
                    || $this->heldOperator($company,$event) !== $map->metadata['actor']) PosPromotions::stale();
                $ref = $this->heldReceipt($event,$ticket);
            }
            if (!empty($map->metadata['correction'])) {
                $job = $this->localHandoffRow($company, $ticket);
                if (!$printed || !$job || (int)$job->restaurant_order_id !== (int)$order->id ||
                    $job->printed_item_ids !== [$id] || $map->metadata['actor'] !== $this->scopeUser($company, $event->event_scope)) {
                    return $this->reject($event, 'correction_conflict', 'Reconcile the original correction. Do not reprint.');
                }
                if ($job->status === KotPrintService::LOCAL_STATUS ||
                    (isset($map->metadata['held_lease']) && $job->status === 'failed' && isset($ref))) {
                    $job->update(['status'=>'done']);
                }
                if ($job->status !== 'done') return $this->retry($event,'kot-correction:'.$ticket,'Check correction outcome.');
                if (empty($map->metadata['print_ack_event'])) {
                    $map->update(['metadata'=>array_replace($map->metadata,['print_ack_event'=>$event->event_id])]);
                }
                return $this->done($event,['order_id'=>$order->id,'correction'=>$ticket]);
            }
            if (!$printed) {
                // A terminal hand-back must never enqueue the entire parent order.
                $job = $this->localHandoffRow($company, $ticket);
                if (!$job || (int) $job->restaurant_order_id !== (int) $order->id) {
                    return $this->retry($event, 'kot-addition:'.$ticket, 'Check the original kitchen handoff.');
                }
                if ($job->status === 'done') return $this->done($event, ['ignored' => 'already_printed']);
                if ($job->status === KotPrintService::LOCAL_STATUS) {
                    $job->update(['status' => 'failed', 'render_query' => 'local=1', 'error' => 'Additional ticket handed back']);
                }
                $result = KotPrintService::enqueueForOrder($company, $order, $this->scopeUser($company, $event->event_scope), true, false, null, [$id]);
                if (!($result['printed'] ?? false)) return $this->retry($event, 'kot-printer', 'Check the kitchen printer.');
                return $this->done($event, ['print_job_ids' => $result['job_ids']]);
            }
            $ack = KotPrintService::acknowledgeLocalHandoff($company, $order, $ticket, $event->occurred_at ?: now(), [$id]);
            if (!empty($ack['reconcile_original'])) return $this->retry($event, 'kot-addition:'.$ticket, 'Check the addition ticket.');
            if (empty($map->metadata['print_ack_event'])) {
                $map->update(['metadata'=>array_replace($map->metadata,['print_ack_event'=>$event->event_id])]);
            }
            return $this->done($event, ['order_id' => $order->id] + $ack);
        });
    }

    private function localKotPrinted(Company $company, AgentCoreEvent $event, array $data, array $scope, string $aggregate): AgentCoreProjectionOutcome
    {
        $orderAggregate = $this->localKotOrderAggregate($aggregate, $data);
        if ($orderAggregate === '') return $this->reject($event, 'invalid_envelope', 'Local KOT ack must name its order.');
        if (preg_match('/^(?:extra|swap)-[a-f0-9]{32}$/D', $orderAggregate)) {
            return $this->additionTicket($company, $event, $orderAggregate, true);
        }
        if (!$this->mappedOrderId($company, $event, $orderAggregate)) return $this->missingOrder($event, $orderAggregate);
        return DB::transaction(function () use ($company, $event, $orderAggregate): AgentCoreProjectionOutcome {
            $order = $this->lockedOrder($company, $event, [], $orderAggregate);
            if (!$order) return $this->reject($event, 'not_found', 'Order does not exist in this scope.');
            $mapping = $this->aggregates->resolve(
                (int) $company->id, $this->branchId($event), 'restaurant_order', $orderAggregate, 'restaurant_order'
            );
            $metadata = (array) ($mapping?->metadata ?? []);
            if (!empty($metadata['device_uid']) && $metadata['device_uid'] !== $event->device_uid) {
                return $this->reject($event, 'scope_mismatch', 'Only the original counter can acknowledge its kitchen ticket.');
            }
            if (isset($metadata['held_grant'])) {
                $this->heldOperator($company,$event,$metadata);
                $this->heldReceipt($event,$orderAggregate);
            }
            $original = $metadata['local_kot_item_ids'] ?? null;
            if ($original === null && !empty($metadata['order_snapshot']['lines'])) {
                // Older Holds retained opaque line identities before the dedicated list existed.
                $original = [];
                foreach ($metadata['order_snapshot']['lines'] as $line) {
                    $id = $this->mappedLineId($company, $event, $orderAggregate, (string) ($line['line_id'] ?? ''));
                    if (!$id) return $this->retry($event, 'kot-line:'.$orderAggregate, 'Reconcile original kitchen lines.');
                    $original[] = $id;
                }
                $original = PosKitchenLines::scope($order->items())->whereIn('id', $original)->pluck('id')->all();
            }
            if ($original === [] || ($original === null && !$this->localHandoffRow($company, $orderAggregate))) {
                return $this->retry($event, 'kot-lines:'.$orderAggregate, 'Reconcile original kitchen ticket before acknowledgement.');
            }
            $ack = KotPrintService::acknowledgeLocalHandoff($company, $order, $orderAggregate, $event->occurred_at ?: now(), $original);
            if (!empty($ack['reconcile_original'])) {
                return $this->retry($event, 'kot-lines:'.$orderAggregate, 'Reconcile mismatched kitchen handoff.');
            }
            return $this->done($event, array_merge(['order_id' => $order->id, 'order_aggregate_id' => $orderAggregate], $ack));
        });
    }

    /**
     * Offline KOT hand-back (Sep 2026): the shop PC gave up printing the slip
     * it took over (handoff window over, printer never answered). Close the
     * handoff and print the still-unprinted lines through the normal cloud
     * KOT path right away — the retry semantics mirror requestKot.
     */
    private function localKotHandedBack(Company $company, AgentCoreEvent $event, array $data, array $scope, string $aggregate): AgentCoreProjectionOutcome
    {
        $orderAggregate = $this->localKotOrderAggregate($aggregate, $data);
        if ($orderAggregate === '') return $this->reject($event, 'invalid_envelope', 'Local KOT hand-back must name its order.');
        if (($data['terminal'] ?? false) !== true) {
            return $this->done($event, ['order_aggregate_id' => $orderAggregate, 'ignored' => 'non_terminal']);
        }
        if (preg_match('/^(?:extra|swap)-[a-f0-9]{32}$/D', $orderAggregate)) {
            return $this->additionTicket($company, $event, $orderAggregate, false);
        }
        $order = $this->order($company, $event, [], $orderAggregate);
        if (!$order) return $this->missingOrder($event, $orderAggregate);
        $handoff = $this->localHandoffRow($company, $orderAggregate);
        if ($handoff && $handoff->status === KotPrintService::LOCAL_STATUS) {
            $handoff->update(['status' => 'failed', 'render_query' => 'local=1', 'error' => 'Shop PC gave the slip back: ' . (string) ($data['error'] ?? 'print_failed')]);
        }
        if ($handoff && $handoff->status === 'done') {
            return $this->done($event, ['order_id' => $order->id, 'ignored' => 'already_printed']);
        }
        if (!in_array($order->status, self::OPEN, true)) {
            return $this->done($event, ['order_id' => $order->id, 'ignored' => 'order_closed']);
        }
        $queued = KotPrintService::enqueueForOrder($company, $order, $this->scopeUser($company, $scope), true);
        if (!($queued['printed'] ?? false)) {
            $reason = (string) ($queued['reason'] ?? 'error');
            return in_array($reason, ['agent_offline', 'error'], true)
                ? $this->retry($event, 'kot-printer', "KOT enqueue failed: {$reason}.")
                : $this->done($event, ['order_id' => $order->id, 'print_job_ids' => [], 'kot_unavailable' => $reason]);
        }
        return $this->done($event, ['order_id' => $order->id, 'print_job_ids' => array_values($queued['job_ids'] ?? [])]);
    }

    private function localKotOrderAggregate(string $aggregate, array $data): string
    {
        $fromData = (string) ($data['order_id'] ?? '');
        $fromJob = str_starts_with($aggregate, 'kot:') ? substr($aggregate, 4) : '';
        if ($fromData !== '' && $fromJob !== '' && $fromData !== $fromJob) return '';
        return $fromData !== '' ? $fromData : $fromJob;
    }

    private function localHandoffRow(Company $company, string $orderAggregate): ?PosPrintJob
    {
        if (!Schema::hasTable('pos_print_jobs')) return null;
        return PosPrintJob::where('company_id', $company->id)
            ->where('claim_token', KotPrintService::localHandoffToken($orderAggregate))
            ->orderByDesc('id')->lockForUpdate()->first();
    }

    private function lockedAssign(Company $company, RestaurantOrder $order, int $tableId, bool $shift): ?string
    {
        $oldId = (int) $order->table_id;
        $lockIds = array_values(array_unique(array_filter([$oldId, $tableId])));
        sort($lockIds, SORT_NUMERIC);
        $tables = RestaurantTable::where('company_id', $company->id)
            ->whereIn('id', $lockIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $target = $tables->get($tableId);
        if (!$target) return 'Table does not exist in this company.';
        $old = $oldId ? $tables->get($oldId) : null;
        if ($shift && (!$old || (int) $order->table_id !== (int) $old->id)) {
            return 'The source table association changed before the shift.';
        }
        $busy = RestaurantOrder::where('company_id', $company->id)->where('table_id', $tableId)
            ->where('id', '!=', $order->id)->whereIn('status', self::OPEN)->exists();
        if ($target->status !== 'available' || $busy) return 'Table is not available.';
        $since = $old?->occupied_since ?: $order->created_at ?: now();
        $target->update(['status' => 'occupied', 'locked_by_user_id' => null, 'locked_at' => null, 'occupied_since' => $since]);
        $order->table_id = $target->id;
        $order->save();
        if ($shift && $old) {
            $stillUsed = RestaurantOrder::where('company_id', $company->id)->where('table_id', $old->id)
                ->whereIn('status', self::OPEN)->exists();
            if (!$stillUsed) {
                $old->update(['status' => 'available', 'locked_by_user_id' => null, 'locked_at' => null, 'occupied_since' => null]);
            }
        }
        return null;
    }

    private function freeTableIfUnused(Company $company, RestaurantOrder $order): void
    {
        if ($order->table_id) $this->freeTable($company, (int) $order->table_id);
    }

    private function freeTable(Company $company, int $tableId): void
    {
        $active = RestaurantOrder::where('company_id', $company->id)->where('table_id', $tableId)
            ->whereIn('status', self::OPEN)->exists();
        if (!$active) RestaurantTable::where('company_id', $company->id)->whereKey($tableId)
            ->update(['status' => 'available', 'locked_by_user_id' => null, 'locked_at' => null, 'occupied_since' => null]);
    }

    private function resolveLines(Company $company, AgentCoreEvent $event, array $input, string $orderType): array|AgentCoreProjectionOutcome
    {
        if (!$input) return [];
        $out = [];
        $skipUsed = false;
        foreach ($input as $line) {
            if (!is_array($line)) return $this->reject($event, 'invalid_line', 'Every order line must be an object.');
            $type = (string) ($line['item_type'] ?? $line['type'] ?? 'product');
            $id = $this->numericId($line['item_id'] ?? $line['product_id'] ?? null);
            $quantity = (float) ($line['quantity'] ?? 0);
            if (!in_array($type, ['product', 'service', 'deal', 'manual'], true) || $quantity <= 0) {
                return $this->reject($event, 'invalid_line', 'Line type and quantity are invalid.');
            }
            if ($type === 'product') {
                $product = PosProduct::where('company_id', $company->id)->find($id);
                if (!$product) return $this->reject($event, 'product_scope', 'A line product is outside the company.');
                $name = trim((string) ($line['name'] ?? $product->name));
                $price = isset($line['unit_price_cents']) ? ((int) $line['unit_price_cents']) / 100 : (float) ($line['unit_price'] ?? $product->price);
            } elseif ($type === 'service') {
                $service = PosService::where('company_id', $company->id)->find($id);
                if (!$service) return $this->reject($event, 'service_scope', 'A line service is outside the company.');
                $name = $service->name;
                $price = isset($line['unit_price_cents']) ? ((int) $line['unit_price_cents']) / 100 : (float) ($line['unit_price'] ?? $service->price);
            } elseif ($type === 'deal') {
                $deal = Schema::hasTable('pos_deals')
                    ? PosDeal::where('company_id', $company->id)->find($id) : null;
                if (!$deal) return $this->reject($event, 'deal_scope', 'A line deal is outside the company.');
                $name = trim((string) ($line['name'] ?? $deal->name));
                $price = isset($line['unit_price_cents'])
                    ? ((int) $line['unit_price_cents']) / 100 : (float) ($line['unit_price'] ?? $deal->price);
            } else {
                $name = trim((string) ($line['name'] ?? $line['item_name'] ?? ''));
                $price = isset($line['unit_price_cents']) ? ((int) $line['unit_price_cents']) / 100 : (float) ($line['unit_price'] ?? 0);
                if ($name === '') return $this->reject($event, 'invalid_line', 'A non-product line requires a name.');
            }
            if ($price < 0) return $this->reject($event, 'invalid_line', 'Line price cannot be negative.');
            $skip = PosKitchenLines::allowSkip([
                'skip_kitchen' => $line['skip_kitchen'] ?? false,
                'item_type' => $type, 'item_name' => $name,
            ], $orderType, $skipUsed);
            if ($skip) $skipUsed = true;
            $out[] = [
                'id' => $this->numericId($line['line_id'] ?? null),
                'item_type' => $type, 'item_id' => $id, 'item_name' => $name,
                'quantity' => $quantity, 'unit_price' => round($price, 2),
                'subtotal' => round($quantity * $price, 2),
                'special_notes' => $line['notes'] ?? $line['special_notes'] ?? null,
                'is_tax_exempt' => (bool) ($line['is_tax_exempt'] ?? false),
                'skip_kitchen' => $skip,
            ];
        }
        return $out;
    }

    private function replaceLines(RestaurantOrder $order, array $lines): void
    {
        $order->items()->delete();
        foreach ($lines as $line) {
            $id = $line['id']; unset($line['id']);
            $item = new RestaurantOrderItem($line);
            if ($id) $item->id = $id;
            $item->order_id = $order->id;
            $item->save();
        }
    }

    private function recalculate(RestaurantOrder $order, array $data): void
    {
        $subtotal = round((float) $order->items()->sum('subtotal'), 2);
        $discount = isset($data['discount_cents']) ? ((int) $data['discount_cents']) / 100 : (float) ($data['discount_amount'] ?? 0);
        $tax = isset($data['tax_cents']) ? ((int) $data['tax_cents']) / 100 : (float) ($data['tax_amount'] ?? 0);
        $total = isset($data['total_cents']) ? ((int) $data['total_cents']) / 100 : round($subtotal - $discount + $tax, 2);
        if ($discount < 0 || $tax < 0 || $total < 0) throw new \InvalidArgumentException('Invalid order totals.');
        $order->update(['subtotal' => $subtotal, 'discount_amount' => $discount, 'tax_amount' => $tax, 'total_amount' => $total]);
    }

    private function orderFields(array $data, string $type, int $userId): array
    {
        return array_filter([
            'order_type' => $type, 'created_by' => $userId,
            'customer_id' => $data['customer_id'] ?? null, 'customer_name' => $data['customer_name'] ?? null,
            'customer_phone' => $data['customer_phone'] ?? null, 'delivery_address' => $data['delivery_address'] ?? null,
            'kitchen_notes' => $data['kitchen_notes'] ?? null, 'priority' => $data['priority'] ?? null,
        ], fn ($value) => $value !== null);
    }

    private function order(Company $company, AgentCoreEvent $event, array $data, string $aggregate): ?RestaurantOrder
    {
        $id = $this->mappedOrderId($company, $event, $aggregate)
            ?? ($this->legacyCommand($event) ? $this->numericId($data['server_order_id'] ?? $aggregate) : null);
        return $id ? RestaurantOrder::where('company_id', $company->id)->find($id) : null;
    }

    private function lockedOrder(Company $company, AgentCoreEvent $event, array $data, string $aggregate): ?RestaurantOrder
    {
        $id = $this->mappedOrderId($company, $event, $aggregate)
            ?? ($this->legacyCommand($event) ? $this->numericId($data['server_order_id'] ?? $aggregate) : null);
        $order = $id ? RestaurantOrder::where('company_id', $company->id)->lockForUpdate()->find($id) : null;
        if ($order && !in_array($event->payload['command_type'] ?? null,['order.line.correct','order.settle','print.complete'],true)
            && \App\Models\AgentCoreAggregateMapping::where('company_id',$company->id)->where('cloud_type','restaurant_order')
                ->where('cloud_id',$id)->whereNotNull('metadata->held_grant')->lockForUpdate()->first()) PosPromotions::stale();
        if ($order && !in_array($event->payload['command_type'] ?? null,['order.cancel','print.complete','print.fail'],true)
            && \App\Models\AgentCoreAggregateMapping::where('company_id',$company->id)->where('cloud_type','restaurant_order')
                ->where('cloud_id',$id)->whereNotNull('metadata->void_ticket')->lockForUpdate()->first()) {
            throw ValidationException::withMessages(['order'=>'Kitchen stop awaiting confirmation.']);
        }
        return $order;
    }

    private function mappedOrderId(Company $company, AgentCoreEvent $event, string $aggregate): ?int
    {
        $branchId = $this->branchId($event);
        $mapping = $this->aggregates->resolve(
            (int) $company->id, $branchId, 'restaurant_order', $aggregate, 'restaurant_order'
        );
        if ($mapping) return (int) $mapping->cloud_id;
        $legacy = $this->aggregates->resolveProjectedResult(
            (int) $company->id, $branchId, $aggregate, 'order_id'
        );
        if ($legacy && RestaurantOrder::where('company_id', $company->id)->whereKey($legacy)->exists()) {
            $this->aggregates->bind(
                (int) $company->id, $branchId, 'restaurant_order', $aggregate,
                'restaurant_order', $legacy, ['device_uid' => (string) $event->device_uid],
            );
            return $legacy;
        }
        return null;
    }

    private function mappedBusinessDate(Company $company, AgentCoreEvent $event, string $aggregate): ?string
    {
        $mapping = $this->aggregates->resolve(
            (int) $company->id, $this->branchId($event),
            'restaurant_order', $aggregate, 'restaurant_order'
        );
        $mappedDate = (string) (($mapping?->metadata ?? [])['business_date'] ?? '');
        if ($this->date($mappedDate)) return $mappedDate;

        $row = AgentCoreEvent::where('company_id', $company->id)
            ->where('device_uid', $event->device_uid)
            ->whereIn('projection_status', ['accepted', 'projected'])
            ->orderBy('id')->get(['payload', 'event_scope'])->first(function ($row) use ($event, $aggregate) {
                $payload = (array) $row->payload;
                $scope = (array) ($row->event_scope ?? []);
                $current = (array) ($event->event_scope ?? []);
                return (string) ($payload['aggregate_id'] ?? '') === $aggregate
                    && in_array((string) ($payload['command_type'] ?? ''), ['order.open', 'order.opened'], true)
                    && (string) ($scope['branch_id'] ?? '') === (string) ($current['branch_id'] ?? '');
            });
        $date = (string) (((array) ($row?->payload ?? []))['data']['business_date'] ?? '');
        return $this->date($date) ? $date : null;
    }

    private function additionsConfirmed(Company $company, AgentCoreEvent $event, string $aggregate, int $orderId, array $held): bool
    {
        foreach (array_slice($held['lines'],1) as $line) {
            $ticket = $line['line_id'];
            $addition = $this->aggregates->resolve($company->id,$this->branchId($event),
                'restaurant_addition',$ticket,'restaurant_order_item');
            if (($addition?->metadata['parent'] ?? null) !== $aggregate) return false;
            // The first matching durable ACK outlives spool cleanup. Only older
            // mappings may fall back to the exact completed handoff.
            if (array_key_exists('print_ack_event',$addition->metadata)) {
                if (empty($addition->metadata['print_ack_event'])) return false;
                continue;
            }
            $job = $this->localHandoffRow($company,$ticket);
            if (!$job || $job->status !== 'done' || (int)$job->restaurant_order_id !== $orderId
                || $job->printed_item_ids !== [(int)$addition->cloud_id]) return false;
        }
        return true;
    }

    private function saleMatchesHeldSnapshot(Company $company, AgentCoreEvent $event, string $aggregate, array $sale): bool
    {
        $mapping = $this->aggregates->resolve(
            (int) $company->id, $this->branchId($event),
            'restaurant_order', $aggregate, 'restaurant_order'
        );
        $held = (array) ($mapping?->metadata['amended_snapshot'] ?? $mapping?->metadata['order_snapshot'] ?? []);
        if ($this->unsupportedHeldTerms($held)) return false;
        if (isset($mapping?->metadata['amended_snapshot']) && empty($mapping->metadata['correction_ticket'])
            // A signed basket starts with several original lines on one KOT.
            // Its correction has separate receipt evidence, never add-on jobs.
            && empty($mapping->metadata['held_grant']['grants'])
            && !$this->additionsConfirmed($company,$event,$aggregate,(int)$mapping->cloud_id,$held)) return false;
        if ($ticket = $mapping?->metadata['correction_ticket'] ?? null) {
            if (!$this->correctionRecipeMatches($company,$held['lines'][0] ?? [])
                || ($sale['payment_method'] ?? null) !== 'cash' || $this->localHandoffRow($company, $ticket)?->status !== 'done'
                || $event->device_uid !== $mapping->metadata['device_uid']
                || $mapping->metadata['held_by'] !== $this->scopeUser($company, $event->event_scope)) return false;
        }
        if (isset($mapping?->metadata['amended_snapshot'])) {
            foreach (['subtotal_cents','discount_cents','tax_cents','total_cents'] as $field) {
                if (($held['totals'][$field] ?? 0) !== ($sale['totals'][$field] ?? null)) return false;
            }
        }
        // Sequential legacy orders have no single frozen hold snapshot.
        if (!$held) return true;
        if ((string) ($sale['order_id'] ?? '') !== $aggregate
            || (string) ($sale['business_date'] ?? '') !== (string) ($held['business_date'] ?? '')) {
            return false;
        }
        if (isset($held['delivery_handoff'])) return false;
        if (($held['totals']['tax_inclusive'] ?? false) === true) {
            if (($sale['totals']['tax_inclusive'] ?? false) !== true || ($sale['payment_method'] ?? null) !== 'cash') return false;
            foreach (['subtotal_cents','discount_cents','tax_cents','total_cents'] as $field) {
                if (!isset($held['totals'][$field]) || ($sale['totals'][$field] ?? null) !== $held['totals'][$field]) return false;
            }
        }
        $heldLines = (array) ($held['lines'] ?? []);
        $saleLines = (array) ($sale['items'] ?? []);
        if (count($heldLines) !== count($saleLines)) return false;
        foreach ($heldLines as $index => $line) {
            $candidate = (array) ($saleLines[$index] ?? []);
            foreach (['line_id', 'product_id', 'quantity', 'unit_price_cents'] as $key) {
                if ((string) ($candidate[$key] ?? '') !== (string) ($line[$key] ?? '')) return false;
            }
            foreach (['tax_snapshot', 'recipe_snapshot', 'deal_snapshot', 'direct_consumption_snapshot'] as $key) {
                if (($candidate[$key] ?? []) != ($line[$key] ?? [])) return false;
            }
        }
        return true;
    }

    private function mappedLineId(Company $company, AgentCoreEvent $event, string $aggregate, string $lineId): ?int
    {
        if ($lineId === '') return null;
        $mapping = $this->aggregates->resolve(
            (int) $company->id, $this->branchId($event), 'restaurant_order_line',
            $this->lineAggregate($aggregate, $lineId), 'restaurant_order_item'
        );
        return $mapping ? (int) $mapping->cloud_id : null;
    }

    private function mappedTableId(Company $company, AgentCoreEvent $event, string $aggregate): ?int
    {
        $mapping = $this->aggregates->resolve(
            (int) $company->id, $this->branchId($event),
            'restaurant_table', $aggregate, 'restaurant_table'
        );
        if ($mapping) return (int) $mapping->cloud_id;

        $rows = AgentCoreEvent::where('company_id', $company->id)
            ->where('device_uid', $event->device_uid)
            ->whereIn('projection_status', ['accepted', 'projected'])
            ->orderByDesc('id')->get(['payload', 'projection_result', 'event_scope']);
        foreach ($rows as $row) {
            $payload = (array) $row->payload;
            if ((string) ($payload['aggregate_id'] ?? '') !== $aggregate
                || !in_array((string) ($payload['command_type'] ?? ''), ['table.claim', 'table.assign', 'table.assigned'], true)) continue;
            $scope = (array) ($row->event_scope ?? []);
            $currentScope = (array) ($event->event_scope ?? []);
            if ((string) ($scope['branch_id'] ?? '') !== (string) ($currentScope['branch_id'] ?? '')) continue;
            $id = $this->numericId(((array) $row->projection_result)['table_id'] ?? null);
            if ($id) {
                $this->aggregates->bind(
                    (int) $company->id, $this->branchId($event),
                    'restaurant_table', $aggregate, 'restaurant_table', $id,
                );
                return $id;
            }
        }
        return null;
    }

    private function mappedTableOrderAggregate(Company $company, AgentCoreEvent $event, string $aggregate): ?string
    {
        $rows = AgentCoreEvent::where('company_id', $company->id)
            ->where('device_uid', $event->device_uid)
            ->whereIn('projection_status', ['accepted', 'projected'])
            ->orderByDesc('id')->get(['payload', 'event_scope']);
        foreach ($rows as $row) {
            $payload = (array) $row->payload;
            if ((string) ($payload['aggregate_id'] ?? '') !== $aggregate
                || (string) ($payload['command_type'] ?? '') !== 'table.claim') continue;
            $scope = (array) ($row->event_scope ?? []);
            $currentScope = (array) ($event->event_scope ?? []);
            if ((string) ($scope['branch_id'] ?? '') !== (string) ($currentScope['branch_id'] ?? '')) continue;
            $orderAggregate = (string) ($payload['data']['order_id'] ?? '');
            if ($orderAggregate !== '') return $orderAggregate;
        }
        return null;
    }

    private function missingOrder(AgentCoreEvent $event, string $aggregate): AgentCoreProjectionOutcome
    {
        return $this->retry($event, 'restaurant-order:' . $event->device_uid . ':' . $aggregate, 'The Local Core order mapping is not projected yet.');
    }

    private function scopeUser(Company $company, array $scope): ?int
    {
        $id = $this->numericId($scope['user_id'] ?? null);
        return $id && Schema::hasTable('users') && DB::table('users')->where('company_id', $company->id)->where('id', $id)->exists() ? $id : null;
    }

    private function transactionInScope(PosTransaction $transaction, array $scope): bool
    {
        if (!Schema::hasColumn('pos_transactions', 'branch_id')) return empty($scope['branch_id']);
        return (int) ($transaction->branch_id ?? 0) === (int) ($scope['branch_id'] ?? 0);
    }

    private function nextRevision(Company $company, AgentCoreEvent $event, string $aggregate, array $scope): int
    {
        $prior = AgentCoreEvent::where('company_id', $company->id)->where('device_uid', $event->device_uid)->where('id', '!=', $event->id)
            // Receipt alone does not mean a signed amendment reached the
            // order. Never advance stock, kitchen lines or a payment over a
            // missing projection. Preserve the legacy unsigned sequence.
            ->when(!empty($event->event_scope['_lease_id']), fn ($q) => $q->where('projection_status', 'projected'))
            ->get(['payload', 'event_scope']);
        $seen = [];
        foreach ($prior as $row) {
            $payload = (array) $row->payload;
            if ((string) ($payload['aggregate_id'] ?? '') !== $aggregate) continue;
            $rowScope = (array) ($row->event_scope ?? []);
            if ((string) ($rowScope['branch_id'] ?? '') !== (string) ($scope['branch_id'] ?? '')) continue;
            $seen[(int) ($payload['aggregate_revision'] ?? 0)] = true;
        }
        $contiguous = 0;
        while (isset($seen[$contiguous + 1])) $contiguous++;
        return $contiguous + 1;
    }

    private function numericId(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    private function branchId(AgentCoreEvent $event): int
    {
        return (int) (((array) ($event->event_scope ?? []))['branch_id'] ?? 0);
    }

    private function lineAggregate(string $orderAggregate, string $lineId): string
    {
        return hash('sha256', $orderAggregate . "\0" . $lineId);
    }

    private function legacyCommand(AgentCoreEvent $event): bool
    {
        return in_array((string) (((array) ($event->payload ?? []))['command_type'] ?? ''), [
            'order.opened', 'order.amended', 'order.claimed', 'order.settled',
            'order.cancelled', 'table.assigned', 'table.shifted', 'table.released',
            'kot.requested', 'kot.printed',
        ], true);
    }

    private function date(string $value): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $parsed !== false && $parsed->format('Y-m-d') === $value;
    }

    private function done(AgentCoreEvent $event, array $data): AgentCoreProjectionOutcome
    {
        return new AgentCoreProjectionOutcome('projected', ['event_id' => $event->event_id, 'status' => 'projected'] + $data);
    }

    private function reject(AgentCoreEvent $event, string $code, string $message): AgentCoreProjectionOutcome
    {
        return new AgentCoreProjectionOutcome('rejected', ['event_id' => $event->event_id, 'status' => 'rejected', 'code' => $code], $message);
    }

    private function retry(AgentCoreEvent $event, string $dependency, string $message): AgentCoreProjectionOutcome
    {
        return new AgentCoreProjectionOutcome('retryable', ['event_id' => $event->event_id, 'status' => 'retryable', 'dependency' => $dependency], $message, $dependency);
    }
}

final class RestaurantProjectionConflict extends \RuntimeException
{
}

final class RestaurantSettlementRollback extends \RuntimeException
{
    public function __construct(public readonly AgentCoreProjectionOutcome $outcome)
    {
        parent::__construct('Restaurant settlement did not commit.');
    }
}
