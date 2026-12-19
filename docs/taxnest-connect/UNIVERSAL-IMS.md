# Universal IMS integration — approved design, not runtime implementation

## Cloud route
Vendor submits immutable source invoice through scoped API. Server derives business, branch, terminal, service and environment from grant; validates tax mapping; persists invoice and outbox atomically. Existing outbound agent polls only its authorized queue. Agent durably claims work, submits to IMS, returns authenticated response. Cloud exposes status by reference and signed webhook; vendor prints using confirmed fiscal response.

## Local route
Existing agent exposes authenticated loopback-only endpoint, disabled by default. Per-installation client credential is distinct from cloud and agent credentials; never expose authority secrets. Reject remote hosts, unauthorized origins and unbound terminals. Local and cloud share a single logical invoice identity, persistent journal and exclusive dispatch ownership. Initially require online reservation from cloud before IMS submission; do not enable disconnected fiscal submission until reconciliation and legal requirements are verified. Agent restart resumes journal, not blind transmission. No public inbound port or automatic fallback to another POS ID.

## Pairing
Admin approves taxpayer, branch, terminal, environment, service, device and registered POS ID. Expiring one-use pairing code binds device; rotate/revoke credentials and audit changes. Reuse reviewed device proof. Never route to arbitrary device supplied in invoice.

## State and printing
received -> validated -> queued -> claimed -> submitting -> confirmed/rejected/unknown. Timeout after possible upstream receipt means unknown; reconcile before retransmission. Only verified authority response can set confirmed. Return external invoice ID, gateway reference, authority status, fiscal number and verified QR data where supported. Vendor owns receipt rendering and reprint; reprint never submits again. Pending printing follows applicable authority rules.

## Reuse inventory (main, merged PR 496)
- app/Services/LabImsTransport.php: existing transport uses company lock, active branch, approved environment, registered identity and reviewed device proof; lab-only eligibility and dispatch links.
- app/Services/LabIms/VendorFiscal.php: scoped credential generation, hashing, rotation, revocation and immutable payload digest.
- app/Http/Controllers/Api/Lab/VendorImsFiscalController.php: JSON submit/status controller with request limit and no-store response.
- app/Http/Controllers/AgentController.php and pra-agent/: further inspection required. Do not expose lab endpoints as universal or bypass lab eligibility.

## Implementation gates
1. Extract shared broker seam and preserve existing lab/native behavior with regression tests.
2. Add independently scoped Connect grants, routing, entitlements and invoice records behind disabled flag.
3. Add paired cloud dispatch and signed callbacks, then authenticated local API using same identity and ownership protocol.
4. Test concurrent duplicate submissions across both routes, crash after IMS acceptance, revoked key/device, cross-tenant routing, changed payload, print/reprint, offline behavior and recovery.
5. Verify real sandbox fiscal number and QR with registered POS ID and paired Agent; production only with authorized taxpayer, approved integration route and explicit activation. No fabricated response or automatic production switching.
