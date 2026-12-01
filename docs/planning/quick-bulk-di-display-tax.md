# Prepare DI environment display and special tax acceptance

## Scope and starting evidence

The current main dashboard, navigation and impersonation-banner files match #458. Its three differing files also carry subsequent layout and #456 tax changes. At the verified #476 squash, #456 matched all runtime and test paths; only its planning document differed. DiSellingPackingTest passed on current main as part of 34 passing Website/DI tests (539 assertions total).

This draft starts acceptance on main `81023d1eadda8d31a06d0c0a026e50659d8dea9a`. Add only demonstrated residual changes after comparing actual behavior on main against the source contract. No production action or external fiscal request is authorized by this draft.

## Source refs

- [#458](https://github.com/jawadrao5555-alt/taxnest/pull/458) at `20aa5d8c40fb8903f1d153a0ddaa3f1e20f09fa9`
- [#456](https://github.com/jawadrao5555-alt/taxnest/pull/456) at `475904fb6e0c5d9fa7e545fddf452fbc58489eb1`

## Acceptance

| Workflow | Source | Evidence needed |
| --- | --- | --- |
| Dashboard environment | #458 | Verify active company Sandbox/Production and management-access labels, mobile navigation and acknowledgement environment from the persisted response. Preserve newer header layout. |
| Special DI rates | #456 | Check direct and packed quantity, mixed-rate and per-kg FED, draft payload, persisted totals and PDF. Authorized sandbox SN021/SN022 real responses remain outstanding; the deterministic local fixtures cannot satisfy this gate. |

## Release and closure

Record passing current-head required CI, relevant local regression and open acceptance items before owner review. Keep each source open while any part of its scope remains unverified. Once the exact release carrying its complete scope has successful deployment and live verification, record that evidence and close the corresponding source. If production already carries the complete source, use that exact deployment and acceptance evidence when deciding closure. Check whether source heads moved before closing them.
