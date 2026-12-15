<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $ack['environment'] === 'sandbox' ? 'Sandbox IMS acknowledgement' : 'Lab IMS acknowledgement' }}</title><style>
@page {size:auto;margin:4mm} * {box-sizing:border-box} body {max-width:76mm;margin:auto;padding:3mm;color:#111;background:#fff;font:13px/1.45 system-ui,sans-serif;overflow-wrap:anywhere}
header {padding-bottom:2mm;border-bottom:2px solid {{ $ack['receipt_brand']['accent'] ?? '#303030' }} } h1 {margin:1mm 0;font-size:1.25rem} dt {font-weight:bold} dd {margin:0 0 2mm}
.logo {display:block;max-width:42mm;max-height:12mm} .qr {width:32mm;height:32mm} table {border-collapse:collapse;width:100%} th,td {text-align:right;padding:1mm} th:first-child,td:first-child {text-align:left} .fiscal {text-align:center;border-top:1px dashed #555;padding-top:2mm} header,.fiscal {break-inside:avoid}
</style></head><body><header>
@isset($ack['receipt_brand'])<img class="logo" alt="Business logo" src="data:image/png;base64,{{ $ack['receipt_brand']['logo_png'] }}"><strong>{{ $ack['receipt_brand']['name'] }}</strong>@endisset
<h1>{{ $ack['environment'] === 'sandbox' ? 'Sandbox IMS acknowledgement' : 'Lab IMS acknowledgement' }}</h1><p>@if($ack['environment'] === 'sandbox')Test copy · @endif Accepted by the original local fiscal device</p></header>
<dl><dt>Vendor invoice ID</dt><dd>{{ $externalId }}</dd><dt>Connect reference</dt><dd>{{ $ack['reference'] }}</dd>
<dt>Original issue time</dt><dd>{{ $issuedAt }}</dd>
<dt>Central verification</dt><dd>{{ $ack['reported'] ? 'Verified' : 'Unconfirmed' }}</dd></dl>
<table><thead><tr><th>Item code</th><th>Qty</th><th>Total (PKR)</th></tr></thead><tbody>
@foreach($items as [$code, $quantity, $lineTotal])<tr><td>{{ $code }}</td><td>{{ $quantity }}</td><td>{{ $lineTotal }}</td></tr>@endforeach
</tbody></table><p>Tax (PKR) {{ $tax }}<br><strong>Total (PKR) {{ $total }}</strong></p>
<section class="fiscal"><p>{{ $ack['environment'] === 'sandbox' ? 'Original sandbox fiscal number' : 'Original fiscal number' }}<br><strong>{{ $ack['fiscal_number'] }}</strong></p>
<img class="qr" alt="{{ $ack['environment'] === 'sandbox' ? 'Sandbox fiscal number QR code' : 'Fiscal number QR code' }}" src="{{ $qr }}"></section></body></html>
