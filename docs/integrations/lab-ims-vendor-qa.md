# Lab IMS vendor API: synthetic intake only

This draft implements vendor authentication, receipt intake, deduplication and status lookup. It does **not** create ERP bills, send invoices to FBR, or return a fiscal acceptance. `received_unverified` means TaxNest saved a test payload, not that IMS accepted it. Do not send real invoices, patient details, credentials in a URL, or use this path in production.

## Isolated setup

1. On a fresh private HTTPS Laravel `staging` environment with synthetic data, seed an approved, active internal test company and active test branch.
2. In staging set `LAB_IMS_VENDOR_SYNTHETIC_INTAKE_ENABLED=true` and `LAB_IMS_VENDOR_SYNTHETIC_COMPANIES` to the comma-separated IDs of the approved fictional companies. Refresh Laravel's cached configuration. The gate is off by default and cannot be enabled in the production environment.
3. A signed-in SaaS super administrator with the admin panel's two-step/CSRF checks calls the staging admin POST `/admin/companies/{company}/branches/{branch}/lab-ims-vendor-credential/issue`. Use the returned token once to set up the vendor sandbox via a secure channel. Do not save screenshots or response logs containing the token. No email, shared POS API access, or Lab ERP subscription is granted. Replacing `issue` with `rotate` immediately replaces the current token, or `revoke` to invalidate it. Rotation does not reset receipt identity. These actions are recorded by branch, actor and token generation without the token.
4. Vendor sends `Authorization: Bearer <QA token>`, `Content-Type: application/json` and `Accept: application/json`.

## Synthetic receipt

POST `/api/lab-ims/vendor/v1/invoices`:

```json
{
  "external_invoice_id": "QA-LAB-001",
  "issued_at": "2026-11-30T18:30:00+05:00",
  "currency": "PKR",
  "lines": [
    {
      "service_code": "QA-SERVICE-A",
      "quantity": "1.000",
      "unit_price": "150.00",
      "discount_amount": "10.00",
      "tax_amount": "2.00",
      "line_total": "142.00"
    }
  ],
  "subtotal": "150.00",
  "discount_amount": "10.00",
  "tax_amount": "2.00",
  "invoice_total": "142.00",
  "received_amount": "100.00",
  "payment_method": "cash"
}
```

Post only finalized invoices. Use a stable non-sensitive external identifier, issued time with numeric offset, PKR, quantities with three decimal places, and money strings with two decimals. Line subtotal is quantity × unit price rounded half up to paisa; discount subtracts and tax adds to the line subtotal. The invoice subtotal, discount, tax and total must reconcile to the lines. Keep received amount separate and no greater than the invoiced total. The draft also records the payment method (cash, card or cheque); it never fills a missing value with cash. The synthetic codes and amount fields here are not an official FBR payload, tax classification, or confirmation of the reporting event. Do not send test results, patient identifiers, or clinical data.

Example saved response (201; repeat is 200):

```json
{
  "reference": "55dc885d-e8b9-489c-84a3-641b88229c31",
  "status": "received_unverified",
  "fiscal_number": null,
  "qr_payload": null,
  "acknowledgement": null
}
```

GET `/api/lab-ims/vendor/v1/invoices/{reference}` with the same scope reads status. If the original reply was lost, resend the identical POST with the same external invoice ID to get the original reference. A changed payload for that ID returns 409; never generate a new ID to recover a timeout. An unknown, expired-by-rotation or revoked credential returns 401; out-of-scope lookup returns 404; unsupported fields or invalid values return 422; rate limiting returns 429. A sibling branch cannot read another branch's receipt even under the same company.

The external integration accepts the vendor’s complete finalized invoice including lines and financial totals; it is not a payment-only upload. The existing Hospital transport is a design reference, not a source of laboratory tax or installment rules. Native Lab ERP billing is a separate entry point. In the future both flows must share verified Agent dispatch and acknowledgement reconciliation. Only a valid accepted IMS response can populate `fiscal_number` and the applicable `qr_payload`; pending or unknown statuses must never include printable fiscal data. The vendor may print that accepted QR on its own receipt. TaxNest does not initiate vendor printing.

## Local translation check

The draft mapper provides only the monetary attributes for the existing FBR POS payload builder. It saves no fiscal transaction, sends no request and cannot grant access to an IMS device. A future dispatcher must verify and freeze the enrolled POS identity and a server-approved, branch-scoped mapping for each line. Missing, all-zero or malformed PCT codes, unspecified rates and mismatched vendor tax fail translation; amounts are never retaxed. The mapper accepts positive, fully settled invoices only. Partial receipts are retained in intake but cannot be translated until the Lab reporting event is confirmed. The draft test uses fictional PCT codes and verifies the final IMS amount through the existing FBR serializer without dispatch.

## Deferred before real use

- Written lab/branch applicability, authorized enrolled test POS ID and sandbox access for the correct fiscal deployment pattern; approved examples for service classification, tax, invoice and partial-payment reporting, acknowledgement, and authoritative timeout lookup.
- Reuse the Hospital IMS transport only after it is verified applicable. The verified adapter must check the separately controlled onboarding gate (#450) and its durable external identity/status contract; it must not dispatch this synthetic intake stream.
- PathCare-specific adapter requires authorized vendor interface specifications and samples. Sandbox evidence must show genuine acceptance, acknowledgement/fiscal number (and QR if applicable), and authoritative timeout reconciliation without duplicate dispatch. No live activation before owner approval.


## Fiscal route contract (combined #450 + #452 candidate)

The isolated QA endpoint above remains synthetic forever; its receipts are **not** queued or backfilled. The separate fiscal routes below require the shared Lab IMS broker, reviewed and authorized branch/POS device identity, appropriate environment-specific #450 gates, vendor-specific environment opt-in, and a server-owned service map for the exact company/branch/environment. Both vendor switches default OFF: `LAB_IMS_VENDOR_FISCAL_SANDBOX_ENABLED` and `LAB_IMS_VENDOR_FISCAL_PRODUCTION_ENABLED`. The trusted deployment configuration `LAB_IMS_VENDOR_FISCAL_SERVICE_MAPS` stores JSON indexed by environment, company ID, branch ID, and service code; each service has `pct`, `rate`, and `name`. Only deploy currency and classification already verified for the exact Lab setup. A production credential cannot be inferred from sandbox. Do not enable either against a live service as part of software testing.

- Authorized SaaS super-admin: POST `/admin/companies/{company}/branches/{branch}/lab-ims-fiscal/{environment}/vendor-credential/{issue|rotate|revoke}`, with the admin panel's authenticated session and CSRF. Use the returned environment-bound token only in the approved environment. Revocation is possible even after dispatch is switched OFF.
- Vendor: POST the **complete finalized invoice** shape above to `/api/lab-ims/fiscal/v1/invoices`. The token determines the company, branch and environment; none can be selected in the vendor payload. An initial durable queue record is 202, not fiscal acceptance. A same-payload retry returns the original reference; a changed payload for that ID returns 409.
- Vendor: GET `/api/lab-ims/fiscal/v1/invoices/{reference}` within the same token scope. Pending, uncertain or unmatched evidence returns no fiscal number or QR. Only the existing Agent's durable matching acceptance may return `ims_local_accepted`, a fiscal number and the applicable QR payload, with central verification reported separately. The vendor prints the QR on its own receipt.
- If the vendor switch is OFF, creation is blocked, but previously recorded status remains readable until revoke. Use the shared Lab branch OFF control to stop all further Lab Agent dispatch from that branch. Outstanding uncertain attempts must be reconciled rather than replayed through a different environment.
- The fiscal candidate is no substitute for a Lab-enrolled POS ID, Lab-specific tax/buyer/event confirmation, and real sandbox acceptance including timeout recovery. No vendor can use production until owner authorization; no vendor should report synthetic fixture tax codes as real.
