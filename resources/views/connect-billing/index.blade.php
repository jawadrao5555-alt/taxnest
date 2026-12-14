<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Connect billing</title><main><h1>Connect billing</h1>
<p>Select a quote to view its terms, submit a bank transfer for review or check its payment and usage history.</p>
<ul>@forelse($quotes as $quote)<li><a href="{{ $quote['url'] }}">{{ $quote['terms']['service'] }} · PKR {{ number_format($quote['terms']['quoted_total_minor'] / 100, 2) }}</a>
({{ $quote['reference'] }}, expires {{ $quote['terms']['expires_on'] }})</li>@empty<li>No quotes have been issued to your company.</li>@endforelse</ul>
</main></html>
