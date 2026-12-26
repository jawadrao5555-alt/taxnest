@php
    $grant = json_decode($bill->offline_rider_claim, true);
    $actor = auth('pos')->user();
@endphp
<div class="max-w-xs whitespace-normal text-left text-xs">
    <strong>Reserved for offline delivery</strong>
    <p>Do not collect from the customer again.</p>
    @if($actor && ($actor->role === 'company_admin' || $actor->pos_role === 'pos_admin')
        && is_int($grant['until_ms'] ?? null) && now()->getTimestampMs() > $grant['until_ms']
        && \Illuminate\Support\Facades\Schema::hasTable('pos_rider_handovers'))
        <details>
            <summary class="cursor-pointer font-semibold">Lost phone • reconcile counted cash</summary>
            <form class="space-y-2" method="POST" action="{{ route('pos.riders.settle', $bill->rider_id) }}">
                @csrf
                <input type="hidden" name="bill_ids[]" value="{{ $bill->id }}">
                <input type="hidden" name="offline_claim" value="{{ hash('sha256', $bill->offline_rider_claim) }}">
                <label>Original handover receipt reference
                    <input name="handover_reference" required pattern="[A-Za-z0-9][A-Za-z0-9_\-]{5,63}" class="block rounded">
                </label>
                <label>Cash counted (Rs)
                    <input name="received_amount" required type="number" min="0.01" step="0.01" class="block rounded">
                </label>
                <label class="block">
                    <input name="counted_original_cash" required type="checkbox" value="1">
                    I counted the full original cash handed over by {{ $bill->rider->name }} for {{ $bill->invoice_number }}.
                </label>
                <button type="submit" class="rounded bg-purple-700 px-3 py-2 text-white">Record this handover once</button>
            </form>
        </details>
    @endif
    @if(\App\Services\PosRiderClaimCancellation::allowed($actor, (int) $bill->company_id)
        && is_int($grant['until_ms'] ?? null) && now()->getTimestampMs() > $grant['until_ms']
        && \Illuminate\Support\Facades\Schema::hasTable('pos_rider_claim_cancellations'))
        <details class="mt-2">
            <summary class="cursor-pointer font-semibold">Cancel an unused offline claim</summary>
            <p>If anyone is unsure whether cash was collected, leave the claim on hold for reconciliation.</p>
            <form class="space-y-2" method="POST" action="{{ route('pos.deliveries.cancel-offline-claim', $bill->id) }}">
                @csrf
                <input type="hidden" name="offline_claim" value="{{ hash('sha256', $bill->offline_rider_claim) }}">
                <label class="block">Evidence of no collection
                    <select name="evidence_source" required class="block rounded">
                        <option value="">Select evidence</option>
                        <option value="signed_rider_statement">Signed rider statement</option>
                        <option value="documented_delivery_review">Documented delivery review</option>
                    </select>
                </label>
                <label class="block">Evidence reference (6–64 characters, include a digit)
                    <input name="evidence_reference" required minlength="6" maxlength="64" class="block rounded">
                </label>
                <label class="block">Reason for cancellation
                    <textarea name="reason" required maxlength="500" class="block rounded"></textarea>
                </label>
                <label class="block">
                    <input type="checkbox" name="cash_finding" value="verified_no_cash" required>
                    I verified that no cash was collected for {{ $bill->invoice_number }} by {{ $bill->rider->name }} or anyone else.
                </label>
                <p>The delivery will remain open with the same rider.</p>
                <button class="rounded bg-amber-700 px-3 py-2 text-white" type="submit">Cancel offline claim only</button>
            </form>
        </details>
    @endif
</div>
