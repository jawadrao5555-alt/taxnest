<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <style>
        * { box-sizing: border-box }
        body { margin: 0; background: #f4f7f8; color: #152d32; font: 1rem/1.55 system-ui, sans-serif }
        main { max-width: 45rem; margin: 2rem auto; padding: 1.5rem; background: white; border: 1px solid #d4e1e2; border-radius: .75rem }
        h1, h2 { line-height: 1.2; margin: .5rem 0 }
        h1 { font-size: clamp(1.55rem, 4vw, 2rem) }
        h2 { font-size: 1.25rem }
        form, section[aria-label] { margin-top: 1.25rem; border-top: 1px solid #d4e1e2; padding-top: 1.25rem }
        label, input { display: block }
        input { width: 100%; margin: .4rem 0 .75rem; padding: .65rem; border: 1px solid #758c90; border-radius: .35rem; font: inherit }
        button { background: #0a5657; color: white; padding: .65rem 1.1rem; border: none; border-radius: .35rem; font: inherit; cursor: pointer }
        code, strong { overflow-wrap: anywhere }
        img { width: 32mm; height: 32mm; image-rendering: pixelated }
        @media (max-width: 48rem) { main { margin: .6rem; padding: 1rem } }
        @media print { main { border: 0; margin: 0; padding: 0 } form, .setup { display: none } }
    </style>
    <title>Connect Lab Sandbox Intake</title>
</head>
<body>
<main>
    <h1>Connect Lab Sandbox Intake</h1>
    <p>Active branch <strong>{{ $branchName }}</strong></p>
    <section class="setup">
    @if ($credentialActive)
        <p>Sandbox API credential active for this branch.</p>
        @if ($intakeOnlyReady)
            <p>Fiscal dispatch is OFF. Confirm the authenticated capabilities response before sending an intake-only request.</p>
        @else
            <p>Intake-only demo unavailable: fiscal dispatch is not confirmed OFF. Do not send a demo invoice.</p>
        @endif
    @elseif ($lookupAvailable)
        <p>Sandbox submission is paused. Previously attempted invoices remain available for lookup.</p>
    @else
        <p>Sandbox intake not configured for this branch. Contact your TaxNest administrator.</p>
    @endif
    @if ($credentialGeneration)
        <p>Credential generation {{ $credentialGeneration }}. Only the TaxNest administrator can rotate or revoke this credential.</p>
    @endif
    <p>This read-only check cannot issue credentials or submit invoices. An active credential does not prove Agent pairing, tax mapping, provider availability, or real FBR acceptance.</p>
    @if (\App\Services\TaxNestConnect\LabSandboxEnrollment::available() && Route::has('connect.lab-setup.index'))
        <p class="setup"><a href="{{ route('connect.lab-setup.index') }}">Review the branch's sandbox setup device</a></p>
    @endif
    </section>
    @if ($lookupAvailable)
        <form method="POST" action="{{ route('connect.developer.lab-sandbox.original') }}" autocomplete="off">
            @csrf
            <input type="hidden" name="selected_branch" value="{{ $branchId }}">
            <label>Original external invoice ID <input name="external_invoice_id" maxlength="128" required></label>
            <button type="submit">Look up saved result</button>
        </form>
    @endif
    @if ($receipt)
        <section aria-label="Saved sandbox receipt">
            <h2>Saved sandbox receipt status</h2>
            <p>Connect reference <code>{{ $receipt['reference'] }}</code></p>
            <p>{{ match ($receipt['status']) {
                'ims_local_accepted' => 'The local IMS acknowledged this invoice.',
                'verification_pending' => 'The outcome is uncertain. Recover this original before any further action.',
                'ims_rejected' => 'The local IMS rejected this invoice.',
                'received' => 'The original was received for intake.',
                default => 'Waiting for the original IMS result.'
            } }}</p>
            @if ($receipt['status'] === 'ims_local_accepted' && filled($receipt['fiscal_number']) && filled($receipt['qr_payload']))
                <p>Sandbox fiscal number <strong>{{ $receipt['fiscal_number'] }}</strong></p>
                @if ($qr = \App\Support\QrImage::dataUri($receipt['qr_payload'], 6))
                    <img src="{{ $qr }}" alt="Saved sandbox fiscal QR">
                @endif
                <p>Central verification {{ $receipt['reported'] ? 'confirmed' : 'unconfirmed' }}.</p>
            @endif
        </section>
    @endif
</main>
</body>
</html>
