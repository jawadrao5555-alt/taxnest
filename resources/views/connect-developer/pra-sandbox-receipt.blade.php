<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>PRA sandbox receipt</title>
<style>
@page { size:auto; margin:4mm; }
* { box-sizing:border-box; } body { margin:auto; max-width:76mm; padding:3mm; font:13px/1.45 system-ui,sans-serif; color:#111; background:white; }
header { overflow-wrap:anywhere; padding-bottom:2mm; border-bottom:3px solid {{ $brand['accent'] }}; } h1 { font-size:1.25rem; margin:1mm 0; }
p { margin:2mm 0; } dl { display:grid; grid-template-columns:1fr auto; gap:1mm; } dt,dd { margin:0; }
table { width:100%; border-collapse:collapse; font-size:12px; } th,td { text-align:right; padding:1mm; }
th:first-child,td:first-child { text-align:left; } th { border-bottom:1px solid #555; }
.fiscal { text-align:center; border-top:1px dashed #555; padding-top:2mm; overflow-wrap:anywhere; }
img.receipt-logo { display:block; width:auto; height:auto; max-width:42mm; max-height:12mm; } img { width:32mm; height:32mm; } header,.fiscal,tr { break-inside:avoid; }
</style></head><body>
<header>@isset($brand['logo_png'])<img class="receipt-logo" alt="Business logo" src="data:image/png;base64,{{ $brand['logo_png'] }}">@endisset<strong>{{ $brand['name'] }}</strong><h1>PRA sandbox receipt</h1><p>Test environment · Sandbox provider accepted</p></header>
<dl><dt>Sandbox POS ID</dt><dd>{{ $payload['POSID'] }}</dd><dt>Issue time (Pakistan)</dt><dd>{{ str_replace('T', ' ', $payload['DateTime']) }}</dd></dl>
<table><thead><tr><th>Item</th><th>Qty</th><th>Tax (Rs.)</th><th>Total (Rs.)</th></tr></thead><tbody>
@foreach($payload['Items'] as $item)
<tr><td>{{ $item['ItemCode'] }}</td><td>{{ number_format($item['Quantity'], 3, '.', '') }}</td><td>{{ number_format($item['TaxCharged'], 2) }}</td><td>{{ number_format($item['TotalAmount'], 2) }}</td></tr>
@endforeach
</tbody></table>
<dl><dt>Sale value</dt><dd>Rs. {{ number_format($payload['TotalSaleValue'], 2) }}</dd>
<dt>Tax</dt><dd>Rs. {{ number_format($payload['TotalTaxCharged'], 2) }}</dd>
<dt><strong>Bill total</strong></dt><dd><strong>Rs. {{ number_format($payload['TotalBillAmount'], 2) }}</strong></dd></dl>
<div class="fiscal"><p>Original merchant reference<br>{{ $payload['USIN'] }}</p>
<p>Sandbox fiscal number<br><strong>{{ $number }}</strong></p><img alt="Sandbox fiscal number QR code" src="{{ $qr }}">
<p>Sandbox copy for testing</p></div>
</body></html>
