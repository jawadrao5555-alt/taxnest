# Prepare POS, Agent, receipt and Rider workstream

## Source snapshot

Baseline main: `2bcf74ba5a964359b522b6d8ecadcc0c2b85278d`, the deployed #511 commit. The source heads below are unchanged.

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
| #328 | The customer-credit and later-collection specification remains parked under the owner's instruction. |
| #237 | The mandatory online-transfer proposal remains on HOLD. The current optional, default-off company-admin policy is the baseline. |
| Agent release | The #524 Agent and the #511 runtime are the current baseline. Preserve Caller ID, order type, customer visibility and Agent recovery. |

## Cashier policy verification

With the current main controller, toggling the same cashier's policy again one minute later changes the original `created_at`. The same authenticated route test passes with the upsert on the existing company/user unique key. The toggle preserves the original timestamp and changes one row. The verification also covered cashier and POS-admin denial, cross-company isolation, current-state enforcement for the active session and ordinary payments with the optional policy off.

- PHP 8.4.28, guarded SQLite test routes. 59 tests and 1,070 assertions passed across online transfer, receipt formatting and permissions, Rider settlement and push sync.
- Guarded Node suite. 14 tests passed across Rider selection and refresh, receipt display and Waiter reconnect behavior.

## Field acceptance still open

- Paired Windows Agent with two real POS sessions. Verify independent storage, cart and auth, reopen and cloud/LAN reconnect, print ownership at each counter, and single-counter operation.
- Physical 58 mm and 80 mm receipt and KOT printers. Verify separate PRA/Local layouts and that each configured printer receives its own job through reconnect.
- Signed Rider APK on a real phone. Verify install-over, push-driven assign/reassign/unassign refresh, offline/reconnect, permission denial, account switch and polling fallback.
- Wider Restaurant POS, customer, receipt and onboarding acceptance continues against the pinned source contracts above.

## Final release

This draft stages the scope and acceptance ledger. Resolve demonstrated gaps against current main and record tests and acceptance against the exact module head. The module branch is reviewed before it is integrated into the final consolidated release. Its CI does not substitute for fresh combined CI on that release. Keep the source and module PRs open until the approved final squash SHA is deployed and live verification passes for the covered requirements. Keep any partially covered source open until its outstanding work is accepted.
