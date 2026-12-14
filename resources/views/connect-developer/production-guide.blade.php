<details>
    <summary>Connect API v1 · finalized invoice and original recovery</summary>
    <p>Use the key for this company, branch and service only. Keep it on your server. Never put it in a URL,
        browser script, receipt or log. These examples use fictional data. Do not send them to production.</p>
    <p>POST <code>/api/connect/v1/production/{{ $service }}/invoices</code> once after settlement.
        Send <code>Authorization: Bearer &lt;branch key&gt;</code>, <code>Content-Type: application/json</code>,
        <code>Accept: application/json</code> and <code>X-Connect-Mode: production-submit</code>.</p>
    <p>Keep the same external invoice ID and original content across retries. Save the reference.
        A changed payload for the same ID is a conflict. Never switch routes, branch, environment or ID after a timeout.</p>
    <p>Send the fields shown below. Use PKR decimal strings with two places, three places for quantity and
        an ISO timestamp with offset. Line totals must include tax after discounts. Use the reviewed item codes.</p>
    <pre style="white-space:pre-wrap;overflow-wrap:anywhere">
@if($service === 'fbr_di')
{
  "schema_version":"connect-di-v1","external_invoice_id":"EXAMPLE-1",
  "issued_at":"2026-12-01T10:30:00+05:00","currency":"PKR","payment_method":"cash",
  "scenario_id":"SN001",
  "buyer":{"name":"Example Buyer","address":"Example Street","province":"Sindh",
    "registration_type":"Registered","role":"business","tax_id":"A123456"},
  "lines":[{"item_code":"CODE","item_type":"goods","quantity":"1.000",
    "unit_price":"100.00","discount_amount":"0.00","tax_amount":"18.00","line_total":"118.00"}],
  "subtotal":"100.00","discount_amount":"0.00","tax_amount":"18.00",
  "invoice_total":"118.00","received_amount":"118.00"
}
@else
{
  "schema_version":"connect-ims-v1","external_invoice_id":"EXAMPLE-1",
  "issued_at":"2026-12-01T10:30:00+05:00","currency":"PKR","payment_method":"cash",
  "lines":[{"item_code":"SVC","item_type":"service","item_name":"Example service",
    "quantity":"1.000","unit_price":"100.00","discount_amount":"0.00",
    "tax_rate":"16.00","tax_amount":"16.00","line_total":"116.00"}],
  "subtotal":"100.00","discount_amount":"0.00","tax_amount":"16.00",
  "invoice_total":"116.00","received_amount":"116.00"
}
@endif
    </pre>
    <p>After a timeout use GET <code>/api/connect/v1/production/{{ $service }}/invoices/recovery</code>
        with the current scoped bearer and <code>X-Connect-External-Invoice-Id: EXAMPLE-1</code>.
        A pending, unknown, rejected or missing result requires reconciliation. Do not create a replacement invoice.
        Save the accepted <code>fiscal_number</code> and applicable <code>qr_payload</code> with the original invoice.</p>
    @if($service === 'fbr_pos')
        <p>Use only one Lab reporting path. A paired Desktop Agent processes the queue.
            <code>ims_local_accepted</code> confirms the local device only. Check central verification separately.
            To reprint, use GET <code>/api/connect/v1/production/fbr_pos/invoices/receipt</code> with the recovery headers.</p>
    @elseif($service === 'fbr_di')
        <p>Only reviewed standard-rate goods are eligible. The schema uses a classification code.
            Production submissions omit sandbox scenario parameters. Recovery only reads the original response.</p>
    @else
        <p>Use the approved cloud POS and service classification with a settled cash or card payment.</p>
    @endif
</details>
