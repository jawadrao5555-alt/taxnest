# Historical TaxNest Connect developer preview

The current sandbox workspace is available at `/connect/developer/workspace/{panel}`. External developers use `/connect/developer/external` after branch-owner invitation and Super Admin review. The deployment setting is `TAXNEST_CONNECT_DEVELOPER_SANDBOX_MANAGEMENT` and defaults to false. Only local, testing and staging runtimes can use it. The preview below remains separate.

Contract source: draft [#501](https://github.com/jawadrao5555-alt/taxnest/pull/501), inspected commit `d67601cec2aa8b25e0573eefe4769d48ecc9cd56`. This preview is intentionally independent of the draft implementation: no route below is promised on main or in production. It is not an entitlement, credential UI, live API console, or accepted fiscal evidence. Reconcile the guide and tests against the implementation head before external onboarding.

## Local developer screen

In a disposable local or testing environment, set `connect-developer.preview` to true in local configuration and sign in to the existing site, then open `/connect/developer`. The switch is off by default and the screen returns 404 in production even if the setting is on. The screen has no invoice database access, API submissions, or credential entry. [Synthetic request and response](../../resources/connect-developer/examples.json).

### Lab branch intake readiness

In the same enabled local/test preview, sign in through the **existing Lab panel** as a non-impersonated Lab owner and choose an active branch, then open `/connect/developer/lab-sandbox`. This read-only page uses existing Health access and active-branch rules. It checks whether that company and branch have an active `sandbox/fbr_pos` credential under the #501 gate and schema. It does not return a key, create one, expose invoice data, or infer Agent readiness. If #501 is absent, disabled, or the existing SaaS-admin-owned grant is missing/revoked, the result is not configured. The screen makes no fiscal calls and is hard-disabled outside local/testing.

External developer/team roles, non-Lab pilot access, approved onboarding and any production UI require an explicitly approved, shared Connect entitlement contract. The readiness screen does not grant access to the Lab ERP or widen any existing policy.

## Sandbox contract described by the draft

| Operation | Contract |
| --- | --- |
| Preflight | `GET /api/connect/v1/capabilities`, same sandbox bearer. Require `sandbox_authorized: true`, `environment: sandbox`, `service: fbr_pos`, `production_supported: false`, `intake_only_supported: true`, `intake_only_ready: true`, and `fiscal_dispatch: off`. Use an operator-verified isolated destination; these fields do not prove server identity. |
| Intake only | `POST /api/connect/v1/invoices` with `X-Connect-Mode: intake-only`, sandbox bearer and JSON. `202` returns a saved reference. Stop if POST returns `409` because fiscal dispatch is not OFF. |
| IMS preview | With the same POST and `X-Connect-Mode: ims-preview`, send `connect-ims-v1`. `200 plan_compatible` checks shape only and creates no invoice or dispatch. It does not prove tax mapping or provider acceptance. |
| Lookup | `GET /api/connect/v1/invoices/{reference}`, same credential scope; `200` returns the saved status. A reference in another scope is not visible. |
| Lost response | If capabilities returns `external_invoice_recovery_supported: true`, use `GET /api/connect/v1/invoices/recovery` and the original `X-Connect-External-Invoice-Id` header with the same sandbox bearer. The 200 representation matches reference lookup; absent and out-of-scope invoices are indistinguishable (404). This request does not write or dispatch. Keep identifiers and credentials out of request logs. |
| Credentials | Existing SaaS admin issue/rotate/revoke flow creates credentials scoped to company, branch, sandbox and `fbr_pos`. Do not embed them in apps, browser bundles or logs. |
| Retry | Preserve the original external invoice ID and unchanged normalized data. Same identity and data reuse the reference. Changed payload on the same identity returns `409`. |

Capabilities list `legacy-service-v1`, `connect-generic-v1`, and `connect-ims-v1`. The linked JSON example is legacy service intake (no `schema_version`). The versioned goods/services schemas may currently be saved only in intake-only mode. See [the independent demo](https://github.com/jawadrao5555-alt/taxnest/pull/503), which verifies an existing synthetic reference after preflight before writing.

Use `Accept: application/json`. Submit only documented fields: original invoice ID, ISO timestamp with offset, PKR, invoice lines, subtotal, discount, tax, invoice total, received amount, and payment method (cash, card, cheque). Use two-decimal strings for money and three-decimal strings for quantities, no floats. The draft checks every line and document total, allows 1–100 lines, and rejects POST bodies above 32 KiB. The synthetic example is not a tax mapping or a valid fiscal dispatch profile.

Typical errors: `401` for an unusable grant, `404` for disabled feature or invisible reference, `409` for identity conflict or an unmet pilot prerequisite, `413` for oversized body, `415` for non-JSON POST, `422` for invalid fields or totals and `429` for throttling. Treat transient errors or uncertain responses as a status-recovery case, not permission to reissue the invoice under another ID.

## Intake is not acceptance

Unbridged intake returns `received` with null fiscal number/QR, `reported: false`, and unknown central verification. Reviewed Lab and external settled-sale sandbox profiles use the existing Agent transport and the approved branch mapping. Local IMS acknowledgement and central verification are distinct. `ims_local_accepted` can return a number and QR while `central_verification` is `unknown` and `reported` is false. Label that as local evidence, not central reporting or a commercial usage event. Use only the saved accepted fiscal reference and the returned QR payload for the same invoice; a 202, queued status, or unknown result does not prove fiscal acceptance. Reprinting must not submit again.

Still to verify before external release: enabled-route, credential-lifecycle and tenant-isolation integration suites; real authorized Lab sandbox acknowledgement and exact receipt QR; provider-specific recovery; stable public contract, DI/PRA, external printing and production onboarding. Do not publish credentials or provider payloads in this guide.

### Lab IMS pilot shutdown

Turning off the Connect fiscal pilot stops new Connect enqueues and pauses unclaimed Connect Agent work without stopping the separate Lab IMS queue. The global Connect switch also pauses unclaimed Connect work. A valid current grant can still read the scoped original of an attempted fiscal submission. Ordinary intake records remain unavailable while Connect is off. Neither switch recalls a claim already handed to the Agent. For an attempted invoice, reconcile its original reference; do not resend it. To stop new claims for the whole Lab sandbox branch, also disable its Lab IMS route. Before re-enabling the pilot, review unclaimed queued work: those same saved invoices may become eligible again, not new copies.

### Reviewed Lab IMS sandbox submission

On the explicitly authorized Lab pilot branch only, POST a finalized, positive, fully settled `connect-ims-v1` invoice without the preview or intake-only mode. Use the approved service code and declared rate per line; vendor PCT is optional and must match the approved branch mapping if supplied. The existing Lab IMS plan uses the approved service labels and fiscal PCT, and the paired Desktop Agent sends the frozen original invoice. Goods and unmapped services cannot dispatch on this Lab pilot. Other tenants are not enabled by the schema change.

Do not use an invoice ID previously saved in intake-only mode. Keep the first dispatch reference and use the read-only recovery lookup on timeout; even a fiscal number from a paired local acknowledgement is not independent central verification. Do not use production credentials or treat a synthetic result as FBR acceptance.

### Reviewed external walk-in sale in sandbox

A separate branch profile supports third-party, fully settled walk-in sales for standalone FBR POS companies. School fees, Hospital payments, partial receipts and other fiscal events remain outside this profile. No production route is enabled. Obtain independent approval for the fiscal event, fields, anonymous buyer treatment and each item classification. Configure only the authorized company and branch in `TAXNEST_CONNECT_IMS_SALE_PROFILES` (a JSON object keyed by company ID, then branch ID). Its default is empty.

Each profile contains `event` equal to `settled_walk_in_sale`, `approval_reference`, the integer `reviewed_device_proof_id` of the current approved sandbox device, the exact string `pos_id` and `device_uid`, and an `items` object keyed by external item code. Each item has a `type` of `goods` or `service`, a reviewed `name`, a non-placeholder eight-digit `pct` and a decimal-string `rate`. The server checks the active branch binding and independently reviewed proof. An existing Lab authorization cannot enable this route.

Use `GET /api/connect/v1/capabilities` with the current grant. When `ims_submission_supported` is true, send the original `connect-ims-v1` invoice with `X-Connect-Mode: ims-submit`, the scoped `X-Connect-Company-Id`, and `X-Connect-Device-Uid` equal to the enrolled device. The server chooses the destination from the trusted branch profile. If an acknowledgement is unclear, recover using the original external invoice ID. The paired Local API sends both identity headers on recovery so the server verifies the originally dispatched device. A paused or changed profile stops new claims. It does not authorize a replacement submission.

### Authorized Lab sandbox preflight

The Cloud API and Lab IMS pilot default OFF. In an isolated sandbox instance, the operator can explicitly set `TAXNEST_CONNECT_SANDBOX_ENABLED=true` for sandbox intake. Keep `TAXNEST_CONNECT_LAB_IMS_SANDBOX_PILOT=false` until a Lab sandbox POS ID, exact reviewed paired device, enabled Lab sandbox route and approved service classification/rate are all verified. The company/branch/service map comes from `TAXNEST_CONNECT_LAB_SERVICE_MAPS` as a JSON object keyed by company ID, branch ID, then service code; each entry has string fields `pct`, `rate` and `name`. Missing or malformed JSON leaves no approved map. The existing independent Lab vendor fiscal route must remain off for this pilot scope. These controls do not add production access.

Windows CI currently provides native build evidence, not a downloadable installer. Use a privately built exact-SHA installer in a clean Windows QA instance. Verify the Agent is paired to the sandbox Lab branch before any invoice; the standard School/Hospital/retail pairing path is not documented as Lab onboarding. Do not change an ERP company's product to force pairing.

### Desktop Local API intake rehearsal

In the isolated QA setup only, the existing Agent pairing must point to `http://127.0.0.1:<port>/api/agent`. The optional Local API binds only to numeric loopback and requires a separate local bearer, not the native Agent pairing credential. An additional sandbox-scoped Connect bearer is required to relay invoices to the fixed loopback Cloud API. Both listeners and relay are opt-in; keep fiscal dispatch OFF. Set `TAXNEST_CONNECT_LOCAL_API_ENABLED=1`, `TAXNEST_CONNECT_LOCAL_API_PORT`, and the private `TAXNEST_CONNECT_LOCAL_API_TOKEN`. For relay also set `TAXNEST_CONNECT_LOCAL_SANDBOX_INTAKE_ENABLED=1` and the separate private `TAXNEST_CONNECT_LOCAL_SANDBOX_TOKEN`; use only ephemeral QA credentials. The native client can POST `/connect/local/v1/invoices` or GET `/connect/local/v1/invoices/recovery` with the original `X-Connect-External-Invoice-Id` header. After an unclear response, check recovery before replaying the unchanged invoice. This rehearsal cannot print, dispatch fiscally, use a remote Cloud destination, or issue a production credential.

For an existing reviewed QA Lab, the protected **SaaS Admin → TaxNest Connect** branch view identifies the first missing step without showing a POS ID, device identifier, credential or service map. An Agent key or a successful check is not fiscal approval. Fresh Lab ERP pairing still requires both a Health-session enrollment path and a corresponding Desktop Agent first-run entry; do not bypass either by changing the company product or reusing another company's key. First verify that a blank QA installation can register and heartbeat with reporting OFF. Review the enrolled sandbox device and POS ID separately before any branch activation.

The internal Lab setup rehearsal uses a one-time, short-lived confirmation tied to the Health owner, active branch and device identifier. Its separate temporary credential proves only a sandbox setup heartbeat with reporting OFF. It is not an Agent dispatch key, vendor API credential or physical-device approval. No public pairing or heartbeat endpoint uses this rehearsal yet; the Desktop entry and independently reviewed fiscal-device registration remain separate work.

The internal native DI planner reconciles a stored, unbound sandbox original against the company's approved branch item map and the native schedule and tax calculations. The initial planner covers standard-rate goods without discounts; unsupported types remain blocked. It does not write a draft, reserve an invoice number or quota, move stock, or send to FBR.
