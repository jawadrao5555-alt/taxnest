# Prepare website, checkout contrast and Our Clients acceptance

## Scope and starting evidence

Existing #476 includes website and contrast scope. #486 subsequently changed the client reel. #475 has 15 conflicts with current main. The first baseline test run covered WebsiteClientsTest and WebsiteClientLogoSyncTest as part of 34 passing Website/DI tests (539 assertions total).

Acceptance started on main `81023d1eadda8d31a06d0c0a026e50659d8dea9a`. The branch now includes the deployed #509 squash `b0d5f14d3adae0f3451b64eb10a78428f7f23abf` and uses the Windows Agent and dependency files from that commit. This website workstream adds no Windows Agent build changes.

[The #476 deployment](https://github.com/jawadrao5555-alt/taxnest/actions/runs/46033484587) and [the #486 deployment](https://github.com/jawadrao5555-alt/taxnest/actions/runs/46138762909) verified the exact releases carrying the website and client-reel baseline. Source acceptance also requires the workflow evidence below.

## Source refs

- [#475](https://github.com/jawadrao5555-alt/taxnest/pull/475) at `827a274a55cf6370b26a9bb7b7dacb6d7106f9fb`
- [#468](https://github.com/jawadrao5555-alt/taxnest/pull/468) at `c3544fbd96b612040dbb4b1ee5c783185dfb234e`
- [#471](https://github.com/jawadrao5555-alt/taxnest/pull/471) at `623348923d53a0e9d96abd8ca55a356b24472ce2`

## Acceptance

| Workflow | Source | Evidence needed |
| --- | --- | --- |
| Homepage and comparison | #475 | Check desktop and mobile navigation, `/compare`, public signup links and deployed ERP cards. Preserve the current reel and keyboard controls. |
| Approved clients and linked logos | #468 | #475 includes this source. Verify eligible approved cards, active paid term, expiry, renewed visibility and logo review with fictional records. |
| Contrast and visible focus | #471 | Check public and Admin controls and signed-in DI, PRA POS and FBR POS billing and checkout at 1366px and 390px in both themes. Verify keyboard focus, the saved quote amount and the unchanged current package. Check Healthcare dashboard, Settings and Billing descriptions in both themes at the same widths. |

The browser fixture uses fictional sign-ins and a disposable local database. The new checkout contrast journeys save a pending quote for review and check that the existing subscription stays active.

## Release and closure

Record passing current-head required CI, relevant local regression and open acceptance items before owner review. Keep each source open while any part of its scope remains unverified. Once the exact release carrying its complete scope has successful deployment and live verification, record that evidence and close the corresponding source. If production already carries the complete source, use that exact deployment and acceptance evidence when deciding closure. Check whether source heads moved before closing them.
