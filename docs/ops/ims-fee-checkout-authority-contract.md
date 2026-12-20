# #668 checkout authority and activation gate

## Single-outlet authorization

A company admin can select the verified production POS under Tax Integrations → FBR POS · IMS. A direct Super Admin can use the company selector on the fee review page. Both controls share the same authorization checks, registration review and preference. Super Admin evidence review stays separate. First verify the exact taxpayer, outlet, confirmed production POS and authority evidence. Obtain authorization for the prospective change. Recording the finding alone does not opt a company in. An empty activation table changes no fees.

Activation is bound to the finding, binding, company, outlet and production POS. Removal is audited and remains available after a route change. Revocation, expiry or replacement makes the old grant ineffective. A replacement requires a fresh explicit activation. Keep the deployment-wide flag off for a scoped rollout. If independently enabled, the global flag still applies after removal of a scoped grant.

Only cloud-finalized eligible new retail sales are covered. Offline and Local Core settlement, previously collected amounts, returns, edits and existing receipts keep their original rules. Local fiscal transport alone cannot identify the settlement path.

## Prospective online checkout

This applies only to new sales finalized in the cloud. A local IMS transport can forward a fiscal request for a cloud sale. Its presence cannot establish whether an outlet settles online or offline. Confirm the settlement path separately before any rollout.

If a reviewed zero payment loses its response, keep the same payment key and retry online. The open checkout must not convert that attempt into an offline sale when connectivity changes. The server returns the stored invoice on replay without another IMS capture.

For ordinary counter sales the same browser profile retains only a pending attempt UUID under the company, active outlet and counter. On restart the counter checks for the matching saved zero-fee receipt before taking another payment. Confirm the invoice number and amount before unlocking. A lookup failure means stop and reconcile with a supervisor using the displayed reference. Do not clear browser data, change counters or charge again as a workaround. Storage loss or a different browser/device requires independent reconciliation. No cart or tender payload is stored by this guard.

POS_IMS_REVIEWED_ONLINE_FEE defaults to false. Only a new, eligible online final sale can consume a reviewed retail fee finding. Unknown keeps the existing amount. A default outlet requires zero saved branch rows including inactive and archived rows. Its registration hash includes the explicit company_default discriminator. Evidence key 0 is reserved for this scope only. No Branch row is created and the invoice branch remains null. All branches is a reporting context and cannot authorize a waiver.

The sale transaction records reviewed fact and binding IDs, registration and connection hashes, production POS ID, UTC decision instant, invoice identity, original total and fee. Both thermal receipts use the saved amount. A changed registration requires reconciliation before IMS capture. Existing offline packets, existing invoices, promotion and refund amounts retain their previous paths. An unconfirmed online payment with a reviewed zero needs an online retry with its original key.

Keep activation off until authorized review. No entitlement, pricing plan or branch allowance changes.

## Previous baseline

- Online PRA/restaurant checkout can stamp a server-resolved outlet with `BranchContextService::stampBranchId()`. This is not an independently reviewed production POS registration. The ordinary `PosTerminal` has no such binding; the standalone `FbrPosTerminal` outlet is a different path and does not prove PRA-to-IMS registration.
- `AgentCoreScopeLeaseService` verifies signed user, device, tenant, branch and event-chain identity. `AgentCoreSaleProjector` uses that trusted branch through `agent_core_sale_branch_id`. Neither signs the verified production POS registration, fee evidence version, effective window or original fee decision. Never substitute `offline_branch_id` or current profile for a missing signed fact.
- `PosImsReportingService::capture` obtains POS ID from today's company profile after finalization. `PosFiscalSnapshot` preserves seller and amounts but does not freeze the branch/registration relationship at checkout. `PosSaleReplay` retains sale UUID, branch and payload hash; it cannot retroactively attest missing policy facts.

## Minimum authority for a new decision

1. Use the server-verified checkout outlet and current confirmed route, and establish an independently reviewed taxpayer/outlet/POS registration binding with source evidence. Store only internal binding/decision IDs or hashes in unrelated logs and diagnostics. A fiscal number, QR, transport health, branch name, or manually selected installer mode is not proof.
2. Derive one deterministic policy decision from exact binding, invoice class and an authoritative UTC effective instant, with separately reviewed fact IDs and explicit Unknown. Save the decision, original amount, immutable fiscal POS identity and effective instant in the same transaction as the original finalized sale. Signed evidence must bind tenant, outlet, route/registration, original sale UUID, amount, facts/revision, mode and capture time; an unsigned lookup result must never grant zero.
3. Server may preview current proof only for its authenticated authorized online outlet. That is advisory, not an approved charge or a historical lookup. Neither checkout nor a receipt/recovery job may apply the preview to a different sale identity, outlet, POS registration or fiscal mode.
4. For future offline support, extend the existing scoped signed lease and payload with the frozen policy/registration binding, reason, version and expiry; validate at issuance, finalization and sync. Expired/unverifiable new offline checkout needs a reviewed resolution path, not a silent waiver or backfill. Verify this across both Windows builds including replacement PC; older finalized payloads keep original amounts without a new registration inference. Dual obligations keep one applicable fee, not two.

## Evidence to clear the gate

- Independent evidence for each real rollout taxpayer/outlet/production POS binding and for each claim of Tier-1 applicability or nonapplicability; retain reviewed reference, evidence digest, exact branch and registration, source/authority, effective interval and reviewer. Do not classify a customer from identifiers or names alone. A positive or negative Income Tax finding does not determine the fee finding.
- Owner-approved exact online checkout and offline cutover decision, then tests of wrong tenant/outlet/registration, dual obligation, mixed outlets, revoked boundaries, delayed upload, two-client replay, signed-field tampering and new offline expiry. Validate both regular/restaurant finalization and legacy edit/local-to-PRA paths without amount rewrite; downstream receipt/PDF and reporting must consume only the saved decision. Keep standalone, DI and no-FBR/PRA-only flows independent.
- Existing line fee, totals, ACK/QR and reporting remain unchanged before an approved activation. Separate synthetic evidence from authorized real live proof. No second invoice and no customer data in test fixtures.
