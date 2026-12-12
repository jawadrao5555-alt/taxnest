# CX-0002: Verified automatic FBR IMS counter handover for PRA POS

Planning only. No runtime, live settings, fiscal submission or deployment is enabled by this change.

## Problem and goal
A paired counter can heartbeat and print while not being the designated FBR IMS queue worker. A local service-discovery badge does not prove the FBR production POS registration, environment, or authority to claim. Operators should not have to change settings each time an approved counter takes over. Preserve the original receipt and never duplicate a fiscal submission.

## Implementation handoff
1. Reuse local metadata discovery in `pra-agent/src/ims-discovery.js`, the existing bridge in `pra-agent/src/pra-ims-bridge.js`, and the queue transaction in `app/Services/PosImsReportingService.php`. Keep PRA and FBR independent and do not change local bill or print behavior. Show separate indicators for TaxNest heartbeat, discovery of a compatible FBR endpoint, approved POS/environment match, eligibility to claim, and callback state.
2. Enable automatic recovery only after explicitly approved, device-scoped enrollment for a primary and eligible standby under the same company, branch, FBR POS ID and environment. Verify that the existing reviewed-device-proof mechanism can cover this route; otherwise add the missing scope without treating WSDL metadata or Agent heartbeat as proof. Pairing and fallback attributes must be bound to the authenticated counter, not a claimed display name. No automatic enrollment of arbitrary online PCs, silent change of fiscal environment, or alternate-route fallback. Default off.
3. Under the existing DB lock, elect at most one eligible device using a bounded lease and fencing generation. Require a fresh heartbeat and a compatible verified FBR endpoint. Preserve current worker while reachable or with an unexpired lease. Fail closed if proof is missing, expired, mismatched, or multiple candidates are ambiguous. Keep old pairing and an audited owner stop/rollback switch.
4. Only eligible undispatched records may be claimed by the new worker. Preserve source sale identity and frozen payload/POS/environment. Validate the transport binding safely without cloning the invoice. If a claim existed, a callback may still be in flight: route original claimed/uncertain records to same-register reconciliation, never automatically redrive them. Keep the existing saved-result callback replay behavior. Never reissue because a QR was missing or a printer completed first.
5. Persist fiscal number and QR only after valid original acknowledgement. For a receipt printed before acknowledgement, distinguish pending on the original from a later read-only fiscal receipt/reprint; no second fiscal submission. Physical print is separate acceptance.

## Release acceptance
- Test old primary offline, exactly one approved standby and two concurrent candidates on native MariaDB; exactly one claim/dispatch for an eligible unclaimed bill.
- Deny wrong tenant/branch/POS/environment, no proof, stale proof, non-FBR listener, dry-run and tampered or expired pairing. Preserve old counter behavior when feature is off. Never dispatch during discovery.
- Test a slow callback after failover, callback replay after restart, network timeout and ambiguous original outcome, receipt printed before callback, QR after valid acceptance, rollback and no automatic backfill.
- Validate modern Windows and installed Windows x86 against their own published approved release after owner approval; GitHub exact-head CI first and no separate QA provisioning. No production data, executable or update-feed release as part of this planning PR.
