# Phase 7: FBR IMS and taxation

Planning only; runtime implementation and tests pending.

## Scope
Category-specific IMS contract and sandbox acceptance, fiscal receipts, retries/reconciliation, tax classification, income tax, advance tax and withholding. No unverified live dispatch.

## Dependencies
Phase 6 accepted interfaces; rebase on current main before implementation.

## Acceptance
- [ ] Implement scope with one shared laboratory core for hospital and standalone organizations.
- [ ] Verify entitlement, role, tenant and branch isolation using fictional fixtures.
- [ ] Verify financial and clinical integrity, failure paths and replay safety where applicable.
- [ ] Run focused and required regression CI; inspect desktop/mobile UI where applicable.
- [ ] Record exact-head evidence and unresolved external prerequisites.
- [ ] Owner review before merge/deploy. No real patient data or production fiscal submissions.

Issue #344 test-first policy remains applicable. Draft tracking PR is not a reviewable release candidate.

## Implementation checkpoint: sandbox setup, not fiscal activation

SaaS super-admin → Companies → Lab company → Account → **Lab IMS-only onboarding**. Record a synthetic sandbox setup case against one active, owned branch. Only the SaaS super-admin can do this outside read-only impersonation. A setup case does not issue a fiscal grant, change an ERP subscription, enable IMS, store credentials, or send history. Existing product and fiscal settings are not modified.

There are two independent sources for the same planned IMS transport:

- **External IMS-only:** the vendor sends its complete finalized invoice, including lines and amounts, not just a tender or payment. After validation, use the FBR POS Desktop Agent dispatch and correlated IMS callback already used by Hospital. After acceptance, return the official fiscal number and applicable QR payload to the vendor. The vendor prints its own invoice. A timeout leaves the same external invoice reference pending verification; a status lookup does not dispatch again.
- **TaxNest Lab ERP:** the internal finalized payment-receipt flow follows the Hospital precedent; the vendor intake endpoint is not involved. Lab patient files and imported history must never trigger fiscal dispatch.

Reviewed reuse points: `HospitalPaymentImsService`, `CollectionFbrSubmission`, `FbrPosIdentity`, `FbrPosAgentClaim`, `FbrService::buildFbrPosPayload`, and the authenticated Desktop Agent callback and submission evidence. Do not use DI, repurpose a Hospital company, use the retail zero PCT fallback, or treat a device response as verified for a different branch. #452 owns the independent vendor intake contract; once entitlement infrastructure from #480 is on main, use a dedicated branch-scoped IMS capability instead of granting full Lab ERP.

The dispatch bridge for either Lab source, acceptance result projection, and enrollment are not implemented in this checkpoint. Keep fiscal OFF and the draft open. Required to verify: an authorized Lab sandbox branch/POS ID and Agent, a redacted complete vendor invoice and branch's verified tax/service fields, and evidence of official number/QR plus original-identity recovery. No supplied patient data or authentication secrets belong in repository files or PRs.
