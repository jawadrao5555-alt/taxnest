<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Invoice totals</title>
    <style>
        @page { margin: 20mm; }
        body { font: 11pt "DejaVu Sans", sans-serif; color: #1e293b; }
        header { border-top: 4pt solid #0f766e; padding-top: 12pt; word-wrap: break-word; }
        h1 { font-size: 21pt; margin: 20pt 0 8pt; }
        table { width: 100%; border-collapse: collapse; margin: 20pt 0; }
        th, td { text-align: left; padding: 10pt; border-bottom: 1pt solid #cbd5e1; }
        td { text-align: right; }
        tfoot { background: #e2e8f0; font-weight: bold; }
        small { color: #475569; }
    </style>
</head>
<body>
    <header>{{ $company->name }}</header>
    <h1>Invoice totals</h1>
    <p>Created from {{ $from->toDateString() }} through {{ $to->toDateString() }}</p>
    <p>{{ ['production' => 'Production (locked)', 'draft' => 'Draft', 'all' => 'All statuses'][$status] }}
        &nbsp; | &nbsp; {{ number_format($totals->invoices) }} invoices</p>
    <table>
        <thead><tr><th>Amount</th><td>PKR</td></tr></thead>
        <tbody>
            @foreach (['subtotal' => 'Subtotal', 'sales_tax' => 'Sales tax', 'wht' => 'Withholding tax'] as $field => $label)
                <tr><th>{{ $label }}</th><td>{{ number_format($totals->$field, 2) }}</td></tr>
            @endforeach
        </tbody>
        <tfoot><tr><th>Total</th><td>{{ number_format($totals->billed, 2) }}</td></tr></tfoot>
    </table>
    <small>TaxNest MIS &nbsp; | &nbsp; Generated {{ now()->format('Y-m-d H:i') }}</small>
</body>
</html>
