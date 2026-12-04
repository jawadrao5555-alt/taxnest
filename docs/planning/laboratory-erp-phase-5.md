# Phase 5: Panels, collection centres and inventory

Partial runtime draft covering shared Lab and Hospital test panels, collection-centre setup and order intake. Corporate referral contracts, reference-lab routing and inventory remain open.

## Scope
Doctors, lawful referral records, corporate panels, reference labs, collection centres, batch/expiry inventory, purchases and consumption.

## Dependencies
Phase 4 accepted interfaces; rebase on current main before implementation.

## Acceptance
- [ ] Implement scope with one shared laboratory core for hospital and standalone organizations.
- [ ] Verify entitlement, role, tenant and branch isolation using fictional fixtures.
- [ ] Verify financial and clinical integrity, failure paths and replay safety where applicable.
- [ ] Run focused and required regression CI; inspect desktop/mobile UI where applicable.
- [ ] Record exact-head evidence and unresolved external prerequisites.
- [ ] Owner review before merge/deploy. No real patient data or production fiscal submissions.

Issue #344 test-first policy remains applicable. Draft tracking PR is not a reviewable release candidate.

## Delivered slice: reusable test panels

- Open **Lab → Test Catalogue → Test panels** with the existing catalogue-management capability. Use active catalogue tests to create or edit a company-scoped panel. Panels do not grant a subscription or change price rules.
- In **New laboratory order**, choose a panel, standalone tests, or both. A repeated test appears once. The current individual catalogue rates apply, without a panel discount. Each test retains its own specimen and result workflow.
- New orders freeze the panel code and label and each test’s name, price and costing inputs. A repeat with the same request key and submitted selection returns the original visible order even if the catalogue or panel has since changed. A changed selection with that key is rejected. Inactive or foreign tests cannot produce partial orders or charges.
- No changes to fiscal routing, vendor credentials or historical data migration are included.

No corporate pricing agreement, dedicated bundle tariff or discount is implied by this slice. External collection, referral and inventory remain separately open.

## Delivered slice for collection centres

- In **Lab → Test Catalogue → Collection centres**, catalogue staff can create or edit a site code and name. Where branches are configured, the site belongs to an authorised active branch. A standalone Lab without branches can still configure a site.
- In **New laboratory order**, an active collection centre is optional. The selected centre must match the posting branch. Visit-linked orders use the visit branch. The saved order keeps the original centre code and name when the centre is renamed or disabled. A repeated request returns the original visible order.
- Current verification covers an order with and without a branch, catalogue permissions, tenant isolation, branch assignment, inactive centres, unchanged price and historical orders. External collection routing, courier handoffs and reference-lab integrations remain open.
