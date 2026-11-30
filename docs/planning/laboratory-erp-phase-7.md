# Phase 7: FBR IMS and taxation

Draft runtime checkpoint. Authorized Lab sandbox/production acceptance and commercial entitlement are pending.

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

## Implementation checkpoint: controlled IMS activation

SaaS super-admin → Companies → Lab company → Account → **Lab IMS-only onboarding**. Save the internal setup case against an active branch. The setup case alone is inert. Only the SaaS super-admin can use it, outside read-only impersonation. Pair the existing Desktop Agent for the approved Company, review the registered device and exact POS ID in the existing **Reviewed device proofs** screen, and then set **IMS sandbox** or **IMS production** in the Lab branch settings. A separate operator-controlled flag is required in each environment (`LAB_IMS_SANDBOX_ENABLED`, `LAB_IMS_PRODUCTION_ENABLED`); both default OFF. A Lab company can have one current environment; each active branch must have its own matching registration. Setting a branch to OFF blocks new dispatch for that branch and leaves original receipt and acknowledgement records readable. A vendor API credential is not an Agent credential and must not be shared with the POS device.

For commercial setup, IMS API access and Lab ERP subscription are separate. This draft does not create or move any payment, quote, subscription or commercial grant. Full Lab ERP must use the existing platform subscription sale flow; a separately priced IMS-only add-on, verified payment and scoped grant need a commercial activation path without mutating ERP access.

There are two independent sources for the same planned IMS transport:

- **External IMS-only:** the vendor sends its complete finalized invoice, including lines and amounts, not just a tender or payment. After validation, use the FBR POS Desktop Agent dispatch and correlated IMS callback already used by Hospital. After acceptance, return the official fiscal number and applicable QR payload to the vendor. The vendor prints its own invoice. A timeout leaves the same external invoice reference pending verification; a status lookup does not dispatch again.
- **TaxNest Lab ERP:** the internal finalized payment-receipt flow follows the Hospital precedent; the vendor intake endpoint is not involved. Lab patient files and imported history must never trigger fiscal dispatch.

Reviewed reuse points: `HospitalPaymentImsService`, `CollectionFbrSubmission`, `FbrPosIdentity`, `FbrPosAgentClaim`, `FbrService::buildFbrPosPayload`, and the authenticated Desktop Agent callback and submission evidence. Do not use DI, repurpose a Hospital company, use the retail zero PCT fallback, or treat a device response as verified for a different branch. #452 owns the independent vendor intake contract; once entitlement infrastructure from #480 is on main, use a dedicated branch-scoped IMS capability instead of granting full Lab ERP.

The shared dispatch bridge now creates one durable mirror identity for a trusted validated source, freezes the environment/branch/Agent, reuses the FBR POS serializer and callback, and exposes the accepted fiscal number and QR payload only after correlated evidence. An unknown result stays held for verification with the same claim and is not offered for resubmission. The read side reports local IMS acceptance separately from central verification. Read-only status and reprint are not dispatch actions. Do not drop the durable link table or revert the acknowledgement guards while any Lab invoice exists; use the OFF control to stop new work and preserve the links for recovery.

The vendor HTTP link lives in #452. Native Lab ERP billing hookup, commercial activation and actual provider acceptance are separate remaining checkpoints. Required for real QA: an authorized Lab sandbox branch/POS ID and paired Agent, a redacted complete vendor invoice and verified branch tax/service mapping, and the provider’s official number/QR plus evidence of recovering a result under the original identity. Production requires its own POS ID and device proof and explicit owner-controlled configuration. No supplied patient data or authentication secrets belong in repository files or PRs.
