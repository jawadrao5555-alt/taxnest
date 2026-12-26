<?php

namespace App\Services;

use App\Models\{AgentCoreEvent,Company,RestaurantOrder,User};

/** Only called under the restaurant order lock for changes and settlement. */
trait ProjectsHeldOffer
{
    private function heldOperator(Company $company, AgentCoreEvent $event, array $meta = []): int
    {
        $actor = $this->scopeUser($company,$event->event_scope);
        $user = User::where('company_id',$company->id)->find($actor);
        $grant = $meta['held_grant'] ?? [];
        $lines = $grant['grants'] ?? [$grant];
        $delegate = $lines[0]['delegate'] ?? null;
        if ($delegate !== null) {
            // The cashier signs only Hold and Settle. The primary signs the
            // physical handoff outcome using its own lease on the same journal.
            $action = $event->payload['command_type'] ?? '';
            $printing = $action === 'print.complete';
            $scope = $event->event_scope;
            if (!is_array($delegate) || !$user || !$user->is_active || !$company->restaurant_mode
                || !in_array($action,['order.hold','order.settle','print.complete'],true)
                || ($printing ? $user->role !== 'company_admin' : !$user->isPosCashier())
                || !PosAccessService::localCoreActionAllowed($user,$company,$action)
                || $meta['device_uid'] !== $event->device_uid || $event->device_uid !== ($scope['device_id'] ?? null)
                || (string)$meta['held_by'] !== $delegate['user_id']
                || (string)($meta['order_snapshot']['terminal_id'] ?? '') !== $delegate['drawer']
                || (string)$actor !== ($printing ? $delegate['primary_user'] : $delegate['user_id'])
                || (string)($scope['_lease_id'] ?? '') !== ($printing ? $grant['cash_lease'] : $delegate['lease_id'])) {
                PosPromotions::stale();
            }
            app(AgentCoreScopeLeaseService::class)->assertStored($company,$event);
            foreach ($lines as $q) {
                if (($q['delegate'] ?? null) != $delegate || $q['cash_lease'] !== $grant['cash_lease']
                    || $q['journal'] !== $lines[0]['journal']) PosPromotions::stale();
                CounterOfferDelegate::assertGrant($company,$q);
            }
            return $actor;
        }
        foreach ($lines as $q) if (isset($q['delegate'])) PosPromotions::stale();
        if (!$user || !$user->is_active || !$company->restaurant_mode || !isset($event->event_scope['branch_id'])
            || !PosAccessService::localCoreActionAllowed($user,$company,'order.line.correct')
            || empty($event->event_scope['_lease_id'])
            || ($meta && ($meta['held_by'] !== $actor || $meta['device_uid'] !== $event->device_uid
                || (string)$meta['held_grant']['cash_lease'] !== (string)$event->event_scope['_lease_id']))) {
            PosPromotions::stale();
        }
        if ($this->branchId($event) === 0) {
            if ($event->event_scope['branch_id'] !== '0') PosPromotions::stale();
            AgentCoreHeadOffice::assertEligible($company,$user);
        }
        return $actor;
    }

    private function heldReceipt(AgentCoreEvent $event, string $ticket): ?string
    {
        $data = $event->payload['data'] ?? [];
        if (($data['kind'] ?? null) !== 'kot' || ($data['order_id'] ?? null) !== $ticket) PosPromotions::stale();
        if (!isset($data['receipt_reference']) && !isset($data['kitchen_received'])) {
            if (!is_string($data['claim_token'] ?? null) || trim($data['claim_token']) === '') PosPromotions::stale();
            return null;
        }
        $ref = $data['receipt_reference'] ?? null;
        if (($data['kitchen_received'] ?? null) !== true || !is_string($ref) || trim($ref)!==$ref
            || !preg_match('/^[^\x00-\x1f\x7f]{3,80}$/uD',$ref)) PosPromotions::stale();
        return $ref;
    }

    private function heldTotals(array $grant): array
    {
        return ['subtotal_cents'=>(int)round(100*$grant['gross']),
            'discount_cents'=>(int)round(100*$grant['discount']),
            'tax_cents'=>(int)round(100*$grant['tax']),
            'total_cents'=>(int)round(100*$grant['total'])];
    }

    private function heldTermsForLines(Company $company, AgentCoreEvent $event, array $lines, string $day): array
    {
        foreach ($lines as $line) {
            if (($line['item_type'] ?? null) !== 'product' || !empty($line['skip_kitchen'])
                || !empty($line['item_discount']['value']) || !empty($line['deal_snapshot'])
                || isset($line['item_id']) && (string)$line['item_id'] !== (string)$line['product_id']
                || !is_array($line['held_offer'] ?? null) || $this->unsupportedHeldTerms($line)) PosPromotions::stale();
        }
        return count($lines) === 1
            ? CounterOfferPrice::verifyHeld($company,$event,$lines[0],$day)
            : CounterOfferPrice::verifyBasket($company,$event,$lines,$day);
    }

    private function originalHeldItems(Company $company, AgentCoreEvent $event, RestaurantOrder $order, array $meta, string $aggregate): array
    {
        $this->heldOperator($company,$event,$meta);
        $lines = $meta['order_snapshot']['lines'];
        $items = $order->items()->lockForUpdate()->get()->keyBy('id');
        $grant = $meta['held_grant'];
        if ($order->status !== 'held' || $order->assigned_cashier_id || $order->awaitingOnlinePayment()
            || $order->pos_transaction_id || $order->order_type !== 'takeaway' || $order->table_id
            || $items->count() !== count($lines) || count($meta['local_kot_item_ids']) !== count($lines)
            || $this->localHandoffRow($company,$aggregate)?->status !== 'done'
            || (float)$order->subtotal !== (float)$grant['gross'] || (float)$order->discount_amount !== (float)$grant['discount']
            || (float)$order->tax_amount !== (float)$grant['tax'] || (float)$order->total_amount !== (float)$grant['total']) {
            PosPromotions::stale();
        }
        $originals = [];
        foreach ($lines as $line) {
            $id = $this->mappedLineId($company,$event,$aggregate,$line['line_id']);
            $item = $items->pull($id);
            if (!$item || !$item->kot_printed_at || $item->skip_kitchen || !in_array($id,$meta['local_kot_item_ids'],true)
                || $item->item_type !== 'product' || (string)$item->item_id !== (string)$line['product_id']
                || $item->quantity != $line['quantity'] || round($item->unit_price*100) != $line['unit_price_cents']
                || (string)$item->special_notes !== (string)($line['notes'] ?? $line['special_notes'] ?? '')
                || round($item->subtotal*100) != $line['quantity']*$line['unit_price_cents']) PosPromotions::stale();
            $originals[] = $item;
        }
        return $originals;
    }

    private function editHeldOffer(Company $company, AgentCoreEvent $event, RestaurantOrder $order, $mapping,
        array $data, string $aggregate): AgentCoreProjectionOutcome
    {
        $meta = $mapping->metadata;
        $items = $this->originalHeldItems($company,$event,$order,$meta,$aggregate);
        $snapshot = $meta['order_snapshot'];
        $revision = $meta['aggregate_revision'];
        $index = $revision === 2 ? ($meta['corrected_index'] ?? 0)
            : array_search($data['repeat_line_id'] ?? null,array_column($snapshot['lines'],'line_id'),true);
        if (!is_int($index) || !isset($items[$index])) PosPromotions::stale();
        $item = $items[$index];
        $line = $snapshot['lines'][$index];
        $day = $meta['business_date'];
        if (($event->payload['command_type'] ?? null) !== 'order.line.correct'
            || ($event->payload['aggregate_revision'] ?? null) !== $revision+1
            || ($data['business_date'] ?? null) !== $day || $item->was_made || (float)$item->prepared_quantity > 0) {
            PosPromotions::stale();
        }
        if ($revision === 2) {
            $expected = ['business_date'=>$day,'kitchen_received'=>true,'stop_ticket'=>$meta['stop_ticket']];
            if (isset($meta['replacement_ticket'])) $expected['replacement_ticket']=$meta['replacement_ticket'];
            ksort($expected);
            ksort($data);
            if ($data !== $expected) PosPromotions::stale();
            foreach (array_filter([$meta['stop_ticket'],$meta['replacement_ticket'] ?? null]) as $ticket) {
                $map = $this->aggregates->resolve($company->id,$this->branchId($event),'restaurant_addition',$ticket,'restaurant_order_item');
                if (empty($map?->metadata['print_ack_event']) || ($map->metadata['parent'] ?? null) !== $aggregate
                    || (int)$map->cloud_id !== (int)$item->id) PosPromotions::stale();
            }
            $active = $meta['held_grant']['grants'][$index] ?? $meta['held_grant'];
            CounterOfferStock::releaseHeld($order->id,[$meta['original_grant']['grants'][$index] ?? $meta['original_grant']]);
            if (!isset($meta['replacement_ticket'])) {
                CounterOfferStock::reserveHeld($order->id,$active);
            }
            $meta['aggregate_revision']=3;
            $meta['receipt_event']=$event->event_id;
            $mapping->update(['metadata'=>$meta]);
            return $this->done($event,['order_id'=>$order->id,'kitchen_received'=>true]);
        }
        $swap = isset($data['replacement_line']);
        if ($revision !== 1 || ($data['confirmed_unprepared'] ?? null) !== true
            || ($data['repeat_line_id'] ?? null) !== $line['line_id']
            || array_diff(array_keys($data),['business_date','repeat_line_id','confirmed_unprepared',$swap?'replacement_line':'reduce_by'])) {
            PosPromotions::stale();
        }
        $suffix = substr(hash('sha256',$aggregate.'|2'),0,32);
        $tickets = ['stop_ticket'=>'extra-'.$suffix];
        if ($swap) {
            $this->heldTermsForLines($company,$event,$snapshot['lines'],$day);
            $next = $data['replacement_line'];
            if (!is_array($next) || ($next['quantity'] ?? null) !== $line['quantity']
                || (string)($next['product_id'] ?? '') === (string)$line['product_id']) PosPromotions::stale();
            if (($next['special_notes'] ?? $next['notes'] ?? '') !== ($line['special_notes'] ?? $line['notes'] ?? '')) PosPromotions::stale();
            $next['line_id']=$next['line_uid']=$tickets['replacement_ticket']='swap-'.$suffix;
        } else {
            $reduce = $data['reduce_by'] ?? null;
            if (!is_int($reduce) || $reduce < 1 || $reduce >= $line['quantity']) PosPromotions::stale();
            $next = $line;
            $next['quantity'] -= $reduce;
        }
        $snapshot['lines'][$index]=$next;
        $grant = $this->heldTermsForLines($company,$event,$snapshot['lines'],$day);
        $changed = $grant['grants'][$index] ?? $grant;
        if (strtotime($grant['authorized_at']) < strtotime($meta['held_grant']['authorized_at'])) PosPromotions::stale();
        if ($swap) CounterOfferStock::reserveHeld($order->id,$changed);
        foreach ($tickets as $key=>$ticket) {
            $job = KotPrintService::openLocalHandoff($company,$order,$ticket,[(int)$item->id],$event->device_uid,$meta['held_by'],now(),true);
            if (!$job || $job->status !== KotPrintService::LOCAL_STATUS || (int)$job->restaurant_order_id !== (int)$order->id
                || $job->printed_item_ids !== [(int)$item->id]) PosPromotions::stale();
            $this->aggregates->bind($company->id,$this->branchId($event),'restaurant_addition',$ticket,'restaurant_order_item',$item->id,
                ['parent'=>$aggregate,'device_uid'=>$event->device_uid,'actor'=>$meta['held_by'],'correction'=>true,
                 'held_lease'=>$grant['cash_lease'],'ticket_kind'=>$key,'print_ack_event'=>null]);
        }
        $next['line_subtotal_cents']=(int)round(100*$changed['gross']);
        $next['net_line_cents']=(int)round(100*$changed['net']);
        $snapshot['lines'][$index]=$next;
        $snapshot['totals']=$this->heldTotals($grant) + ['tax_inclusive'=>$grant['stock_mode'] !== 'exclusive'];
        $order->update(['subtotal'=>$grant['gross'],'discount_amount'=>$grant['discount'],
            'total_amount'=>$grant['total'],'tax_amount'=>$grant['tax']]);
        $mapping->update(['metadata'=>array_replace($meta,$tickets,['aggregate_revision'=>2,'corrected_index'=>$index,'original_grant'=>$meta['held_grant'],
            'held_grant'=>$grant,'amended_snapshot'=>$snapshot,'edit_event'=>$event->event_id])]);
        return $this->done($event,['order_id'=>$order->id]+$tickets);
    }
}
