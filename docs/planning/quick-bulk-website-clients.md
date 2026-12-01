# Prepare website, checkout contrast and Our Clients acceptance

## Scope and starting evidence

Existing #476 includes website and contrast scope. #486 subsequently changed the client reel. #475 has 15 conflicts with current main. The first baseline test run covered WebsiteClientsTest and WebsiteClientLogoSyncTest as part of 34 passing Website/DI tests (539 assertions total).

This draft starts acceptance on main `81023d1eadda8d31a06d0c0a026e50659d8dea9a`. Add only demonstrated residual changes after comparing actual behavior on main against the source contract. No production action or external fiscal request is authorized by this draft.

## Source refs

- [#475](https://github.com/jawadrao5555-alt/taxnest/pull/475) at `827a274a55cf6370b26a9bb7b7dacb6d7106f9fb`
- [#468](https://github.com/jawadrao5555-alt/taxnest/pull/468) at `c3544fbd96b612040dbb4b1ee5c783185dfb234e`
- [#471](https://github.com/jawadrao5555-alt/taxnest/pull/471) at `623348923d53a0e9d96abd8ca55a356b24472ce2`

## Acceptance

| Workflow | Source | Evidence needed |
| --- | --- | --- |
| Homepage and comparison | #475 | Check desktop and mobile navigation, `/compare`, public signup links and deployed ERP cards. Preserve the current reel and keyboard controls. |
| Approved clients and linked logos | #468 | #475 includes this source. Verify eligible approved cards, active paid term, expiry, renewed visibility and logo review with fictional records. |
| Contrast and visible focus | #471 | Check relevant public pages, Admin controls and signed-in billing/checkout with desktop/mobile, light/dark and keyboard navigation. Retain existing pricing and availability rules. |

## Release and closure

Record passing current-head required CI, relevant local regression and open acceptance items before owner review. Keep each source open while any part of its scope remains unverified. Once the exact release carrying its complete scope has successful deployment and live verification, record that evidence and close the corresponding source. If production already carries the complete source, use that exact deployment and acceptance evidence when deciding closure. Check whether source heads moved before closing them.
