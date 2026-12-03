# Prepare Admin ERP and federal add-on pricing acceptance

## Scope and starting evidence

#476 carries work from both pricing sources. Reconcile current main with the source requirements. Company ID migration, broad lifecycle and historical proof reconciliation are distinct workstreams.

This draft starts acceptance on main `81023d1eadda8d31a06d0c0a026e50659d8dea9a`. Add only demonstrated residual changes after comparing actual behavior on main against the source contract. No production action or external fiscal request is authorized by this draft.

## Source refs

- [#467](https://github.com/jawadrao5555-alt/taxnest/pull/467) at `dd409d3a05c78d6dca37be45333736d0753fbdc6`
- [#469](https://github.com/jawadrao5555-alt/taxnest/pull/469) at `3486f443f1eab3f25aa5979225c4f2ae3a5299f5`

## Acceptance

| Workflow | Source | Evidence needed |
| --- | --- | --- |
| PRA add-on rates | #467 | Exercise positive and zero DI/IMS rates for eligible PRA companies with synthetic accounts. Confirm frozen existing quotes, previously purchased entitlements and effective dates. |
| ERP package pricing | #469 | Verify public buyable and quote-only plans, ineligible checkout, existing company-bound quote resume, limits and legacy subscriptions; preserve current signup gates. |

## Release and closure

Record passing current-head required CI, relevant local regression and open acceptance items before owner review. Keep each source open while any part of its scope remains unverified. Once the exact release carrying its complete scope has successful deployment and live verification, record that evidence and close the corresponding source. If production already carries the complete source, use that exact deployment and acceptance evidence when deciding closure. Check whether source heads moved before closing them.
