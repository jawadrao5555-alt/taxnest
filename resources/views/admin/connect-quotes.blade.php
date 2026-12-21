<x-admin-layout>
    <x-slot name="header"><h2>TaxNest Connect quotes</h2></x-slot>
    <main class="mx-auto max-w-5xl space-y-6 px-4 py-6">
        <h1 class="text-xl font-semibold">Negotiated quotes for {{ $tenant->name }}</h1>
        <p>@if(app()->environment('production'))Production purchase review.@else This is the sandbox billing workspace.@endif Saving an offer does not collect money, activate a subscription or send an invoice to a fiscal provider.</p>
        @if ($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
        @if (session('connect_saved_quote'))<p role="status">Quote saved <strong>{{ session('connect_saved_quote') }}</strong></p>@endif
        <form method="post" action="{{ route('admin.connect.billing.quotes.save-form', [$tenant->id]) }}" autocomplete="off" class="grid gap-3">
            @csrf
            <input type="hidden" name="request_id" value="{{ old('request_id', $requestId) }}">
            <label>Service <select name="service">@foreach ($services as $service)<option value="{{ $service }}" @selected(old('service') === $service)>{{ $service }}</option>@endforeach</select></label>
            <label>Term in months <select name="term_months">@foreach ([1,3,6,12] as $months)<option value="{{ $months }}" @selected((int)old('term_months') === $months)>{{ $months }}</option>@endforeach</select></label>
            <label>Agreed price (PKR) <input name="subtotal_pkr" required inputmode="decimal" value="{{ old('subtotal_pkr') }}"></label>
            <label>Discount (PKR) <input name="discount_pkr" required inputmode="decimal" value="{{ old('discount_pkr','0.00') }}"></label>
            @if(!app()->environment('production'))<p>For white-label branding, enter zero for included invoices and extra invoice pricing.</p>@endif
            <label>Included invoices <input name="invoice_allowance" type="number" min="0" max="10000000" value="{{ old('invoice_allowance') }}" required></label>
            <label>Price per additional invoice (PKR) <input name="overage_unit_pkr" required inputmode="decimal" value="{{ old('overage_unit_pkr','0.00') }}"></label>
            <label>Offer expiry <input type="date" name="expires_on" required value="{{ old('expires_on') }}"></label>
            <button type="submit" class="rounded bg-indigo-700 px-3 py-2 text-white">Save reviewed quote</button>
        </form>
        <section><h2 class="text-lg font-semibold">Saved offers</h2><ul class="space-y-2">
            @forelse ($quotes as $quote)
            <li><strong>{{ $quote['terms']['service'] }}</strong> · PKR {{ number_format(intdiv($quote['terms']['quoted_total_minor'], 100)) }}.{{ str_pad((string)($quote['terms']['quoted_total_minor'] % 100), 2, '0', STR_PAD_LEFT) }}
                · {{ $quote['terms']['term_months'] }} months · expires {{ $quote['terms']['expires_on'] }}<br>
                <small>{{ $quote['reference'] }}</small>
                @if($quote['activation'] === 'review_required')<a class="underline" href="{{ route('admin.connect.billing.proof.show', [$tenant->id, $quote['reference']]) }}">Review this purchase</a>@endif
            </li>@empty<li>No Connect quotes have been saved for this company.</li>@endforelse
        </ul></section>
    </main>
</x-admin-layout>
