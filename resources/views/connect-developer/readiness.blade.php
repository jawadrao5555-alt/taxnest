<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Connect Lab Sandbox Intake</title>
</head>
<body>
<main>
    <h1>Connect Lab Sandbox Intake</h1>
    <p>Active branch: {{ $branchName }}</p>
    @if ($credentialActive)
        <p>Sandbox API credential active for this branch.</p>
        @if ($intakeOnlyReady)
            <p>Fiscal dispatch is OFF. Confirm the authenticated capabilities response before sending an intake-only request.</p>
        @else
            <p>Intake-only demo unavailable: fiscal dispatch is not confirmed OFF. Do not send a demo invoice.</p>
        @endif
    @else
        <p>Sandbox intake not configured for this branch. Contact your TaxNest administrator.</p>
    @endif
    <p>The intake readiness check does not issue credentials or submit invoices. An active credential does not prove Agent pairing, tax mapping, provider availability, or real FBR acceptance.</p>
    @if (\App\Services\TaxNestConnect\LabSandboxEnrollment::available() && Route::has('connect.lab-setup.index'))
        <p><a href="{{ route('connect.lab-setup.index') }}">Review the branch's sandbox setup device</a></p>
    @endif
</main>
</body>
</html>
