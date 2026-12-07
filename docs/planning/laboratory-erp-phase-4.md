# Phase 4: Results, verification and medical report designer

Partial runtime draft. Result entry, independent verification, revisions and PDF reporting are already present in the shared Lab workflow. This branch adds validated generic and age/sex-specific numeric reference ranges plus an internal verified-critical-result notification and acknowledgement slice. Formulas and report designer remain pending.

## Scope
Result entry, validated ranges and formulas, separate verification, critical alerts, amendments, report designer and PDF.

## Dependencies
Phase 3 accepted interfaces; rebase on current main before implementation.

## Acceptance
- [ ] Implement scope with one shared laboratory core for hospital and standalone organizations.
- [ ] Verify entitlement, role, tenant and branch isolation using fictional fixtures.
- [ ] Verify financial and clinical integrity, failure paths and replay safety where applicable.
- [ ] Run focused and required regression CI; inspect desktop/mobile UI where applicable.
- [ ] Record exact-head evidence and unresolved external prerequisites.
- [ ] Owner review before merge/deploy. No real patient data or production fiscal submissions.

Issue #344 test-first policy remains applicable. Draft tracking PR is not a reviewable release candidate.

## Delivered slice: frozen numeric reference ranges

- An authorized catalogue user may configure an inclusive normal low/high range, optional critical limits outside that range and an optional result unit.
- New orders freeze the validated range on each order item. Later catalogue edits cannot rewrite the clinical meaning of an existing result.
- An optional non-overlapping male/female age-band table selects one range using exact date of birth at order time. The selected band and age are frozen without copying the date of birth. Missing or unsupported sex, missing exact birth date and uncovered ages fail closed; approximate reception age is never used to guess a clinical range.
- A configured-range result must be numeric. Exact decimal comparison classifies normal, low, high, critical low or critical high without floating-point rounding. The configured unit and report reference are server-derived rather than trusted from the submitted form.
- Tests without a configured range retain the existing free-text result, unit and reference workflow.
- Company scope, order visibility, branch scope, result-entry permissions, independent verification and amendments continue to use the existing shared Lab controls.
- Verifying a critical result creates one company-scoped internal notification without patient identity in its text. A different authorized verifier must acknowledge the exact latest revision; acknowledgement is idempotent, audited and clears that notification.

This slice does not send an external message, evaluate formulas or provide a report designer. Those remain explicit Phase 4 requirements.
