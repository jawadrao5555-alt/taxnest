# Prepare Distribution, Switch and Enterprise Monitor workstream

## Source snapshot

Baseline main: `81023d1eadda8d31a06d0c0a026e50659d8dea9a`. These are the source heads audited for this workstream. Recheck each before final integration.

- [#485](https://github.com/jawadrao5555-alt/taxnest/pull/485) at `f7ccccb88a97d7fc51cf11145f04cb61946f7dbf`
- [#481](https://github.com/jawadrao5555-alt/taxnest/pull/481) at `8eadf05bcdbdf52c3a2d9115ffa7677a6ced743d`
- [#314](https://github.com/jawadrao5555-alt/taxnest/pull/314) at `7942b795fb16328085c2ba2e3dbe1bb6c40ac070`

## Work and acceptance

| Source | Remaining verification or implementation |
| --- | --- |
| #485, #314 | Map approved Distribution, Switch and shared ERP outcomes across releases. Compare the existing warehouse ledger and migration preview with actual required workflows before extending them. |
| #485 | Prove native Distribution order/stock/recovery and migration import or cutover with transactional rollback, scoped authorization and reconciliation. Preserve prior preview-only semantics until import is independently approved. |
| #481 | Use the existing scoped financial projection as the Monitor baseline. Add only authorized connectors and verify exact totals, duplicate events, coverage and freshness per tenant. |

## Verification on the #511 baseline

The module was reconciled with main at `2bcf74ba5a964359b522b6d8ecadcc0c2b85278d`. Local PHP 8.4.28 passed 53 tests and 463 assertions with network egress blocked. The checks exercised Monitor projection and CLI access, Distribution stock movements and transfers, CSV preview, and the owner-only Lab staging rehearsal.

The Monitor command returned one fresh and one unknown installation. It reported a fresh subtotal of 82,500 paisa and withheld the group total because coverage was partial.

| Workstream | Remaining release evidence |
| --- | --- |
| Enterprise 360 Monitor | Verify native owner grants, link and revocation, and reconciled totals from authorized installations. Then verify the scoped owner dashboard, stale and missing data, and duplicate fiscal evidence in the real workflow. |
| Distribution | Prove a complete purchase-to-order-to-day-close flow, concurrent reservations, partial and failed deliveries, and recovery on MariaDB. Fiscal acceptance needs the applicable tax rules and authorized Sandbox evidence. |
| TaxNest Switch | Obtain an authorized source extract, vendor schema, clinically reviewed field mapping and independently calculated totals. Prove native import, final-delta reconciliation and restore before an approved cutover. The current Lab workflow is a staging rehearsal. |

## Native PRA Monitor rehearsal

The existing Monitor preview command can now project the saved Z-report total for a branchless PRA POS installation. Use a synthetic local or testing database with an active company owner's user ID and a closed business date.

```sh
php artisan enterprise360:preview-monitor --owner-id=42 --date=2026-11-12
```

The owner lookup uses the native company membership. The adapter reads the saved, already netted Z-report total as exact paisa and passes it to the existing Monitor projection. A missing close or unresolved branch scope remains unknown. A saved zero remains a known amount. The fixture snapshot time is the time the saved close is read. The reported coverage applies to this Z-report stream. The ordinary no-option command continues to use its two-installation fixture.

Owner linking and revocation, branch close reconciliation, and native FBR POS, DI, and ERP adapters require their own implementation and acceptance. Verify the saved Z-report against an authorized installation's original close before accepting the PRA slice for field use. Wider Distribution order and recovery and Switch native import and cutover remain governed by the scope and evidence above.

## Final release

This draft stages the scope and acceptance ledger. Resolve demonstrated gaps against current main and record tests and acceptance against the exact module head. The module branch is reviewed before it is integrated into the final consolidated release. Its CI does not substitute for fresh combined CI on that release. Keep the source and module PRs open until the approved final squash SHA is deployed and live verification passes for the covered requirements. Keep any partially covered source open until its outstanding work is accepted.
