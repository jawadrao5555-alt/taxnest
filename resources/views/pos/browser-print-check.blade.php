<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @include('pos.partials.print-paper', ['printPaper' => $paper])
    <title>{{ __('pos.cloud_browser_print_sample_title') }}</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; background: #f1f5f9; color: #111827; font: 14px Arial, sans-serif; }
        .controls { max-width: 720px; margin: 16px auto; padding: 12px; display: flex; gap: 12px; align-items: center; }
        button { cursor: pointer; border: 0; border-radius: 6px; padding: 10px 14px; background: #0f766e; color: white; font: inherit; }
        .sample { width: {{ $paper === 'a4' ? 'min(100% - 24px, 210mm)' : $paper }}; margin: 16px auto; padding: {{ $paper === 'a4' ? '18mm' : '3mm' }}; background: white; overflow-wrap: anywhere; }
        h1 { font-size: 1.2em; }
        .rule { border-top: 1px dashed #111827; margin: 12px 0; }
        @if($paper === 'a4')
        @page { size: A4; margin: 0; }
        @else
        @page { margin: 0; }
        @endif
        @media print {
            html, body { margin: 0; padding: 0; background: white; }
            .controls { display: none !important; }
            .sample { width: {{ $paper === 'a4' ? '210mm' : $paper }}; max-width: {{ $paper === 'a4' ? '210mm' : $paper }}; margin: 0; box-shadow: none; }
        }
    </style>
</head>
<body>
    <nav class="controls">
        <button type="button" onclick="window.print()">{{ __('pos.cloud_browser_print_sample_button') }}</button>
        <span>{{ __('pos.cloud_browser_print_sample_notice') }}</span>
    </nav>
    <main class="sample" data-browser-print-check="{{ $paper }}">
        <h1>{{ __('pos.cloud_browser_print_sample_title') }}</h1>
        <p>{{ __('pos.cloud_browser_print_sample_notice') }}</p>
        <div class="rule"></div>
        <p>{{ __('pos.cloud_browser_print_sample_paper', ['paper' => strtoupper($paper)]) }}</p>
        <div class="rule"></div>
        <p>{{ __('pos.cloud_browser_print_sample_end') }}</p>
    </main>
</body>
</html>
