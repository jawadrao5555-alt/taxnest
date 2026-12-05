<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Connect receipt branding sample</title>
    <style>
        main { box-sizing: border-box; width: 100%; max-width: 58mm; margin: 0 auto; padding: 2mm; font: 10pt system-ui, sans-serif; }
        h1 { margin: 0; padding: 2mm; font-size: 12pt; text-align: center; overflow-wrap: anywhere; }
        h1, .status { border: 1px solid currentColor; }
        .status { text-align: center; padding: 1mm; font-weight: bold; }
        table { width: 100%; border-collapse: collapse; }
        th, td { text-align: start; padding: 1mm 0; border-bottom: 1px solid currentColor; }
        td:last-child, th:last-child { text-align: end; }
        @media print {
            @page { margin: 0; }
            .screen-only { display: none; }
            h1 { color: #111 !important; background: #fff !important; }
        }
    </style>
</head>
<body>
<main>
    <h1 data-connect-brand style="color: {{ $preview['accent_text'] }}; background-color: {{ $preview['accent'] }}">{{ $preview['display_name'] }}</h1>
    <p class="status">SAMPLE ONLY<br>Not a fiscal receipt</p>
    @if ($unsaved)
        <p>Unsaved branding preview</p>
    @endif
    <p>Reference: DEMO-BRAND-001</p>
    <table>
        <caption>Fictional test items</caption>
        <thead><tr><th scope="col">Item</th><th scope="col">PKR</th></tr></thead>
        <tbody>
            <tr><td>Sample service A</td><td>75.00</td></tr>
            <tr><td>Sample service B</td><td>25.00</td></tr>
        </tbody>
        <tfoot><tr><th scope="row">Total</th><td>100.00</td></tr></tfoot>
    </table>
    <p>TaxNest Connect · No fiscal submission</p>
    <p class="screen-only">Use your browser’s Print command for this sample.</p>
</main>
</body>
</html>
