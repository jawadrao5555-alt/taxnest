<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TaxNest Connect Developer Preview</title>
    <style>
        body{margin:2rem auto;padding:0 1rem;max-width:56rem;font:1rem/1.55 system-ui,sans-serif;color:#172033;background:#fff}
        strong{color:#172033} pre{padding:1rem;background:#eef2f8;overflow:auto;border-radius:.4rem}
        code{overflow-wrap:anywhere} h2{margin-top:2rem}
    </style>
</head>
<body>
<main>
    <h1>TaxNest Connect Developer Preview</h1>
    <p><strong>Sandbox contract preview only.</strong> This page cannot submit invoices, create credentials, or operate an Agent.</p>
    <p>These examples describe the proposed Connect foundation in PR #501, not a production API guarantee.</p>

    <p><a href="{{ route('connect.developer.lab-sandbox') }}">Lab owner sandbox receipt lookup</a>. Sign in through the Health panel and select the original branch.</p>

    @if(config('connect-developer.sandbox_management') === true && app()->environment(['local', 'testing', 'staging']))
    <h2>Sandbox developer workspace</h2><p>Sign in through your own panel and select an active branch.</p>
    <ul>@foreach(['health'=>'Lab','fbrpos'=>'FBR POS','web'=>'Digital Invoicing','pos'=>'PRA POS'] as $panel=>$label)
        <li><a href="{{ route('connect.developer.workspace.'.$panel.'.index') }}">{{ $label }} developer workspace</a></li>
    @endforeach<li><a href="{{ route('connect.developer.workspace.external.signin') }}">External developer sign-in</a></li></ul>
    @endif
    <h2>Check isolated sandbox capabilities</h2>
    <p><code>GET /api/connect/v1/capabilities</code> with the same sandbox bearer. Confirm sandbox authorization, <code>fiscal_dispatch: off</code> and <code>intake_only_ready: true</code>. Use an operator-verified isolated instance; these fields do not prove server identity.</p>

    <h2>Submit a finalized invoice to intake only</h2>
    <p><code>POST /api/connect/v1/invoices</code> with JSON, <code>X-Connect-Mode: intake-only</code>, and a branch-scoped sandbox bearer credential issued by a SaaS administrator. Stop if the server returns a 409 from the intake-only guard.</p>
    <p>Use a stable <code>external_invoice_id</code>. Send the same normalized invoice on retry; a changed payload under the same ID is a conflict.</p>
    <pre>{{ json_encode($examples['invoice'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) }}</pre>

    <p><a href="{{ route('connect.developer.examples.download', 'intake-request') }}">Download fictional intake request JSON</a></p>

    <h2>Retrieve the saved status</h2>
    <p><code>GET /api/connect/v1/invoices/{reference}</code> with the same scope. A 202 response is not a fiscal acknowledgement.</p>
    <pre>{{ json_encode($examples['intake_response'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) }}</pre>
    <p><a href="{{ route('connect.developer.examples.download', 'intake-response') }}">Download fictional intake response JSON</a></p>
    <p>Never fabricate the fiscal number or QR, or print pending invoices as fiscal.</p>
    <h3>Recover a reference after a lost response</h3>
    <p>If capabilities includes <code>external_invoice_recovery_supported: true</code>, send <code>GET /api/connect/v1/invoices/recovery</code> with the same sandbox credential and the original ID in <code>X-Connect-External-Invoice-Id</code>. Do not put the ID in the URL. This only looks up the original result; it does not submit or retry an invoice.</p>
    <p>A recovery result of <code>verification_pending</code> has no fiscal number or QR. Wait for authorized verification; this result does not authorize a new dispatch.</p>
    <p><a href="{{ route('connect.developer.examples.download', 'recovery-pending-response') }}">Download fictional pending recovery response JSON</a></p>
    <p>Not found is not permission to create a new ID or to dispatch through another route. If advised to retry intake, use the original ID and unchanged invoice.</p>

    <h2>Not available in this preview</h2>
    <p><code>X-Connect-Mode: ims-preview</code> with <code>connect-ims-v1</code> checks IMS format without saving or dispatching. The guarded Lab IMS sandbox bridge is separate. A local IMS acknowledgement can include a number and QR before central verification; do not label it centrally reported. Real FBR acceptance, Digital Invoicing, PRA EIMS, Universal Agent Local API, and production onboarding are not verified by this page.</p>
</main>
</body>
</html>
