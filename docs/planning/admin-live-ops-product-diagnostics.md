# Admin Live Ops diagnostics by product and branch

This workstream carries the remaining diagnostic implementation and acceptance from [#402](https://github.com/jawadrao5555-alt/taxnest/pull/402) at `bae51874d3eb8c9352490ba0f41f3706b4e0dbaf`. It starts from deployed main `f7cde2ea6d2e64d7d84a020a991ac9f3b7341169`, including the Agent Health release in [#518](https://github.com/jawadrao5555-alt/taxnest/pull/518).

## Shipped foundations

- Admin Live Ops can filter products, find companies and open existing PRA, FBR POS, DI and ERP reports. [#413](https://github.com/jawadrao5555-alt/taxnest/pull/413)
- Company-scoped Agent Health distinguishes missing, stale and current heartbeat observations. [#518 production verification](https://github.com/jawadrao5555-alt/taxnest/actions/runs/47301957274/job/144935807058)
- The reporting API already exposes bounded, scoped observations for PRA, FBR POS, DI and Healthcare. School and Hospital already have local collections and stored IMS status. The Admin diagnostic action still dispatches its central company diagnostic through PRA. [#364](https://github.com/jawadrao5555-alt/taxnest/pull/364) · [Admin controller](https://github.com/jawadrao5555-alt/taxnest/blob/f7cde2ea6d2e64d7d84a020a991ac9f3b7341169/app/Http/Controllers/SaasAdmin/AdminLiveOpsController.php#L113-L137)

## Implementation

1. Extend the existing Admin Live Ops diagnostic form with product, company and applicable branch or campus selection. Resolve the selected product and vertical from the scoped company. Validate branch ownership before any diagnostic read. Invalid or mismatched scope must fail closed.
2. Register shared and product-specific diagnostic checks using the existing product and ERP registries. Reuse PRA diagnostics, FBR POS reconciliation, DI records and Healthcare evidence. Demonstrate an additional ERP vertical using the same registry contract.
3. Connect School and Hospital local receipts, balances, closings and applicable stored fiscal evidence to the Admin report. Apply the selected company and branch or campus to both local and fiscal reads. Display fiscal applicability from existing evidence and eligibility rules.
4. Display observation time, reporting period and coverage for each check. Distinguish a measured zero from missing or stale evidence and from unsupported or not-applicable checks.
5. Keep the existing super-admin permission boundary and owner approval for supported remediation. Diagnostic requests are read-only with respect to business and fiscal state and must use stored fiscal evidence.

## Acceptance

| Case | Evidence to record |
| --- | --- |
| PRA POS | Existing company checks and remediation approval path still work. |
| Retail FBR POS and DI | A selected company and branch resolve the correct reader and saved evidence. |
| Standalone School and Hospital | Branch-scoped local collection and fiscal applicability are displayed together and retain distinct totals and status. |
| Healthcare and an additional ERP vertical | Shared checks are reused and vertical-specific unsupported or inapplicable checks are visible. |
| Scope and permissions | Super-admin access, unauthorized-role rejection, foreign-company and foreign-branch rejection, and product/vertical mismatch rejection. |
| Evidence and safety | Current, stale, missing, unsupported, not-applicable and measured zero render distinctly. Verify retained records, no business writes and no fiscal submissions using disposable fixtures. |

Run the existing diagnostics regressions and the new acceptance matrix at desktop and 390px, with native MariaDB and exact-head required CI. Record owner-approved live verification for the deployed SHA. This initial Draft records the remaining scope for implementation.
