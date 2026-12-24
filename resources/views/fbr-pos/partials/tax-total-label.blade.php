@php
    // The header holds the checkout default. Only a uniform saved rate describes the whole bill.
    $rates = $transaction->items->map(fn ($line) => ($line->is_third_schedule || $line->is_tax_exempt || $line->tax_rate === null)
        ? null : (float) $line->tax_rate)->uniqueStrict();
@endphp
{{ __('pos.receipt_tax') }}@if($rates->count() === 1 && $rates->first() !== null) ({{ $rates->first() }}%)@endif