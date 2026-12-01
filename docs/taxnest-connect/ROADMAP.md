# TaxNest Connect — approved product roadmap
Commercially independent compliance gateway; reuse existing TaxNest services after repository audit. No changes to live settings or production activation in this phase.

| Phase | Deliverable |
|---|---|
| 1 | Inventory existing authority adapters, tenancy, entitlements, queues and agent; map reusable services |
| 2 | Versioned API, scoped business/environment keys, authorization and persistent idempotency |
| 3 | FBR POS, FBR DI, PRA EIMS adapters; verify authority contracts and authorization |
| 4 | Partner/reseller onboarding, delegated customer authorization, white label |
| 5 | Admin-controlled service entitlements, custom pricing, subscriptions, usage ledger and discounts |
| 6 | Developer portal, OpenAPI, SDK examples, sandbox and test fixtures |
| 7 | Customer monitoring, reconciliation, exports, signed webhooks |
| 8 | Universal Desktop Agent: cloud relay and authenticated local API, durable journal, SDK and bulk import |
| 9 | Security, load, retry and real authority verification |
| 10 | Release review, website listing and controlled commercial rollout |

## Non-negotiable architecture
- Tenant/business/outlet and environment isolation; no shared taxpayer credentials. Store authority secrets encrypted; hash gateway keys, reveal once, scope and revoke.
- Resolve taxpayer and authority routing from authorized server-side configuration, never untrusted caller identifiers alone.
- Durable unique key per tenant, environment, source invoice and authority; payload hash conflict detection; atomic outbox and usage ledger. Unknown upstream outcome requires reconciliation before retry. No fabricated fiscal numbers or QR.
- Separate validation, accepted, pending, confirmed, rejected and unknown states; signed callbacks, bounded retries, redacted logs. Only authoritative confirmation constitutes reported success.
- Configurable charges by customer, partner and service, no duplicate charge on retry. Protect access to historical reporting and legally required continuity on expiry.
- Reuse existing integrations only after source inspection; do not duplicate engines or alter existing ERP behavior. New features off by default.
- No live activation before taxpayer authorization, applicable integrator licensing/arrangements, verified authority contracts and regulatory pricing review. Future SRB/KPRA/BRA via adapters.
- Separate draft PRs and acceptance checks per phase. Test cross-tenant access, revocation, concurrent replay, network timeout after upstream acceptance, recovery, billing and existing ERP regression. Real fiscal response/QR must be verified where applicable before release.

## Initial API design (proposed, not live)
POST /api/connect/v1/invoices — submit with scoped bearer key and Idempotency-Key.
GET /api/connect/v1/invoices/{id} — retrieve authorized status and authority response.
POST /api/connect/v1/invoices/validate — validation only; no fiscal submission.
Request must include stable source invoice identifier, invoice date, authorized service and authority-required invoice data. Exact payload schema and adapters subject to source and official contract verification.

## Current status
Product roadmap approved by owner. Initial source inspection recovered via merged PR #496: LabImsTransport, VendorFiscal and VendorImsFiscalController. Full inventory and runtime implementation remain pending.

## Approved universal IMS flow (revision 2)
Cloud mode: vendor ERP -> Connect Cloud -> existing outbound paired Desktop Agent -> local IMS -> Agent -> Cloud status/webhook -> vendor ERP prints. Local mode: vendor ERP -> authenticated loopback Agent API -> same durable dispatch ownership -> local IMS -> vendor ERP prints; synchronize cloud records and entitlements. Local mode must not race cloud dispatch; offline behavior is disabled until durable ownership and legal rules are verified. No inbound public ports. Existing POS remains unchanged.
Existing LabImsTransport checks company eligibility, active branch, environment, registered POS identity and reviewed device proof, then queues a frozen transaction. VendorFiscal provides scoped hashed tokens and replay handling. These are lab-specific; do not bypass eligibility or widen existing endpoints. Extract shared transport only after regression tests; use PR #496 as reference. See UNIVERSAL-IMS.md.
