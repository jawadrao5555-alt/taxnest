# Prepare POS, Agent, receipt and Rider workstream

## Source snapshot

Baseline main: `81023d1eadda8d31a06d0c0a026e50659d8dea9a`. These are the source heads audited for this workstream. Recheck each before final integration.

- [#430](https://github.com/jawadrao5555-alt/taxnest/pull/430) at `a5f4c043f83d846da48b32192bc4ee982d3c286c`
- [#429](https://github.com/jawadrao5555-alt/taxnest/pull/429) at `6ce9a3a2d1e9f24df213c9cf4a476a0238722ce7`
- [#428](https://github.com/jawadrao5555-alt/taxnest/pull/428) at `6480552baaee8d843a1c7b69be84a15b03e77e82`
- [#417](https://github.com/jawadrao5555-alt/taxnest/pull/417) at `e536ec10690c15387865f1143ad4a4d2807c18d0`
- [#381](https://github.com/jawadrao5555-alt/taxnest/pull/381) at `0aaeb0099eafe2b7383feb746704a05981a8001c`
- [#328](https://github.com/jawadrao5555-alt/taxnest/pull/328) at `c182ff8d12a575588555313cbeb7500fbb3eee7a`
- [#237](https://github.com/jawadrao5555-alt/taxnest/pull/237) at `ab5c6d64350f01544bb632800c54b58c9a5460a6`

## Work and acceptance

| Source | Remaining verification or implementation |
| --- | --- |
| #430, #417, #429 | Reconcile #433 and #476. Test checkout, report scoping, table/address workflows, WhatsApp and QR menu, custom receipt/KOT settings, and old and new bill numbering on current main. Carry only reproducible gaps. |
| #428, #381 | Verify dual-window authentication, cart and pairing isolation, reconnect and retry, and the installed Rider refresh after push. Preserve one-counter behavior and physical print routing. |
| #328, #237 | Complete scoped customer credit and later collections. Replace the held mandatory online-transfer change with optional per-cashier authorization, default OFF. Test retry and cross-company isolation. |
| Separate #509 release | Use the #509-verified production state for final integration. Preserve Caller ID, order type, customer visibility and Agent recovery. |

## Final release

This draft stages the scope and acceptance ledger. Resolve demonstrated gaps against current main and record tests and acceptance against the exact module head. The module branch is reviewed before it is integrated into the final consolidated release. Its CI does not substitute for fresh combined CI on that release. Keep the source and module PRs open until the approved final squash SHA is deployed and live verification passes for the covered requirements. Keep any partially covered source open until its outstanding work is accepted.
