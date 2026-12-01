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

## Final release

This draft stages the scope and acceptance ledger. Resolve demonstrated gaps against current main and record tests and acceptance against the exact module head. The module branch is reviewed before it is integrated into the final consolidated release. Its CI does not substitute for fresh combined CI on that release. Keep the source and module PRs open until the approved final squash SHA is deployed and live verification passes for the covered requirements. Keep any partially covered source open until its outstanding work is accepted.
