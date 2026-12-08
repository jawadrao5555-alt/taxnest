# Prepare Lab, Hospital and School workflow workstream

## Source snapshot

Baseline main: `81023d1eadda8d31a06d0c0a026e50659d8dea9a`. These are the source heads audited for this workstream. Recheck each before final integration.

- [#453](https://github.com/jawadrao5555-alt/taxnest/pull/453) at `1c4002ee9f1152c052dd7b5023b8e652f077fcd0`
- [#451](https://github.com/jawadrao5555-alt/taxnest/pull/451) at `4dc2974a8992386c04e0b694936ca5257e6a938f`
- [#449](https://github.com/jawadrao5555-alt/taxnest/pull/449) at `4df8b7a5914b5793819f5d088ecc96a2fe9948b1`
- [#448](https://github.com/jawadrao5555-alt/taxnest/pull/448) at `8ede7a0374110329c58f5699754a218d5735461b`
- [#447](https://github.com/jawadrao5555-alt/taxnest/pull/447) at `0c20e4b58ef1923cdff8ccd27642856bc2ef7b3c`
- [#446](https://github.com/jawadrao5555-alt/taxnest/pull/446) at `d4d98b14a616088c39b32af5efcce928b3b697f1`
- [#444](https://github.com/jawadrao5555-alt/taxnest/pull/444) at `5b58fbce7c5cc0447bf1c05072dc6e71ed24f0ee`
- [#394](https://github.com/jawadrao5555-alt/taxnest/pull/394) at `f68330a7a6c642f940c4760f000403365e438837`
- [#377](https://github.com/jawadrao5555-alt/taxnest/pull/377) at `78f93fbacb064b01d7dd3d32dd084b1bd4cc3041`

## Work and acceptance

| Source | Remaining verification or implementation |
| --- | --- |
| #444, #446, #447, #448, #449 | Verify the shared Hospital/Lab workspace, all supported layouts, collection, barcodes, results, approvals, report revisions and billing/costing. Extend remaining test panel, collection-centre and inventory workflow only where missing. |
| #451, #453, #377 | Complete supported machine/QC interfaces and patient portal, guarded synthetic demo and role/branch acceptance. Keep real hardware and fiscal acceptance separate from synthetic checks. |
| #394 | Reconcile merged #396 and #397 School and Hospital IMS flows and remaining DI references. Preserve reporting-off defaults, existing branch bindings and original acknowledgement behavior. |

## Reconciled Lab panels increment

The release candidate incorporates `main` at `2bcf74ba5a964359b522b6d8ecadcc0c2b85278d`. The nine source heads still match the pins above. From the Lab catalogue, authorised staff can manage reusable panels for their company. Lab and Hospital intake each accept panel-only and mixed orders, deduplicate repeated tests, and retain the panel label and individual rates on the saved order. The combined selection limit is 30 distinct tests. An over-limit request leaves the order, items, specimens and charges empty. A corrected selection can use the same request key.

PHP 8.4 with disposable SQLite and network egress blocked passed 48 tests and 935 assertions. The run covered Lab intake, collection, results and billing, Lab transfer and IMS acknowledgement, Hospital and School payment/IMS workflow and layout, and the synthetic Healthcare pilot journey. Earlier #448 browser evidence covered standalone desktop and Hospital Lab at 390px. The reconciled candidate requires its own hosted browser and MariaDB checks.

## Collection-centre intake

On main `f7cde2ea6d2e64d7d84a020a991ac9f3b7341169`, catalogue staff can configure collection centres for accessible branches or for a standalone Lab without branches. Intake stores the selected centre with its original label, checks branch and company boundaries, and keeps the same order and label on replay after the centre is renamed or disabled. Orders created without a centre keep their existing workflow and replay fingerprint.

PHP 8.4 passed 50 tests and 992 assertions across Lab, Hospital and School. Chromium on fresh loopback MariaDB 10.6 verified the actual catalogue and intake forms for standalone Lab at 1366px and Hospital Lab at 390px. The saved orders retained the expected branch, centre and original test price. The MariaDB migration passed rollback and reapplication with existing Lab orders and specimens preserved. Vite built the current CSS and JavaScript.

The remaining #448 work covers corporate tariffs and referrals, courier and reference-lab routing, and batch/expiry inventory. Other source requirements include expanded costing, report design and final workflow acceptance, machine and quality-control interfaces, the patient portal, and native hardware and fiscal evidence. School and Hospital IMS retain their separate reporting-off, branch binding and original acknowledgement coverage.

## Final release

This draft stages the scope and acceptance ledger. Resolve demonstrated gaps against current main and record tests and acceptance against the exact module head. The module branch is reviewed before it is integrated into the final consolidated release. Its CI does not substitute for fresh combined CI on that release. Keep the source and module PRs open until the approved final squash SHA is deployed and live verification passes for the covered requirements. Keep any partially covered source open until its outstanding work is accepted.
