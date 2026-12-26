<!DOCTYPE html>
@php
        $federalFiscal = app(\App\Services\PosFiscalReceipt::class)->federal($transaction);
 $urduScript = app()->getLocale() === \App\Support\PosLocale::URDU_SCRIPT; @endphp
<html lang="{{ $urduScript ? 'ur' : 'en' }}" dir="{{ $urduScript ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="UTF-8">
    @include('pos.partials.print-paper', ['printPaper' => ($hotelPaper ?? null) === 'a4' ? 'a4' : '80mm'])
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Receipt - {{ $transaction->invoice_number }}</title>
    <style>
        @page {
            margin: 0;
        }
        * { margin: 0; padding: 0; box-sizing: border-box; font-style: normal !important; }
        /* FONT SIMPLIFICATION (customer feedback Jul 2026): plain drafting —
           no italics, bold ONLY on business name / invoice numbers / grand total.
           Sizes trimmed ~1px + tighter spacing so the slip prints shorter while
           staying readable on cheap thermal heads.
           font-style hardening (ZFC Jul 2026): some printer drivers substitute an
           oblique face when Arial is missing — force upright on EVERY element. */
        body {
            font-family: Arial, 'Helvetica Neue', Helvetica, 'Segoe UI', sans-serif;
            font-size: 11px;
            width: 80mm;
            max-width: 80mm;
            margin: 0 auto;
            padding: 3mm;
            background: #fff;
            color: #000;
            line-height: 1.35;
            word-wrap: break-word;
            overflow-wrap: break-word;
            font-weight: normal;
        }
        .text-center { text-align: center; }
        .text-right { text-align: right; }
        .bold { font-weight: bold; }
        /* Paper-waste trim (owner, Jul 2026): tighter separators/margins so the
           slip prints shorter — readability sizes unchanged. */
        .separator { border-top: 1px dashed #000; margin: 2px 0; }
        .double-separator { border-top: 2px solid #000; margin: 2px 0; }

        .header { margin-bottom: 2px; }
        .header h1 { font-size: 15px; font-weight: bold; margin-bottom: 2px; word-wrap: break-word; color: #000; }
        .header p { font-size: 11px; line-height: 1.35; word-wrap: break-word; color: #000; font-weight: normal; }

        .info-table { width: 100%; border-collapse: collapse; margin: 2px 0; }
        .info-table td { font-size: 12px; padding: 1px 0; vertical-align: top; color: #000; font-weight: normal; }
        .info-table .info-label { width: 32%; white-space: nowrap; color: #000; }
        .info-table .info-value { width: 68%; text-align: right; word-wrap: break-word; color: #000; }

        .invoice-numbers { border: 1.5px solid #000; padding: 4px; margin: 3px 0; }
        .inv-table { width: 100%; border-collapse: collapse; }
        .inv-table td { font-size: 11px; padding: 1px 0; vertical-align: top; color: #000; }
        .inv-table .inv-label { white-space: nowrap; width: 35%; color: #000; }
        .inv-table .inv-value { text-align: right; word-wrap: break-word; overflow-wrap: break-word; word-break: break-all; font-family: Arial, 'Helvetica Neue', Helvetica, sans-serif; font-size: 10px; font-weight: bold; color: #000; }

        .items-table { width: 100%; margin: 3px 0; border-collapse: collapse; table-layout: fixed; }
        .items-table th { font-size: 10px; text-transform: uppercase; border-bottom: 1.5px solid #000; border-top: 1.5px solid #000; padding: 2px 1px; text-align: left; font-weight: normal; color: #000; }
        .items-table td { font-size: 12px; padding: 2px 1px; vertical-align: top; word-wrap: break-word; overflow-wrap: break-word; color: #000; font-weight: normal; }
        .items-table .col-item { width: 44%; text-align: left; }
        .items-table .col-qty { width: 16%; text-align: center; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .items-table .col-rate { width: 18%; text-align: right; }
        .items-table .col-total { width: 22%; text-align: right; }
        .items-table tbody tr { border-bottom: 1px dashed #000; }
        .items-table tbody tr:last-child { border-bottom: none; }
        .exempt-tag { font-size: 8px; font-weight: bold; color: #000; border: 1px solid #000; padding: 0 3px; margin-left: 3px; vertical-align: middle; letter-spacing: 0.3px; }
        .exempt-note { font-size: 9px; font-weight: normal; color: #000; text-align: center; margin: 3px 0 2px; padding: 2px 0; border-top: 1px dashed #000; border-bottom: 1px dashed #000; letter-spacing: 0.4px; }

        .totals-table { width: 100%; border-collapse: collapse; margin: 3px 0; }
        .totals-table td { font-size: 12px; padding: 1px 0; vertical-align: top; color: #000; font-weight: normal; }
        .totals-table .tot-label { text-align: left; color: #000; }
        .totals-table .tot-value { text-align: right; white-space: nowrap; color: #000; }
        .totals-table .grand-total td { font-size: 16px; font-weight: bold; padding: 4px 3px; color: #000; border-top: 2.5px solid #000; border-bottom: 2.5px solid #000; letter-spacing: 0.3px; }

        .pra-badge { border: 2px solid #000; padding: 4px; margin: 3px 0; text-align: center; font-size: 10px; overflow: hidden; color: #000; font-weight: normal; }
        .pra-badge .pra-title { font-size: 12px; font-weight: bold; margin-bottom: 2px; color: #000; }
        .pra-badge .pra-number { font-size: 10px; font-weight: bold; letter-spacing: 0; word-wrap: break-word; overflow-wrap: break-word; word-break: break-all; max-width: 100%; display: block; color: #000; }
        .local-badge { border: 1.5px dashed #000; padding: 4px; margin: 3px 0; text-align: center; font-size: 10px; color: #000; font-weight: normal; }
        .qr-code { text-align: center; margin: 3px 0; }
        .qr-code img { width: 84px; height: 84px; }
        .qr-code p { font-size: 10px; margin-top: 2px; color: #000; font-weight: normal; }
        .fiscal-qr-payment { display: flex; align-items: center; justify-content: center; gap: 8px; margin: 3px 0; break-inside: avoid; }
        .fiscal-qr-payment .qr-code { flex: 0 0 auto; margin: 0; }
        table.fiscal-qr-payment { display: table; width: 100%; table-layout: fixed; border-collapse: collapse; page-break-inside: avoid; }
        table.fiscal-qr-payment td { width: 50%; vertical-align: middle; }
        .compact-payment { flex: 1 1 auto; text-align: center; font-weight: bold; font-size: 13px; letter-spacing: .5px; color: #000; }

        .footer { margin-top: 3px; font-size: 11px; line-height: 1.35; color: #000; font-weight: normal; }

        @media print {
            /* PRINTABLE-WIDTH FIX v2 (owner report Jul 2026 — right edge STILL cut):
               80mm paper has only ~72mm printable width (hardware margins both sides).
               Some drivers report the FULL 80mm as the page size — width:auto then fills
               80mm and the right ~8mm falls in the unprintable strip. Cap content at the
               SAFE printable width (72mm) and center it: drivers reporting 72mm get an
               exact fit; drivers reporting 80mm get 4mm side margins that line up with
               the hardware margins. Never force physical paper width.
               v3 (Pizza Master Jul 2026): LEFT edge clipped too ("Customer" lost its
               'C') — 1mm side padding sat inside the head's dead zone on some
               printers. Side padding raised.
               v4 (Malik Chicken Broast Jul 2026): sides now 3mm (content ~66mm); 4mm TOP
               padding is deliberate breathing room so low-starting heads don't cut the logo.
               v5 (ZFC Pizza Point Jul 2026): margin auto → 0. When the Windows queue's
               default paper is A4 (misconfigured driver), auto-centering parks the body
               at ~65mm from the left — the 72mm print head then shows only the first
               1-2 letters of each line at the paper's right edge ("blank" receipts).
               LEFT-align instead: correct-size drivers print identically (3mm padding
               still clears the head's dead zone), misconfigured A4 queues stay readable.
               v6 (Pizza Master Jul 2026): v5's left-align regressed the LEFT edge on
               drivers whose page size is the FULL 80mm roll ("Roll Paper 80 x 297mm"):
               body sits at paper x=0, so 3mm side padding < the head's ~4mm dead zone —
               thin first glyphs vanish ("ITEM" → "TEM"). Sides raised to 4mm: full-width
               drivers clear the dead zone, 72mm-reporting drivers lose only 2mm content. */
            body { width: auto; max-width: 72mm; padding: 4mm 4mm 1mm; margin: 0; }
            /* v6 companion (Pizza Master Jul 2026): boxed elements draw their
               VERTICAL border lines at the extreme content edges — even with 4mm
               body padding those 1.5-2px lines sit exactly on the dead-zone
               boundary and are the first thing a misaligned head eats (video
               showed the SALE RECEIPT / TOTAL / PAYMENT boxes missing their left
               border). Inset every full-width bordered box 1mm per side so the
               corners always print; text tables keep the full content width. */
            .invoice-numbers, .pra-badge, .local-badge, .edge-box, .prepaid-banner { margin-left: 1mm; margin-right: 1mm; }
            .no-print { display: none !important; }
        }
        @media screen {
            body { padding: 10px; }
            .no-print { margin-bottom: 15px; text-align: center; font-family: Arial, sans-serif; }
        }
        {{-- COMPANY PRINT POSITION (31 Jul 2026, Pizza Master): the KOT-only
             center/left-margin options now apply to ALL slips so the shop can
             correct a driver-side offset from OUR settings. Opt-in per company;
             default (all OFF) keeps the v6 left-align behavior untouched.
             `html body` outranks the base `body` print rule above. --}}
        @php
            // Pizza Master (11 Aug 2026): receipts read their OWN margin columns;
            // NULL = fall back to legacy shared kot_* (old shops unchanged).
            $pmAlign = (bool) ($company->receipt_align_center ?? $company->kot_align_center ?? false);
            $pmMm    = max(0, min(30, (int) ($company->receipt_left_margin_mm ?? $company->kot_left_margin_mm ?? 0)));
        @endphp
        @if($pmAlign)
        @media print { html body { margin-left: auto; margin-right: auto; } }
        @elseif($pmMm > 0)
        @media print { html body { margin-left: {{ $pmMm }}mm; } }
        @endif

        @if($urduScript)
        /* Urdu script mode (Task 240; JNN-first since Task 1287 — owner chose
           Jameel Noori Nastaleeq "everywhere", overriding the Naskh-on-thermal
           decision). Browser + Desktop Agent renders are Chromium — Arabic
           shaping & bidi work natively. Layout stays LTR (columns/widths
           untouched, thermal-print-width rules intact); Unicode bidi flips
           each Urdu text run RTL on its own, so mixed label/number lines still
           line up. Fallbacks keep Arabic coverage when the web font can't load
           (offline agent). Line-height 1.9: Nastaleeq stacks ligatures taller
           than Naskh — 1.6 clips its ascenders/descenders.
           NOTE: DomPDF PDFs never reach here — PosLocale::applyPdfSafeLocale()
           drops 'ur' → 'rur' before every PDF render (DomPDF can't shape). */
        @include('partials.urdu-print-font')
        /* mPDF (Urdu PDF path, Task 260) resolves 'Jameel Noori Nastaleeq' via
           its registered fontdata key (MpdfRenderer), 'XB Riyaz' stays as its
           bundled fallback; browsers fall through to Noto Naskh → Tahoma. */
        body { font-family: 'Jameel Noori Nastaleeq', 'XB Riyaz', 'Noto Naskh Arabic', 'Urdu Typesetting', Tahoma, Arial, 'Segoe UI', sans-serif; line-height: 1.9; }
        @endif
    </style>
    @if(!empty($pdfMode))
    <style>
        /* DomPDF-only overrides: DomPDF's default media type is "screen", so the
           @media print rules above never apply and the fixed 80mm body width
           (plus padding) overflows the 226.77pt page — clipping the right edge.
           Let the body fill the PDF page instead, and hide screen-only chrome. */
        body { width: auto !important; max-width: none !important; margin: 0 !important; padding: 3mm !important; }
        .no-print { display: none !important; }
    </style>
    @endif
    @if(!empty($pdfMode) && ($pdfPaper ?? 'thermal') === 'a4')
    <style>
        /* A4 PDF PAPER MODE (customer video Jul 2026): the downloaded 80mm-wide PDF
           printed on a regular (non-thermal) printer came out shifted to the paper's
           right edge and clipped — desktop PDF viewers CENTER a small page on the
           driver's A4 canvas, and narrow tray paper only catches the left part.
           Opt-in per company (Receipt Settings → PDF Download Paper): the PDF page
           becomes real A4 and the receipt strip sits at the TOP-LEFT, so any office
           printer prints it straight. Must come AFTER the pdfMode block above so
           these !important rules win the cascade. */
        body { width: 72mm !important; max-width: 72mm !important; margin: 8mm 0 0 8mm !important; }
    </style>
    @endif
    @php
        $printStyle = $company->posReceiptStyle();
        $receiptOptions = \App\Support\PosReceiptOptions::forBill($company, $transaction);
        $rcptUsesCompactPayment = ($receiptOptions['show_payment'] ?? null) === 'show';
        $optionVisible = fn (string $key, bool $legacy = true): bool => \App\Support\PosReceiptOptions::visible($receiptOptions, $key, $legacy);
        if (in_array($receiptOptions['logo_position'] ?? '', ['center', 'side'], true)) $printStyle['logo'] = $receiptOptions['logo_position'];
        $receiptItemCols = 2 + (int) $optionVisible('show_quantity') + (int) $optionVisible('show_rate');
    @endphp
    <style>{!! \App\Support\PosReceiptTypography::css($company->invoice_display_prefs['pos_style'] ?? [], '80mm') !!}</style>
    @if($printStyle['bold'])
    <style>
        /* BOLD PRINT STYLE (customer request Jul 2026 — Pizza Master): whole
           receipt in bold like the KOT font — cheap thermal heads print the
           plain weight too thin/light. Opt-in per company (Receipt Settings).
           Toned down (owner, 24 Jul 2026 "kafi zyada bold"): 900+text-stroke
           read as blobby/over-inked on decent printers — plain bold 700, no
           stroke. */
        body, td, th, p, span, div, h1, strong { font-weight: bold !important; }
    </style>
    @endif
<style>{!! \App\Support\PosReceiptOptions::css($receiptOptions, '80mm') !!}</style>
@if(($hotelPaper ?? null) === 'a4')
<style>
@page { size: A4; margin: 14mm; }
html body { width: auto; max-width: 180mm; margin: 0 auto; padding: 0; }
@media print { html body { width: auto; max-width: 180mm; margin: 0; padding: 0; } }
</style>
@endif
</head>
<body>
    @empty($designSample)
    <div class="no-print" id="receiptActions">
        <button onclick="window.print()" style="padding: 10px 30px; background: #059669; color: white; border: none; border-radius: 8px; font-size: 14px; cursor: pointer; margin-right: 10px;">{{ __('pos.receipt_print') }}</button>
        <a href="{{ route('pos.transactions') }}" target="_top" style="padding: 10px 30px; background: #6b7280; color: white; border: none; border-radius: 8px; font-size: 14px; cursor: pointer; text-decoration: none; display: inline-block;">{{ __('pos.receipt_back') }}</a>
    </div>
    @endempty
    <script>
        var isInIframe = (window.self !== window.top);
        if (isInIframe) {
            var actions = document.getElementById('receiptActions');
            if (actions) actions.style.display = 'none';
        }
        // After print: keep the window open so cashier can reprint or take other actions.
        // Auto-close/redirect intentionally removed (user feedback: window was vanishing
        // after print dialog closed, blocking reprint and KOT). The on-page "Print Receipt"
        // and "Back to Transactions" buttons remain visible — user closes manually.
        // Iframe path is unaffected; the iframe self-signals afterprint via postMessage below.

        // AUTO-PRINT + POSTMESSAGE SIGNAL (Restaurant POS sale-time chain)
        // ----------------------------------------------------------------
        // When loaded with ?auto_print=1, automatically fire window.print().
        // When loaded with ?_signal=<token> inside the parent's hidden print
        // iframe, attach `afterprint` here (where it's reliable per spec) and
        // signal the parent via postMessage when the print dialog actually
        // closes. Parent then chains the next print (e.g. KOT) only AFTER
        // receiving this signal — eliminates the "KOT pops up before receipt"
        // race. Mirrors the wiring previously used in pos.restaurant.receipt.
        window.addEventListener('load', function() {
            var urlParams = new URLSearchParams(window.location.search);
            var frameSignal = urlParams.get('_signal');
            if (urlParams.get('auto_print') !== '1') return;
            if (isInIframe && frameSignal) {
                var signaled = false;
                var signalParent = function(event) {
                    if (signaled) return;
                    signaled = true;
                    try { window.parent.postMessage({ type: 'pos_print_done', signal: frameSignal, reason: event && event.type === 'afterprint' ? 'afterprint' : 'timeout' }, '*'); } catch (e) {}
                };
                window.addEventListener('afterprint', signalParent, { once: true });
                // Safety net inside the iframe — if afterprint never fires
                // (silent printer drivers), signal the parent after a generous
                // wait so the chain still advances.
                setTimeout(signalParent, 20000);
            }
            // First-print stutter fix (customer report, 25 Jul 2026): fire print
            // only once fonts/rendering are settled — cheap Windows thermal drivers
            // truncate jobs rasterized while the page is still busy. 2.5s failsafe
            // guarantees print ALWAYS fires (hidden iframes may throttle promises).
            var tnPrinted = false;
            var tnFirePrint = function() {
                if (tnPrinted) return;
                tnPrinted = true;
                window.print();
            };
            @if($urduScript)
            // Task 1287: Urdu receipts print in Jameel Noori Nastaleeq (~5.5 MB
            // on a cold cache) — request the face explicitly and allow a longer
            // bounded wait. Failsafe still guarantees the print ALWAYS fires
            // (a Naskh fallback receipt beats a lost receipt).
            var tnFontsReady = (document.fonts && document.fonts.load)
                ? document.fonts.load("16px 'Jameel Noori Nastaleeq'", "\u0627\u0631\u062F\u0648")
                : Promise.resolve();
            tnFontsReady.then(function() { setTimeout(tnFirePrint, 500); }, function() { setTimeout(tnFirePrint, 500); });
            setTimeout(tnFirePrint, 8000);
            @else
            var tnFontsReady = (document.fonts && document.fonts.ready) ? document.fonts.ready : Promise.resolve();
            tnFontsReady.then(function() { setTimeout(tnFirePrint, 500); });
            setTimeout(tnFirePrint, 2500);
            @endif
        });
    </script>

    @php
        // BULLETPROOF LOGO LOADING — Company::receiptLogoDataUri() embeds the logo
        // as a base64 data URI, downscaling multi-MB uploads to a cached small PNG.
        // NEVER embed the raw file here: huge base64 payloads break the Desktop
        // Agent's data-URL silent print (ERR_INVALID_URL) and bloat every receipt.
        $logoDataUri = $company->receiptLogoDataUri();
        $logoMissing = (bool) ($company->logo_path && !$logoDataUri);
        $addressLine = trim(($company->address ?? '') . (($company->city) ? ', ' . $company->city : ''));
        $phoneLine = trim(implode(' / ', array_filter([$company->phone ?? null, $company->mobile ?? null])));
        // Owner (Jul 2026): PRA and Local bills each have their OWN display set —
        // resolved per-transaction (PRA = pra mode + non-NULL status; else Local).
        $rp = $company->posReceiptPrefsFor($transaction);
        // Owner (Jul 2026, Pizza Master feedback): serial badge moves to the TOP box —
        // non-fiscal receipts merge "SALE RECEIPT / PROVISIONAL BILL" + serial into the
        // top invoice box (no duplicate badge at the bottom = shorter slip).
        // PRA fiscal + offline bills keep the classic POS/PRA number box.
        $rcptPraFiscal = $transaction->pra_status === 'submitted' && $transaction->pra_invoice_number;
        $rcptOffline = $transaction->pra_status === 'offline';
        $rcptTopBadge = !$rcptPraFiscal && !$rcptOffline;
        $rcptTopProvisional = ($transaction->invoice_mode ?? 'pra') === 'local';
        // Logo gate (Task #292): show_logo is the master switch (default true).
        // When on, logo_finals_only (Task #284) still applies as the sub-gate:
        // suppress on local/provisional bills when that sub-option is set.
        // Reporting-OFF finals (invoice_mode='pra' + pra_status=NULL) are NOT local,
        // so logo still prints on them. Default OFF for logo_finals_only = unchanged.
        $legacyShowLogo = (bool) ($printStyle['show_logo'] ?? true)
            && (!($printStyle['logo_finals_only'] ?? false) || !$rcptTopProvisional);
        $showLogo = $logoDataUri && $optionVisible('show_logo', $legacyShowLogo);
        // show_menu_qr gate (Task #292): when false, suppress both the public-profile
        // Menu QR and the invoice JSON fallback QR on non-fiscal receipts.
        // The PRA Sahulat fiscal QR (pra_status='submitted') is NEVER affected.
        $showReceiptQr = $optionVisible('show_menu_qr', (bool) ($printStyle['show_menu_qr'] ?? true));
    @endphp
    <div class="header text-center">
        {{-- Logo placement (customer request Jul 2026): logo sits to the RIGHT of the
             business name on one row (was stacked above it) — the header prints
             shorter. Table layout (not flex) so DomPDF renders it identically.
             'center' style (Pizza Master Jul 2026): LARGE centered logo above the
             name, like classic printed bills — opt-in via Receipt Settings. --}}
        @if($showLogo)
        @if($printStyle['logo'] === 'center')
        {{-- display:block kills the inline-image baseline gap under the logo
             (owner report Jul 2026: "remove space under logo"). --}}
        <div style="text-align:center; margin:0; padding:2mm 0 0; line-height:0;">
            <img src="{{ $logoDataUri }}" style="width:32mm; max-height:27mm; object-fit:contain; display:block; margin:0 auto;">
        </div>
        @if($rp['show_business_name'] ?? true)<h1>{{ $company->name }}</h1>@endif
        @else
        <table style="width:100%; border-collapse:collapse; margin-bottom:2px;">
            <tr>
                <td style="text-align:left; vertical-align:middle; width:64%; padding:0;">
                    @if($rp['show_business_name'] ?? true)<h1 style="text-align:left; margin:0;">{{ $company->name }}</h1>@endif
                </td>
                <td style="text-align:right; vertical-align:middle; width:36%; padding:0;">
                    <img src="{{ $logoDataUri }}" style="max-width:80px; max-height:42px; object-fit:contain;">
                </td>
            </tr>
        </table>
        @endif
        @else
        @if($rp['show_business_name'] ?? true)<h1>{{ $company->name }}</h1>@endif
        @endif
        @if($company->business_activity && $optionVisible('show_business_activity'))<p>{{ $company->business_activity }}</p>@endif
        @if(!empty($addressLine) && $rp['show_address'])<p>{{ $addressLine }}</p>@endif
        @if($phoneLine && $rp['show_mobile'])<p>{{ __('pos.rcpt_tel') }} {{ $phoneLine }}</p>@endif
        {{-- email_off wrappers (ZFC 13 Aug 2026): Cloudflare Scrape Shield rewrites
             bare emails into "[email protected]" in proxied HTML — receipts printed
             the literal placeholder. The comments disable obfuscation for this run. --}}
        @if($company->email && $rp['show_email'])<p><!--email_off-->{{ $company->email }}<!--/email_off--></p>@endif
        @if($company->website && $optionVisible('show_website'))<p>{{ $company->website }}</p>@endif
        @if($company->ntn && $rp['show_ntn'])<p><strong>NTN:</strong> {{ $company->ntn }}</p>@endif
        @if(!empty($company->fbr_registration_no) && $optionVisible('show_strn'))<p><strong>STRN:</strong> {{ $company->fbr_registration_no }}</p>@endif
    </div>

    @php
        // Bill Number Style (07 Aug 2026): when this bill's stream is set to
        // 'token', the frozen daily token (bill_token, allocated at bill birth)
        // becomes the BIG display number; the real serial stays underneath as
        // reference (khata / search / return sab serial par chalte hain).
        // Stream mirrors applyReportFilters: local = L-series OR reporting-OFF
        // final (NULL pra_status + no fiscal number).
        $rcptBillToken = null;
        // Task 647: single predicate (PosTransaction helpers). Exempt bills
        // (all items tax-exempt, never reported) follow the LOCAL number style —
        // they never get a PRA fiscal, so the PRA style would mislead.
        $rcptIsLocalStream = $transaction->isLocalBill() || $transaction->isExemptStream();
        // Aik hi faisla-gah (PosBillNumberStyle) — 'token' = 7, 'daily' = L007.
        $rcptBillToken = \App\Support\PosBillNumberStyle::bigNumber($company, $transaction);
        // Daily style (ZFC): print ONLY the large L00x calling number — never the
        // "Daily Token" label or the Bill Serial / local-invoice line. Internal
        // invoice_number stays on the bill for search/returns/reports.
        $rcptIsDailyStyle = \App\Support\PosBillNumberStyle::styleFor($company, $transaction) === 'daily';
        $rcptShowPosSerial = $optionVisible('show_pos_invoice_number')
            || ($rcptBillToken === null && !$rcptPraFiscal && !$federalFiscal);
    @endphp

    {{-- Order-number early lookup: for fiscal top box (code-style restaurant bills
         ONLY — style 'off'/'token' and retail bills must never print it).
         Schema-guarded per PROD drift convention. --}}
    @php
        $omRcptFullNum = null;
        try {
            if (($company->order_match_style ?? 'off') === 'code'
                && ($transaction->order_type ?? null)
                && \Illuminate\Support\Facades\Schema::hasColumn('restaurant_orders', 'token_no')) {
                $omEarlyRO = \App\Models\RestaurantOrder::where('company_id', $transaction->company_id)
                    ->where('pos_transaction_id', $transaction->id)
                    ->orderByDesc('id')
                    ->first();
                if ($omEarlyRO) { $omRcptFullNum = $omEarlyRO->order_number; }
            }
        } catch (\Throwable $e) { $omRcptFullNum = null; }

        // Return / credit-note receipt (Task 570): explicit query, never a lazy
        // relation (live has strict lazy loading).
        $rcptIsReturn = ($transaction->transaction_type ?? 'sale') === 'return';
        $hotelCreditSummary = $rcptIsReturn ? app(\App\Services\HotelCreditNoteSummary::class)->forCredit($transaction) : null;
        $rcptReturnParent = null;
        if ($rcptIsReturn && $transaction->parent_transaction_id) {
            try {
                $rcptReturnParent = \App\Models\PosTransaction::withoutGlobalScope('hide_archived')
                    ->where('company_id', $transaction->company_id)
                    ->find($transaction->parent_transaction_id);
            } catch (\Throwable $e) { $rcptReturnParent = null; }
        }
    @endphp
    @if($rcptIsReturn)
    <div class="separator"></div>
    <div style="text-align:center; padding:3px 0;">
        <strong style="font-size:13px; color:#000;">*** {{ __('pos.receipt_credit_note') }} ***</strong>
        @if($rcptReturnParent)
        <br><span style="font-size:9px; color:#000;">{{ __('pos.original_invoice_colon') }} {{ $rcptReturnParent->pra_invoice_number ?: $rcptReturnParent->invoice_number }}</span>
        @endif
    </div>
    @endif
    @if($rcptTopBadge)
    <div class="separator"></div>
    <div class="invoice-numbers" style="text-align:center; padding:4px 5px;">
        <strong style="font-size:12px; color:#000;">{{ $hotelCreditSummary ? __('pos.receipt_credit_note') : ($rcptTopProvisional ? __('pos.receipt_provisional_bill') : __('pos.receipt_sale_receipt')) }}</strong><br>
        @if($rcptIsDailyStyle && $rcptBillToken !== null)
        <span style="font-size:22px; font-weight:bold; color:#000; line-height:1.15;">{{ $rcptBillToken }}</span>
        @elseif($rcptBillToken !== null)
        <span style="font-size:9px; font-weight:700; color:#000;">{{ __('pos.daily_token_label') }}</span><br>
        <span style="font-size:22px; font-weight:bold; color:#000; line-height:1.15;">{{ $rcptBillToken }}</span>
        @if($rcptShowPosSerial)
        <br>
        <span style="font-size:9px; font-weight:600; color:#000;">{{ __('pos.bill_serial_label') }}: {{ $transaction->invoice_number }}</span>
        @endif
        @elseif($rcptShowPosSerial)
        <span style="font-size:13px; font-weight:bold; color:#000;">{{ $transaction->invoice_number }}</span>
        @endif
        @if($rcptTopProvisional)<br><span style="font-size:9px; color:#000;">{{ __('pos.receipt_provisional_note') }}</span>@endif
        {{-- Task 655: agent-mode bill printed while still 'pending' — chhoti wazahat
             ke yeh bill PRA ko report ho raha hai (taake "local bill" na samjha jaye). --}}
        @if(($transaction->pra_status ?? null) === 'pending')<br><span style="font-size:9px; color:#000;">{{ __('pos.receipt_pending_pra_note') }}</span>@endif
    </div>
    @elseif($rcptIsDailyStyle && $rcptBillToken !== null)
    <div class="invoice-numbers">
        <div style="text-align:center; padding:2px 0 3px;">
            <span style="font-size:22px; font-weight:bold; color:#000;">{{ $rcptBillToken }}</span>
        </div>
        <table class="inv-table">
            @if($omRcptFullNum && $optionVisible('show_order_match'))
            <tr>
                <td class="inv-label">Order #:</td>
                <td class="inv-value" style="font-weight:900;">{{ $omRcptFullNum }}</td>
            </tr>
            @endif
        </table>
    </div>
    @else
    <div class="invoice-numbers">
        @if($rcptBillToken !== null)
        <div style="text-align:center; padding:2px 0 3px;">
            <span style="font-size:9px; font-weight:700; color:#000;">{{ __('pos.daily_token_label') }}</span><br>
            <span style="font-size:22px; font-weight:bold; color:#000;">{{ $rcptBillToken }}</span>
        </div>
        @endif
        <table class="inv-table">
            @if($omRcptFullNum && $optionVisible('show_order_match'))
            <tr>
                <td class="inv-label">Order #:</td>
                <td class="inv-value" style="font-weight:900;">{{ $omRcptFullNum }}</td>
            </tr>
            @endif
            {{-- Number rows: PRA Fiscal # when reported; Local Invoice # (own serial)
                 for local-stream bills; POS serial fallback for PRA-stream bills
                 still awaiting fiscal number — no bill ever prints number-less.
                 Task 763 (15 Aug 2026): for submitted fiscal bills, ALSO print the
                 shop's own serial so customers can reference it. Token style shows
                 it as a small Ref row (token already dominant above); serial style
                 prints it as a full POS Invoice row. --}}
            @if($transaction->pra_invoice_number)
            @unless($federalFiscal)
            <tr>
                <td class="inv-label">{{ __('pos.receipt_pra_fiscal') }}:</td>
                <td class="inv-value">{{ $transaction->pra_invoice_number }}</td>
            </tr>
            @endunless
            @if($rcptShowPosSerial && $rcptBillToken !== null)
            <tr>
                <td class="inv-label" style="font-size:9px; font-weight:600; color:#000;">{{ __('pos.bill_serial_label') }}:</td>
                <td class="inv-value" style="font-size:9px; font-weight:600; color:#000;">{{ $transaction->invoice_number }}</td>
            </tr>
            @elseif($rcptShowPosSerial)
            <tr>
                <td class="inv-label">{{ __('pos.receipt_pos_invoice') }}:</td>
                <td class="inv-value">{{ $transaction->invoice_number }}</td>
            </tr>
            @endif
            @elseif($rcptShowPosSerial && $rcptIsLocalStream)
            <tr>
                <td class="inv-label">{{ __('pos.receipt_local_invoice') }}:</td>
                <td class="inv-value">{{ $transaction->invoice_number }}</td>
            </tr>
            @elseif($rcptShowPosSerial)
            <tr>
                <td class="inv-label">{{ __('pos.receipt_pos_invoice') }}:</td>
                <td class="inv-value">{{ $transaction->invoice_number }}</td>
            </tr>
            @endif
        </table>
    </div>
    @endif

    {{-- Order type (customer feedback, 23 Jul 2026): Dine-In / Take Away / Delivery
         printed bold + centered so counter staff spot it instantly. Only when the
         bill actually carries an order_type (restaurant flow) — retail bills skip. --}}
    @php
        $rcptOrderType = match ($transaction->order_type ?? null) {
            'dine_in' => 'DINE-IN',
            'takeaway' => 'TAKE AWAY',
            'delivery' => 'DELIVERY',
            default => null,
        };
    @endphp
    @if($rcptOrderType && $optionVisible('show_order_type'))
    <div style="text-align:center; padding:2px 0 3px;">
        <span style="display:inline-block; border:1.5px solid #000; padding:1px 10px; font-size:11px; font-weight:bold; letter-spacing:1px;">{{ $rcptOrderType }}</span>
    </div>
    @endif

    {{-- Order Matching (Aug 2026): print the SAME identifier the kitchen KOT
         carries so counter staff can pair a ready order with this bill.
         'token' = daily token number; 'code' = short unique ORD code.
         Guarded by Schema::hasColumn (PROD drift self-heal convention) and
         restricted to restaurant bills (order_type present). --}}
    @php
        $omRcptStyle = $company->order_match_style ?? 'off';
        $omRcptToken = null;
        $omRcptCode = null;
        if ($rcptOrderType && in_array($omRcptStyle, ['token', 'code'], true)
            && \Illuminate\Support\Facades\Schema::hasColumn('restaurant_orders', 'token_no')) {
            $omRcptOrder = \App\Models\RestaurantOrder::where('company_id', $transaction->company_id)
                ->where('pos_transaction_id', $transaction->id)
                ->orderByDesc('id')
                ->first();
            if ($omRcptOrder) {
                if ($omRcptStyle === 'token' && !empty($omRcptOrder->token_no)) {
                    $omRcptToken = (int) $omRcptOrder->token_no;
                } elseif ($omRcptStyle === 'code') {
                    $omRcptCode = \App\Services\OrderTokenService::shortCode($omRcptOrder->order_number);
                }
            }
        }
    @endphp
    @if($omRcptToken && $optionVisible('show_order_match'))
    <div style="text-align:center; padding:2px 0 3px;">
        <span style="display:inline-block; border:2px solid #000; padding:2px 14px; font-size:16px; font-weight:900;">{{ __('pos.order_match_token_label') }} {{ $omRcptToken }}</span>
        <div style="font-size:9px; font-weight:400; padding-top:1px;">{{ __('pos.order_match_token_caption') }}</div>
    </div>
    @elseif($omRcptCode && !$rcptPraFiscal && $optionVisible('show_order_match'))
    {{-- Short-code box: only for non-fiscal bills; fiscal bills show the full order number in the top invoice box --}}
    <div style="text-align:center; padding:2px 0 3px;">
        <span style="display:inline-block; border:2px solid #000; padding:2px 14px; font-size:14px; font-weight:900; letter-spacing:2px;">{{ $omRcptCode }}</span>
    </div>
    @endif

    <table class="info-table">
        @if($optionVisible('show_date'))
        <tr><td class="info-label">{{ __('pos.receipt_date') }}:</td><td class="info-value">{{ $transaction->created_at->format(\App\Support\PosReceiptOptions::dateFormat($receiptOptions)) }}</td></tr>
        @endif
        @if($transaction->terminal && $optionVisible('show_terminal'))
        <tr><td class="info-label">{{ __('pos.receipt_terminal') }}:</td><td class="info-value">{{ $transaction->terminal->terminal_name }}</td></tr>
        @endif
        @if($transaction->customer_name && $optionVisible('show_customer_name'))
        <tr><td class="info-label">{{ __('pos.receipt_customer') }}:</td><td class="info-value">{{ $transaction->customer_name }}</td></tr>
        @endif
        @if($transaction->customer_phone && $optionVisible('show_customer_phone'))
        <tr><td class="info-label">{{ __('pos.receipt_phone') }}:</td><td class="info-value">@if($transaction->order_type === 'delivery' || $transaction->delivery_address)<strong>{{ $transaction->customer_phone }}</strong>@else{{ $transaction->customer_phone }}@endif</td></tr>
        @endif
        @if($transaction->delivery_address && $optionVisible('show_delivery_address'))
        <tr><td class="info-label">{{ __('pos.receipt_deliver') }}:</td><td class="info-value"><strong>{{ $transaction->delivery_address }}</strong></td></tr>
        @endif
        {{-- Delivery Riders (Jul 2026): assigned rider on delivery receipts (display-only, all branches). --}}
        @if($transaction->rider)
        <tr><td class="info-label">{{ __('pos.receipt_rider') }}:</td><td class="info-value">{{ $transaction->rider->name }}</td></tr>
        @endif
        {{-- Task 830: no-rider delivery closed by a staff member (rider_id NULL, delivered_by set).
             Schema guard = PROD drift convention. Explicit relation load — live has strict lazy loading. --}}
        @php
            $rcptClosedBy = null;
            $rcptClosedAt = null;
            try {
                if (($transaction->order_type ?? null) === 'delivery'
                    && empty($transaction->rider_id)
                    && !empty($transaction->delivered_by)
                    && \Illuminate\Support\Facades\Schema::hasColumn('pos_transactions', 'delivered_by')) {
                    $rcptClosedByUser = \App\Models\User::find($transaction->delivered_by);
                    if ($rcptClosedByUser) {
                        $rcptClosedBy = $rcptClosedByUser->name;
                        $rcptClosedAt = !empty($transaction->delivered_at)
                            ? \Carbon\Carbon::parse($transaction->delivered_at)->format('d M H:i')
                            : null;
                    }
                }
            } catch (\Throwable $e) { $rcptClosedBy = null; }
        @endphp
        @if($rcptClosedBy && $optionVisible('show_closed_by'))
        <tr><td class="info-label">{{ __('pos.receipt_closed_by') }}:</td><td class="info-value">{{ $rcptClosedBy }}@if($rcptClosedAt) · {{ $rcptClosedAt }}@endif</td></tr>
        @endif
        {{-- The inherited info row uses the same label as the compact footer. --}}
        @if(!$rcptUsesCompactPayment && $optionVisible('show_payment'))
        <tr><td class="info-label">{{ __('pos.receipt_payment_mode') }}:</td><td class="info-value"><strong style="font-weight:bold; text-transform:uppercase;">{{ \App\Support\PosPaymentLabels::label($transaction->payment_method) }}</strong></td></tr>
        @endif
        @if($transaction->creator && $rp['show_cashier'])
        <tr><td class="info-label">{{ __('pos.receipt_cashier') }}:</td><td class="info-value">{{ $transaction->creator->name }}</td></tr>
        @endif
        {{-- Task 646 (Aug 2026): waiter-originated bills also print the WAITER's
             name (KOT already carries it since Task 620). Explicit guarded query —
             live has strict lazy loading + PROD schema drift convention; only
             source='waiter' orders qualify, cashier-punched bills add no line. --}}
        @php
            // hasColumn guard = PROD schema-drift convention only; any other
            // failure must surface (no blanket catch — a silently missing
            // waiter line is invisible to everyone).
            $rcptWaiterName = !empty($designSample) ? 'Sample waiter' : null;
            if (empty($designSample) && ($transaction->order_type ?? null)
                && \Illuminate\Support\Facades\Schema::hasColumn('restaurant_orders', 'source')) {
                $rcptWaiterRO = \App\Models\RestaurantOrder::where('company_id', $transaction->company_id)
                    ->where('pos_transaction_id', $transaction->id)
                    ->where('source', 'waiter')
                    ->with('creator')
                    ->orderByDesc('id')
                    ->first();
                $rcptWaiterName = $rcptWaiterRO?->creator?->name;
            }
        @endphp
        @if($rcptWaiterName && $optionVisible('show_waiter'))
        <tr><td class="info-label">{{ __('pos.receipt_waiter') }}:</td><td class="info-value">{{ $rcptWaiterName }}</td></tr>
        @endif
        {{-- Table name (Aug 2026): dine-in receipts show the table label so staff
             can match a printout to the right table instantly. Floor name appended
             when the company uses multiple floors. Schema guard = PROD drift convention. --}}
        @php
            $rcptTableLabel = null;
            if (($transaction->order_type ?? null) === 'dine_in'
                && \Illuminate\Support\Facades\Schema::hasColumn('restaurant_orders', 'table_id')) {
                $rcptTableRO = \App\Models\RestaurantOrder::where('company_id', $transaction->company_id)
                    ->where('pos_transaction_id', $transaction->id)
                    ->with('table.floor')
                    ->orderByDesc('id')
                    ->first();
                if ($rcptTableRO && $rcptTableRO->table) {
                    $rcptTableLabel = 'T-' . $rcptTableRO->table->table_number;
                    if ($optionVisible('show_floor') && $rcptTableRO->table->floor && $rcptTableRO->table->floor->name) {
                        $rcptTableLabel .= ' — ' . $rcptTableRO->table->floor->name;
                    }
                }
            }
        @endphp
        @if($rcptTableLabel && $optionVisible('show_table'))
        <tr><td class="info-label">{{ __('pos.receipt_table') }}:</td><td class="info-value">{{ $rcptTableLabel }}</td></tr>
        @endif
    </table>

    @php
        // Owner decision (Jul 2026): the "Show Tax on Receipt" toggle applies to ALL
        // receipts, including PRA fiscal ones. When OFF the customer copy shows only
        // the grand total (subtotal + tax lines hidden — showing subtotal alone would
        // reveal the tax gap). Item Rate/Amt show the ORIGINAL as-entered (ex-tax)
        // prices — owner update Jul 2026: shelf prices must read exactly as typed,
        // even though lines then intentionally do NOT sum to the grand total.
        // Tax is ALWAYS submitted to PRA in full regardless; full details remain
        // visible via PRA Sahulat app QR scan.
        // Per-type since Jul 2026: PRA receipts read the PRA set (pos_receipt_show_tax
        // column), Local receipts read the Local set — both resolved in $rp above.
        $showTaxLines = (bool) ($rp['show_tax'] ?? true);
        // Tax-Inclusive Pricing (Menu-Rate-Final): item lines are MENU (tax-in)
        // prices; the header subtotal column is stored ex-tax-consistent, so the
        // receipt Subtotal re-adds the included tax to read as the menu sum
        // (lines then sum exactly to Subtotal; TOTAL = Subtotal − Discount).
        $rcptInclusive = (bool) ($transaction->tax_inclusive ?? false);
        // Card-save: retain the menu-price reference and stored inclusive tax/
        // payable. Owner requested no separate Card Discount display line.
        $rcptMenuRate = $rcptInclusive ? ($transaction->tax_menu_rate ?? null) : null;
        $rcptCardSave = $rcptMenuRate !== null && (float) $rcptMenuRate > 0
            && abs((float) $rcptMenuRate - (float) $transaction->tax_rate) >= 0.005;
        $rcptSubtotal = $rcptCardSave
            ? (float) $transaction->items->sum('subtotal')
            : ($rcptInclusive
                ? round((float) $transaction->subtotal + (float) $transaction->tax_amount, 2)
                : (float) $transaction->subtotal);
    @endphp
    @if($optionVisible('show_separators'))
    <div class="separator" data-item-table-separator="top"></div>
    @endif
    <table class="items-table">
        <thead>
            <tr>
                <th class="col-item">{{ __('pos.receipt_item') }}</th>
                @if($optionVisible('show_quantity'))<th class="col-qty">{{ __('pos.receipt_qty') }}</th>@endif
                @if($optionVisible('show_rate'))<th class="col-rate">{{ __('pos.receipt_rate') }}</th>@endif
                <th class="col-total">{{ __('pos.receipt_amount') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach($transaction->items as $item)
            @php
                $lineAmt = (float) $item->subtotal;
                $lineRate = (float) $item->unit_price;
            @endphp
            <tr>
                <td class="col-item">
                    @if($optionVisible('show_item_serial', false)){{ $loop->iteration }}. @endif{{ $item->item_name }}@if($showTaxLines && $item->is_third_schedule)<span class="exempt-tag">3rd Sch</span>@elseif($showTaxLines && $item->is_tax_exempt)<span class="exempt-tag">NT</span>@endif
                </td>
                @if($optionVisible('show_quantity'))<td class="col-qty">{{ rtrim(rtrim(number_format($item->quantity, 2, '.', ''), '0'), '.') ?: '0' }}</td>@endif
                @if($optionVisible('show_rate'))<td class="col-rate">{{ number_format($lineRate, 0) }}</td>@endif
                <td class="col-total">{{ number_format($lineAmt, 0) }}</td>
            </tr>
            {{-- Per-item comment (owner voice note, 23 Aug 2026): cart row ke pen se
                 likha note ab tak sirf KOT par chhapta tha — customer ke bill par
                 nazar hi nahi aata tha ("comments bill par print nahi hote"). --}}
            @if($item->promotion_snapshot)<tr><td colspan="{{ $receiptItemCols }}" style="font-size:9px;">{{ __('pos_promotions.label') }}: {{ $item->promotion_snapshot['title'] }} · {{ $item->promotion_snapshot['percent'] }}% · −{{ number_format($item->promotion_discount, 2) }}</td></tr>@endif
            @if(!empty($item->fulfillment))<tr><td colspan="{{ $receiptItemCols }}" style="font-size:9px;">{{ \App\Support\PosFulfillment::label($item->fulfillment) }}</td></tr>@endif
            @if(!empty($item->special_notes) && $optionVisible('show_item_notes'))
            <tr>
                <td class="col-item" colspan="{{ $receiptItemCols }}" style="padding-left:8px; font-size:9px; font-weight:normal;">&nbsp;&nbsp;* {{ $item->special_notes }}</td>
            </tr>
            @endif
            {{-- Deal components (frozen snapshot) — indented, NO price columns: the
                 deal line above carries the money; these are informational only. --}}
            @if($item->item_type === 'deal' && is_array($item->deal_snapshot) && $optionVisible('show_deal_components'))
            @foreach($item->deal_snapshot as $comp)
            <tr>
                <td class="col-item" style="padding-left:8px; font-size:9px;">&nbsp;&nbsp;• {{ (int)($comp['qty'] ?? 1) }}x {{ $comp['name'] ?? 'Item' }}</td>
                @if($optionVisible('show_quantity'))<td class="col-qty"></td>@endif
                @if($optionVisible('show_rate'))<td class="col-rate"></td>@endif
                <td class="col-total"></td>
            </tr>
            @endforeach
            @endif
            @endforeach
        </tbody>
    </table>

    @if($optionVisible('show_separators'))
    <div class="separator" data-item-table-separator="bottom"></div>
    @endif
    @if(!empty($transaction->notes) && $optionVisible('show_bill_notes'))
    <div style="font-size:10px; font-weight:normal; color:#000; padding:2px 0;">{{ __('pos.receipt_note') }}: {!! nl2br(e($transaction->notes)) !!}</div>
    <div class="separator"></div>
    @endif

    <table class="totals-table">
        @if(($showTaxLines || $rcptCardSave) && $optionVisible('show_subtotal'))
        <tr>
            <td class="tot-label">{{ $rcptCardSave ? __('pos.receipt_menu_total') : __('pos.receipt_subtotal') }}:</td>
            <td class="tot-value">PKR {{ number_format($rcptSubtotal, 2) }}</td>
        </tr>
        @endif
        @if($transaction->discount_amount > 0)
        <tr>
            <td class="tot-label">{{ __('pos.receipt_discount') }}{{ $transaction->discount_type === 'percentage' ? ' ('.$transaction->discount_value.'%)' : '' }}:</td>
            <td class="tot-value">-PKR {{ number_format($showTaxLines ? $transaction->discount_amount : round((float) $transaction->discount_amount), 2) }}</td>
        </tr>
        @endif
        @if($showTaxLines)
        <tr>
            <td class="tot-label">{{ __('pos.receipt_tax') }} ({{ rtrim(rtrim(number_format((float) $transaction->tax_rate, 2, '.', ''), '0'), '.') }}%{{ $rcptInclusive ? ' incl.' : '' }}):</td>
            <td class="tot-value">PKR {{ number_format($transaction->tax_amount, 2) }}</td>
        </tr>
        @endif
    </table>
    <div class="double-separator"></div>
    <table class="totals-table">
        @if((float)($transaction->fbr_service_charge ?? 0)>0)
        <tr><td class="tot-label">FBR POS Fee:</td><td class="tot-value">PKR {{ number_format($transaction->fbr_service_charge,2) }}</td></tr>
        @endif
        <tr class="grand-total">
            <td class="tot-label">{{ $hotelCreditSummary ? __('hotel_credit.credit_amount', [], 'en') : __('pos.receipt_total_caps') }}:</td>
            <td class="tot-value">PKR {{ number_format($showTaxLines ? $transaction->total_amount : round((float) $transaction->total_amount), 2) }}</td>
        </tr>
        {{-- Cash Received / Wapsi (owner request, Jul 2026): printed only when the
             cashier actually typed the received cash AND change is due. --}}
        @include('pos.hotel._receipt-settlement')
        @if($transaction->rider_collection_amount !== null)
        <tr><td class="tot-label">PAID AT COUNTER</td><td class="tot-value">PKR {{ number_format(max(0, (float) $transaction->total_amount - (float) $transaction->rider_collection_amount), 2) }}</td></tr>
        <tr><td class="tot-label">RIDER TO COLLECT</td><td class="tot-value">PKR {{ number_format((float) $transaction->rider_collection_amount, 2) }}</td></tr>
        @endif
        @if(strtolower((string) $transaction->payment_method) === 'cash' && (float) ($transaction->cash_received ?? 0) > 0 && (float) ($transaction->change_due ?? 0) > 0.001)
        <tr>
            <td class="tot-label">{{ __('pos.receipt_cash') }}:</td>
            <td class="tot-value">PKR {{ number_format((float) $transaction->cash_received, 2) }}</td>
        </tr>
        <tr class="grand-total">
            <td class="tot-label">{{ __('pos.receipt_change') }}:</td>
            <td class="tot-value">PKR {{ number_format((float) $transaction->change_due, 2) }}</td>
        </tr>
        @endif
    </table>

    {{-- Task 816: split-payment breakdown — printed receipt mirrors the public
         /bill/{token} page (Task 803). Shown ONLY when ≥2 raw pos_payments rows
         exist (single-method bills unchanged). relationLoaded guard: render
         paths that don't eager-load 'payments' simply skip the section — prod
         strict lazy-loading never throws. Mirrors receipt_58mm; keep in sync. --}}
    @php
        $rcptPayBreakdown = [];
        try {
            if ($transaction->relationLoaded('payments') && ($transaction->payments ?? collect())->count() >= 2) {
                // Bucket aliases so the customer sees a friendly label; legacy
                // 'card' + 'debit_card' + 'credit_card' collapse into one Card row.
                $rcptPayAliases = ['card', 'debit_card', 'credit_card'];
                $rcptPayGrouped = [];
                foreach ($transaction->payments as $rcptPayRow) {
                    $rcptPayMethod = strtolower((string) $rcptPayRow->payment_method);
                    $rcptPayBucket = $rcptPayMethod === 'cash' ? 'cash'
                        : (in_array($rcptPayMethod, $rcptPayAliases, true) ? 'card' : 'other:' . $rcptPayMethod);
                    $rcptPayGrouped[$rcptPayBucket] = ($rcptPayGrouped[$rcptPayBucket] ?? 0) + (float) $rcptPayRow->amount;
                }
                foreach ($rcptPayGrouped as $rcptPayBucket => $rcptPayAmount) {
                    $rcptPayBreakdown[] = [
                        'label'  => $rcptPayBucket === 'cash' ? __('pos.receipt_pay_cash')
                            : ($rcptPayBucket === 'card' ? __('pos.receipt_pay_card') : __('pos.receipt_pay_other')),
                        'amount' => $rcptPayAmount,
                    ];
                }
            }
        } catch (\Throwable $e) {
            $rcptPayBreakdown = [];
        }
    @endphp
    @if(count($rcptPayBreakdown) >= 1)
    <div class="separator"></div>
    <table class="totals-table">
        <tr>
            <td class="tot-label" colspan="2" style="font-weight:bold; text-transform:uppercase;">{{ __('pos.payment_breakdown') }}</td>
        </tr>
        @foreach($rcptPayBreakdown as $rcptPayLine)
        <tr>
            <td class="tot-label">{{ $rcptPayLine['label'] }}:</td>
            <td class="tot-value">PKR {{ number_format($rcptPayLine['amount'], 2) }}</td>
        </tr>
        @endforeach
    </table>
    @endif

    {{-- Task 647: exempt-bill clarifier — approved neutral wording, small/plain,
         no box, render-time locale. --}}
    @if($transaction->isExemptStream())
    <div style="font-size:9px; font-weight:normal; color:#000; text-align:center; margin:2px 0; padding:1px 0;">{{ __('pos.receipt_exempt_clarifier') }}</div>
    @endif

    @php
        // Keep inherited receipt behavior. An explicit Show uses one compact
        // label by the QR (or on its own) even for counter and table sales.
        $rcptPayRaw = strtolower((string) $transaction->payment_method);
        $rcptPayLabel = \App\Support\PosPaymentLabels::upper($transaction->payment_method);
        $rcptIsDelivery = ($transaction->order_type ?? '') === 'delivery'
            || !empty($transaction->delivery_address) || $transaction->rider;
        $rcptShowCompactPayment = $optionVisible('show_payment', $rcptIsDelivery);
    @endphp
    @if($rcptIsDelivery && $rcptShowCompactPayment && $rcptPayRaw === 'qr_payment')
    {{-- Prominent paid marker helps the rider avoid collecting again. --}}
    <div class="prepaid-banner" style="border: 3px solid #000; text-align: center; font-weight: bold; font-size: 16px; letter-spacing: 1px; padding: 4px 2px; margin: 4px 0; color: #000;">&#10003; {{ __('pos.rcpt_prepaid_marker') }}</div>
    @endif

    @include('pos.hotel._credit-summary', ['summary' => $hotelCreditSummary, 'creditAmount' => $transaction->total_amount, 'creditReceipt' => true])
    @if($federalFiscal)
        @include('pos.receipts._dual-fiscal', ['fiscalQrSize' => 84])
        @if($rcptShowCompactPayment)<div class="compact-payment">{{ __('pos.rcpt_payment_banner') }} {{ $rcptPayLabel }}</div>@endif
    @elseif($transaction->pra_status === 'submitted' && $transaction->pra_invoice_number)
    @php
        // QR carries the RAW PRA invoice number (PRA Sahulat app format).
        // minVersion 4 (ZFC 13 Aug 2026): same module grid as the local invoice
        // QR so both QR types look visually consistent — content untouched.
        $praQr = $transaction->pra_invoice_number
            ? \App\Support\QrImage::dataUri($transaction->pra_invoice_number, 5, 4)
            : ($transaction->pra_qr_code ?: '');
    @endphp
    @if($praQr)
    @if($rcptShowCompactPayment)
    <table class="fiscal-qr-payment" role="presentation"><tr><td>
    @endif
        <div class="qr-code">
            <img src="{{ $praQr }}" alt="PRA Verification QR">
            @if($rp['show_verify_line'] ?? true)
            <p>{{ __('pos.receipt_scan_verify') }}</p>
            @endif
        </div>
    @if($rcptShowCompactPayment)
    </td><td class="compact-payment">{{ __('pos.rcpt_payment_banner') }} {{ $rcptPayLabel }}</td></tr></table>
    @endif
    @elseif($rcptShowCompactPayment)
    <div class="compact-payment">{{ __('pos.rcpt_payment_banner') }} {{ $rcptPayLabel }}</div>
    @endif
    @elseif($transaction->pra_status === 'offline')
    <div class="local-badge">
        {{ __('pos.receipt_offline_invoice') }}<br>
        {{ __('pos.receipt_offline_sync_auto') }}<br>
        {{ $transaction->invoice_number }}
    </div>
    @if($rcptShowCompactPayment)<div class="compact-payment">{{ __('pos.rcpt_payment_banner') }} {{ $rcptPayLabel }}</div>@endif
    @else
    @php
        // Reporting-OFF FINALS vs provisionals (client report Jul 2026 — ZFC):
        // finals with PRA reporting OFF are invoice_mode 'pra' + NULL pra_status —
        // they are REAL completed sales, NOT provisionals. Only deliberate
        // provisionals (invoice_mode 'local') may carry the PROVISIONAL badge.
        $rcptIsProvisional = ($transaction->invoice_mode ?? 'pra') === 'local';
        // F8: local/provisional receipts carry the PUBLIC profile QR when the
        // company enabled its public page (PRA fiscal branch above is untouched).
        // Task #292: show_menu_qr=false suppresses BOTH the Menu QR and the invoice
        // JSON fallback QR. $showReceiptQr computed in the @php block above.
        if ($showReceiptQr) {
            // Task 777 (ZFC, 16 Aug 2026): plain-text QR payloads do NOTHING
            // when scanned on iPhone/most Androids — encode a URL instead that
            // opens the public bill-details page (/bill/{share_token},
            // unguessable, name follows show_business_name there too). The
            // bill URL takes priority over the menu QR: the bill page itself
            // carries the menu link when the public profile is enabled.
            $billPageTok = $transaction->publicBillToken();
            $publicUrl = $billPageTok ? null : \App\Http\Controllers\PublicProfileController::publicUrlFor($transaction->company);
            if ($billPageTok) {
                $qrUrl = \App\Support\QrImage::dataUri(url('/bill/' . $billPageTok), 5, 4);
                $qrCaption = __('pos.receipt_scan_bill');
            } elseif ($publicUrl) {
                // share_token column missing (PROD drift) — menu QR as before.
                $qrUrl = \App\Support\QrImage::dataUri($publicUrl, 5, 4);
                $qrCaption = __('pos.receipt_scan_menu');
            } else {
                // Task 777 (ZFC, 16 Aug 2026): plain-text QR payloads do NOTHING
                // when scanned on iPhone/most Androids — encode a URL instead
                // that opens the public bill-details page (/bill/{share_token},
                // unguessable, name follows show_business_name there too).
                $billPageTok = $transaction->publicBillToken();
                if ($billPageTok) {
                    $qrUrl = \App\Support\QrImage::dataUri(url('/bill/' . $billPageTok), 5, 4);
                    $qrCaption = __('pos.receipt_scan_bill');
                } else {
                    // share_token column missing (PROD drift) — legacy text payload.
                    // ZFC issue #9 (28 Jul 2026): business name OFF => QR payload
                    // must not leak the name either.
                    $qrLines = [
                        $rcptIsProvisional ? 'Provisional Bill' : 'Sale Receipt',
                        $transaction->invoice_number,
                        $transaction->created_at->format('d/m/Y H:i'),
                        'Total: ' . number_format($transaction->total_amount, 2),
                    ];
                    if ($rp['show_business_name'] ?? true) {
                        $qrLines[] = $transaction->company->name ?? 'TaxNest PRA POS';
                    }
                    $qrUrl = \App\Support\QrImage::dataUri(implode("\n", $qrLines), 5, 4);
                    $qrCaption = __('pos.receipt_scan_invoice');
                }
            }
        } else {
            $qrUrl = null;
            $qrCaption = '';
        }
    @endphp
    {{-- Bottom SALE RECEIPT / PROVISIONAL badge removed (owner, Jul 2026) — the
         serial badge now prints in the TOP box; only the QR remains down here. --}}
    @if($qrUrl)
    <div @class(['fiscal-qr-payment' => $rcptShowCompactPayment])>
        <div class="qr-code receipt-extra-qr">
            <img src="{{ $qrUrl }}" alt="Invoice QR" style="width: 84px; height: 84px; margin: 3px auto;">
            @if($optionVisible('show_qr_caption'))<p style="font-size: 10px; color: #000;">{{ $qrCaption }}</p>@endif
        </div>
        @if($rcptShowCompactPayment)<div class="compact-payment">{{ __('pos.rcpt_payment_banner') }} {{ $rcptPayLabel }}</div>@endif
    </div>
    @elseif($rcptShowCompactPayment)
    <div class="compact-payment">{{ __('pos.rcpt_payment_banner') }} {{ $rcptPayLabel }}</div>
    @endif
    @endif

    <div class="footer text-center">
        @if($rp['show_footer'])<p>{{ $hotelCreditSummary ? __('hotel_credit.receipt_footer', [], 'en') : ($rp['footer_text'] ?? __('pos.receipt_thank_purchase')) }}</p>@endif
        @if($rp['show_developed_by'] ?? true)<p>{{ __('pos.brand_developed_by') }}</p>@endif
        @if(!empty($receiptOptions['extra_note']) && is_string($receiptOptions['extra_note']))<p>{{ $receiptOptions['extra_note'] }}</p>@endif
        @if($optionVisible('show_print_time'))<p>{{ now()->format('d/m/Y h:i:s A') }}</p>@endif
    </div>
</body>
</html>
