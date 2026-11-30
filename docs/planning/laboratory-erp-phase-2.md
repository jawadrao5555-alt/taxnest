# Phase 2: Patient registration, test catalogue and billing

Partial runtime draft: verifies the existing Lab reception-to-billing path and fixes stale refund amount checking. Full phase acceptance remains open.

## Scope
Shared patient master, test parameters and catalogue, rates/packages, reception, discounts, full/partial payments, refunds, receipts and day closing.

## Dependencies
Phase 1 accepted interfaces; rebase on current main before implementation.

## Acceptance
- [ ] Implement scope with one shared laboratory core for hospital and standalone organizations.
- [ ] Verify entitlement, role, tenant and branch isolation using fictional fixtures.
- [ ] Verify financial and clinical integrity, failure paths and replay safety where applicable.
- [ ] Run focused and required regression CI; inspect desktop/mobile UI where applicable.
- [ ] Record exact-head evidence and unresolved external prerequisites.
- [ ] Owner review before merge/deploy. No real patient data or production fiscal submissions.

Issue #344 test-first policy remains applicable. Draft tracking PR is not a reviewable release candidate.

## Synthetic acceptance for this slice

- Reception registers a fictional patient and creates a Lab order. The existing approved test rate is copied to the order. A separate billing operator can post the Lab charge, create and finalize its bill, collect one full or two partial payments, and reprint existing receipt references.
- An accounting-authorized operator can issue a refund. The permissible remainder is recalculated from the locked bill row, not from a stale screen/model. A rejected refund leaves the existing payments unchanged.
- The synthetic flow reconciles accounting journals, the cash shift and Day Close, with fiscal reporting OFF. A receptionist cannot issue refunds.
- This slice does not establish safe replay of every money request, does not verify hardware, native timing/concurrency or externally authorized fiscal acceptance, and does not enable Lab IMS. Packaged prices, remaining reception UX scope and final joined acceptance must still be tracked separately.
