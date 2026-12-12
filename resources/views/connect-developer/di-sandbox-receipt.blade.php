<!doctype html>
<html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>FBR DI sandbox acknowledgement</title>
<style>
body{font:15px/1.45 system-ui,sans-serif;color:#111;background:#fff;margin:auto;padding:1rem;max-width:36rem}
header{border-bottom:2px solid {{ $brand['accent'] ?? '#334155' }}}h1{font-size:1.25rem}
dd{margin:0 0 .5rem;overflow-wrap:anywhere}dt{font-weight:600}.logo{max-width:120px;max-height:60px}
.qr{width:36mm;height:36mm;image-rendering:pixelated}table{width:100%;border-collapse:collapse;text-align:left}
th,td{padding:.25rem;border-bottom:1px solid #ccc;overflow-wrap:anywhere}@media print{body{padding:0}.proof{break-inside:avoid}}
</style>
<header>
@if(isset($brand['logo_png']))<img class="logo" alt="" src="data:image/png;base64,{{ $brand['logo_png'] }}">@endif
<strong>{{ $brand['name'] ?? 'TaxNest Connect' }}</strong><h1>FBR DI sandbox acknowledgement</h1>
</header>
<p>This is a sandbox receipt. It has no production fiscal value.</p>
<dl class="proof"><dt>FBR sandbox number</dt><dd>{{ $proof['fiscal_number'] }}</dd>
<dt>Vendor invoice ID</dt><dd>{{ $original['external_invoice_id'] }}</dd>
<dt>TaxNest Connect reference</dt><dd>{{ $proof['reference'] }}</dd>
<dt>Original issue date and time</dt><dd>{{ $original['issued_at'] }}</dd></dl>
<table><thead><tr><th>Item</th><th>Quantity</th><th>Tax (PKR)</th><th>Total (PKR)</th></tr></thead>
<tbody>@foreach($original['lines'] as $line)<tr><td>{{ $line['item_code'] }}</td><td>{{ $line['quantity'] }}</td><td>{{ $line['tax_amount'] }}</td><td>{{ $line['line_total'] }}</td></tr>@endforeach</tbody></table>
<p>Total including tax <strong>PKR {{ $original['invoice_total'] }}</strong></p>
<figure class="proof"><img class="qr" alt="FBR sandbox number QR" src="{{ $qr }}"><figcaption>{{ $proof['fiscal_number'] }}</figcaption></figure>
</html>
