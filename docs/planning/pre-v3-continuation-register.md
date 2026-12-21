# Pre-V3 continuation register

19 December 2026 PKT · protected baseline [347cc531a1fa275cae2e6bfd5e90c7ed45d49ada](https://github.com/jawadrao5555-alt/taxnest/commit/347cc531a1fa275cae2e6bfd5e90c7ed45d49ada) · [#678 deployment](https://github.com/jawadrao5555-alt/taxnest/actions/runs/50433171384)

This snapshot covers 120 open source PRs and 44 open issues before this draft. The [earlier register](https://github.com/jawadrao5555-alt/taxnest/pull/403#issuecomment-7809583406) classifies historical work. Its 588 entries and final 59 decisions are not a remaining feature count. Keep the [acceptance owners](https://github.com/jawadrao5555-alt/taxnest/pull/403#issuecomment-7843728393) and [V3 deferrals](https://github.com/jawadrao5555-alt/taxnest/pull/403#issuecomment-7812221256) attached to the appropriate work.

## Integration decisions

- The 1,410 PR file entries cover 963 paths. Of these, 262 appear in multiple sources. This measures shared files. It cannot establish conflicts or functional parity.
- Four sources have empty file lists. Fourteen others match the protected baseline at every changed blob. Do not reapply them or mark their field obligations complete based on that comparison.
- Use one draft with narrow commits above the deployed tree. Compare the current implementation and its tests before porting missing behavior. Never replace the current routes, lockfiles, customer configuration or policy with an older branch.
- Adapt #573 to the current Gradle and test setup. Keep #571 behavior and both Caller variants. Adapt #572 using the [Windows candidate](https://github.com/jawadrao5555-alt/taxnest/commit/f1e21a47e27394ca09d8010efa72c77f8618f0f5). Keep #652 and #676 checks on the same download generation. Carry separate KOT, HR #478, evidence and Lab changes.
- #683 owns DI payloads and invoice forms. The only shared path with its reviewed revision is the release policy. Keep a single deferred policy pinned to the protected base. If main changes, recheck both revisions, preserve intervening work and rerun the combined checks after alignment.
- No source closure, publication, approval or deployment is requested here. Treat local checks, hosted checks, field observations and sign-off as separate records.

## Decisions and outstanding evidence

| Area | Source PRs | Issues | Disposition and next action |
|---|---|---|---|
| DI work outside this Bulk | #683, #680 | #679 | DI team to finish #683 separately and validate both original drafts without submission. Preserve the #681 and #682 changes on main. Recheck the invoice layout on every new DI head. |
| Exports | #677, #650 | #290 | Reporting and operations to reconcile full-range tax and MIS totals, render a large PDF and compare archived bytes. Verify ETag, 206 reassembly, 416 and isolation on an authorized interrupted transfer. Verify shared private storage and worker recovery. Keep both flags off. |
| Apps and distribution | #676, #652, #578, #573, #572, #571, #510, #441, #375 | #268, #269 | Carry current Android presentation, one release snapshot per page, and Windows cache refresh. Keep the existing #676 activation path. Release owner to verify installers and current versions on web, PRA and FBR with shared scheduler locks. Check app upgrades below. |
| IMS fee | #668 | — | Check registration history in code. Outlet administrator and tax reviewer to bind production company, outlet, POS and invoice category to separate income-tax and Tier-1 decisions with authority, future dates and revocation. Checkout and offline fee cutover remain on hold. |
| HR | #651, #478, #440, #439, #438, #437, #436, #435, #434 | — | Carry workspace access, leave, identity and terminal review controls. Preserve saved policies. Product and finance must approve plan, price, limits, term, renewal, refund and final payment proof. Device owner must provide terminal model, firmware, authenticated protocol and a redacted event with replay and revocation semantics. |
| Lab | #653, #453, #451, #449, #448, #447, #446, #444 | — | Carry report and specimen checks. Preserve manual flow. Integration owner to supply analyzer model, firmware, protocol and redacted samples. Lab lead to approve QC lots, calibration and hold or release rules. Privacy lead to approve patient linkage, consent, scope, expiry and revocation. No analyzer, clinical gate or portal activation. |
| Counter and kitchen | #646, #624, #554, #428, #472 | #63, #271 | Carry local queue revalidation. Outlet and Windows owners to verify real x86 and x64 pairings, heartbeat, WAN outage, restart, reconnect and late acknowledgement with one order and one physical slip per intended print. Inspect the tray before retrying an uncertain print. |
| Operations and continuity | #647, #575, #559, #555, #553, #577 | #310 | Compare per-counter evidence with the deployed successor before reusing old migrations. Operations to reconcile saved Day Close and receipt differences, interrupted heartbeat and queue recovery. Obtain authorized independent restore and failback evidence. |
| Admin, notices and tutorials | #622, #620, #619, #621, #576 | #638, #209 | Check scoped administrator contrast across layouts and saved notice visibility against successors. Content owner to verify captions and playback on devices. Keep prior announcements silent. |
| Restaurant, Caller and Rider | #662, #660, #658, #656, #429, #417, #381, #321 | #427, #426, #425, #424, #46 | Retain #664 and #678. Mobile and POS owners to verify both forwarded-call apps on PRA and FBR with Recent Calls open, repeat ring, duplicate or inactive match, single popup and history row, and confirmed or rejected open-order reassignment. Check changed destination on receipt and reprint, 58/80 mm output and Rider reconnect. #46 uses saved payable under #121 and #170. The original shop bill remains unverified. |
| Fiscal and product integrity | #661, #659, #654, #456, #442, #373, #338, #318, #313, #266 | #267, #265, #262, #194, #185 | Fiscal owner to reconcile original saved references, applicable QR, totals, units, returns and recovered provider acknowledgement by environment. Preserve original submissions. Distinguish device acknowledgement from central verification. |
| Packages and billing | #657, #655, #423, #374, #316, #264 | #263, #297 | Finance to reconcile original quotes, saved branch renewals, trial and grace transitions against actual approved terms. Retain original amounts on retry. |
| Connect | #635, #634, #633, #632, #630, #567, #565, #545, #544, #543, #539, #538, #537, #536, #534, #533, #529, #528, #527, #526, #525, #508, #507, #506, #505, #504, #503, #501, #499 | #641 | Trace successors #521, #644, #671 and #674. Authorized operator to prove scoped portal access, original recovery after key change and only one charge per accepted invoice separately for Lab IMS, DI and PRA. No new fiscal document. |
| ERP | #570, #485, #481, #394, #378, #377, #314 | #474, #390, #344 | ERP owner to compare older Hospital and School fiscal requirements with existing contracts. Keep goods receipt preview isolated from posting. Distinguish older acceptance from the later V3 redesign. |
| Platform and support | #430, #403, #395, #337, #320, #319, #301 | #300, #299, #298, #296, #295, #45 | Check deployed successors and permissions before reviving a historical branch. #45 display-case normalization is covered by #56, #120 and #171. Changing stocked pieces to weight requires measured quantities and an audited conversion. |
| Existing holds | #574, #532, #328, #237, #228 | — | Retain owner holds for payment options, sandbox test, customer credit and CCI pilot pending explicit scope or evidence. Keep other parked work including #352 separate. |
| V3 only | #636 | #640, #639 | Keep the new handover, design and approval proposals with #629. Follow the recorded School and Hospital deferrals. |
| Private support cases | — | #332, #326, #285, #282, #233, #204, #157, #104, #95, #77, #60 | Support owner to check authorized originals privately and record a redacted disposition per case. Do not infer customer outcomes from synthetic tests. |

## Mobile review on the continuation branch

| Screens | Recheck on a phone |
|---|---|
| PRA POS and FBR POS | Check the active total and both immediate payment actions in English, Roman Urdu and Urdu. Test the optional cash field, bill print preference and FBR buyer NTN with the keyboard open. Confirm that an offline receipt never implies fiscal acceptance. |
| Digital Invoices | Check the separate validation and submission buttons. Scroll long results and return to the invoice without submitting. |
| Waiter | Select a table, review quantities and verify that printer messages leave controls reachable. Confirm that reconnect produces one order and one intended paper KOT. |
| Rider | Compare the assignment with its confirmation screen. Check paise, missing contact data, the destination and the no-cash instruction for non-cash and credit orders. |
| Caller and Caller+ | Check the launcher icons, language switch, permissions and pairing with enlarged text. Verify both app variants on actual forwarded calls. |

Local checks used synthetic orders and offline UI fragments. The Node suite covered POS and Waiter behavior. Run `node --test scripts/tests/mobile-app-presentation.test.mjs` for presentation contracts. Run `python3 scripts/tests/android-launchers.py`, `python3 scripts/tests/caller-app-design-check.py` and `python3 scripts/tests/rider-app-design-check.py` for Android resource checks. Device evidence remains open below.

## Android device record

Each row requires its own approved signer, baseline and candidate hashes, API level, retained setting and in-place installation result on a device. Check the minimum API and a current phone. Keep the two Caller installations in separate slots. Source version changes alone establish none of these results.

| App | Candidate name / code | Minimum API | Signer and hashes | Upgrade without uninstall |
|---|---|---|---|---|
| PRA POS | 1.2.2 / 10 | 24 | Pending | Pending |
| FBR POS | 1.2.1 / 7 | 24 | Pending | Pending |
| Digital Invoices | 1.0.5 / 6 | 24 | Pending | Pending |
| Waiter | 1.0.5 / 6 | 24 | Pending | Pending |
| Rider | 1.8.3 / 17 | 24 | Pending | Pending |
| Caller | 1.8.2 / 12 | 26 | Pending | Pending |
| Caller+ | 1.8.2 / 12 | 26 | Pending | Pending |

## Source index

The head link identifies the source reviewed. Equal counts changed paths whose resulting file has the same Git blob on the protected baseline. Shared counts paths touched by at least two source PRs. Compare each new revision again before intake.

| PR | Reviewed commit | Area | Paths | Equal | Shared |
|---|---|---|---:|---:|---:|
| #683 | [a7912a2f60](https://github.com/jawadrao5555-alt/taxnest/commit/a7912a2f60b13d7036308d83d5ab521786a9d365) | DI work outside this Bulk | 10 | 0 | 8 |
| #680 | [8f5cbad50f](https://github.com/jawadrao5555-alt/taxnest/commit/8f5cbad50ffb6fe075e9cb2279623c56202aba19) | DI work outside this Bulk | 16 | 14 | 12 |
| #677 | [5d458780a5](https://github.com/jawadrao5555-alt/taxnest/commit/5d458780a5da3c33182e4b67e3da354f30ce422e) | Exports | 4 | 3 | 1 |
| #676 | [f5f610f278](https://github.com/jawadrao5555-alt/taxnest/commit/f5f610f278aa883e992face92961b1bc012528f5) | Apps and distribution | 15 | 9 | 11 |
| #668 | [0e36a6afaa](https://github.com/jawadrao5555-alt/taxnest/commit/0e36a6afaa44bea03ebb8569a1a97441b4f49df5) | IMS fee | 2 | 0 | 1 |
| #662 | [fbdc2ce293](https://github.com/jawadrao5555-alt/taxnest/commit/fbdc2ce29384098230db829e58dc60e343570336) | Restaurant, Caller and Rider | 4 | 3 | 1 |
| #661 | [9705e40824](https://github.com/jawadrao5555-alt/taxnest/commit/9705e408244344c624a5030b8a54a58dc8fa1675) | Fiscal and product integrity | 3 | 2 | 1 |
| #660 | [698de1ad99](https://github.com/jawadrao5555-alt/taxnest/commit/698de1ad990b8f1812e27a0300306fd5387b0b70) | Restaurant, Caller and Rider | 3 | 1 | 2 |
| #659 | [e3dc3eac84](https://github.com/jawadrao5555-alt/taxnest/commit/e3dc3eac844fdb4f422b5142c8f0088426269ea3) | Fiscal and product integrity | 6 | 4 | 2 |
| #658 | [d303f7a1bf](https://github.com/jawadrao5555-alt/taxnest/commit/d303f7a1bfd800f638d082952737ec2721187d7a) | Restaurant, Caller and Rider | 6 | 3 | 3 |
| #657 | [3bf0c370c6](https://github.com/jawadrao5555-alt/taxnest/commit/3bf0c370c653ea9133b827596045713c123d5a34) | Packages and billing | 3 | 2 | 1 |
| #656 | [21976d3d19](https://github.com/jawadrao5555-alt/taxnest/commit/21976d3d19eb203b2071453b0ff4e981e69e58f9) | Restaurant, Caller and Rider | 3 | 2 | 2 |
| #655 | [f0ab0f5e42](https://github.com/jawadrao5555-alt/taxnest/commit/f0ab0f5e42cd8ccb07aecc8534a87d8d216b9de9) | Packages and billing | 4 | 2 | 2 |
| #654 | [d7811e5466](https://github.com/jawadrao5555-alt/taxnest/commit/d7811e54668c24639e817311a7ccc859c8614a4c) | Fiscal and product integrity | 3 | 2 | 3 |
| #653 | [1ff850cf9b](https://github.com/jawadrao5555-alt/taxnest/commit/1ff850cf9ba81af951863474005d49d5340dcf53) | Lab | 13 | 3 | 10 |
| #652 | [739266e783](https://github.com/jawadrao5555-alt/taxnest/commit/739266e7835ba077c835d90704b2739aae77def7) | Apps and distribution | 3 | 2 | 1 |
| #651 | [7a3ece26ee](https://github.com/jawadrao5555-alt/taxnest/commit/7a3ece26ee6038d6d6087d9a6ed694a4147d2707) | HR | 4 | 0 | 4 |
| #650 | [a65dd85f85](https://github.com/jawadrao5555-alt/taxnest/commit/a65dd85f85d56cdea6326ff86282a66eb26a4b6f) | Exports | 10 | 1 | 3 |
| #647 | [7a573f6194](https://github.com/jawadrao5555-alt/taxnest/commit/7a573f6194f19cfde0101b358e57b35c0468cc10) | Operations and continuity | 9 | 2 | 7 |
| #646 | [b86390aa53](https://github.com/jawadrao5555-alt/taxnest/commit/b86390aa531910f13f08e6c2ea62ce0a012c7f2b) | Counter and kitchen | 13 | 6 | 10 |
| #636 | [04cbf00a53](https://github.com/jawadrao5555-alt/taxnest/commit/04cbf00a53c1a33114ae0470cff10ea4a3dd607e) | V3 only | 1 | 0 | 0 |
| #635 | [a7e9a7a437](https://github.com/jawadrao5555-alt/taxnest/commit/a7e9a7a437ae185c9de2fd7424825ac50c7a6418) | Connect | 20 | 5 | 17 |
| #634 | [0561caf55b](https://github.com/jawadrao5555-alt/taxnest/commit/0561caf55b3bb2e046992ac2e8d6f79717510434) | Connect | 14 | 13 | 12 |
| #633 | [69d5cf027f](https://github.com/jawadrao5555-alt/taxnest/commit/69d5cf027fb651d46c9a06e8a3a94069a523b5e5) | Connect | 16 | 5 | 16 |
| #632 | [98e77eb9b0](https://github.com/jawadrao5555-alt/taxnest/commit/98e77eb9b0ce1f4397307eb2a2ed165e8522206e) | Connect | 16 | 14 | 15 |
| #630 | [6b956006a9](https://github.com/jawadrao5555-alt/taxnest/commit/6b956006a9d31952386a980f901972430485479b) | Connect | 10 | 5 | 5 |
| #624 | [1089b453cb](https://github.com/jawadrao5555-alt/taxnest/commit/1089b453cb4272f47c332441bc1d926ee0750fef) | Counter and kitchen | 11 | 4 | 7 |
| #622 | [c8591278b4](https://github.com/jawadrao5555-alt/taxnest/commit/c8591278b461ad35fd42deb23654759b87eada3b) | Admin, notices and tutorials | 21 | 13 | 11 |
| #621 | [613b83b586](https://github.com/jawadrao5555-alt/taxnest/commit/613b83b5869e05aa54dafacd2a12b01771475ecb) | Admin, notices and tutorials | 3 | 0 | 3 |
| #620 | [66d0da3aca](https://github.com/jawadrao5555-alt/taxnest/commit/66d0da3aca8f423005e238ffbb5d0d0217a688d5) | Admin, notices and tutorials | 6 | 1 | 6 |
| #619 | [9630bb642a](https://github.com/jawadrao5555-alt/taxnest/commit/9630bb642a6518a27a55af20bd7e04db89877cea) | Admin, notices and tutorials | 5 | 1 | 5 |
| #578 | [5b8856d9a6](https://github.com/jawadrao5555-alt/taxnest/commit/5b8856d9a6bc39fde5142f342d37b7af40fb6bd6) | Apps and distribution | 28 | 1 | 26 |
| #577 | [4c6efbcab9](https://github.com/jawadrao5555-alt/taxnest/commit/4c6efbcab97eeb1739ce0264ccff27a20a8683d9) | Operations and continuity | 28 | 14 | 20 |
| #576 | [6eaef4851e](https://github.com/jawadrao5555-alt/taxnest/commit/6eaef4851ef976af4cbc0f4a627664cf5e1cd0a4) | Admin, notices and tutorials | 7 | 7 | 7 |
| #575 | [163304bdcc](https://github.com/jawadrao5555-alt/taxnest/commit/163304bdccb569db1c8481af1350ee3abadfc959) | Operations and continuity | 26 | 10 | 19 |
| #574 | [963d9846d5](https://github.com/jawadrao5555-alt/taxnest/commit/963d9846d5c4bfa163dd2d44262135d415307cad) | Existing holds | 1 | 0 | 0 |
| #573 | [9cc28a9257](https://github.com/jawadrao5555-alt/taxnest/commit/9cc28a92573326707f8d9924d45a0b95745994a7) | Apps and distribution | 126 | 0 | 16 |
| #572 | [368b4b359d](https://github.com/jawadrao5555-alt/taxnest/commit/368b4b359dc24668dc5fb44e2e12bb45a9c677b7) | Apps and distribution | 25 | 1 | 25 |
| #571 | [d6cc8e1d4c](https://github.com/jawadrao5555-alt/taxnest/commit/d6cc8e1d4c7cd377561ff51c08ffdf0e2aeb33a2) | Apps and distribution | 26 | 25 | 8 |
| #570 | [2894483f98](https://github.com/jawadrao5555-alt/taxnest/commit/2894483f98311e970b688a6fbccbfa9558e8ed01) | ERP | 3 | 2 | 1 |
| #567 | [2415fca92d](https://github.com/jawadrao5555-alt/taxnest/commit/2415fca92d5dedefac11bd0c7cbd74ab6986879d) | Connect | 2 | 0 | 1 |
| #565 | [467819bcb5](https://github.com/jawadrao5555-alt/taxnest/commit/467819bcb536f8f921532a86562349f471b83700) | Connect | 2 | 0 | 2 |
| #559 | [139607d3e3](https://github.com/jawadrao5555-alt/taxnest/commit/139607d3e37297d85111c12eb6e0b62fbc0f9e1c) | Operations and continuity | 39 | 16 | 19 |
| #555 | [6276f05f8e](https://github.com/jawadrao5555-alt/taxnest/commit/6276f05f8e0a18ea98c98368aed0a53b2668bb0e) | Operations and continuity | 6 | 2 | 3 |
| #554 | [e1768717f9](https://github.com/jawadrao5555-alt/taxnest/commit/e1768717f991b4b718e3855f9a31f80c73a5b633) | Counter and kitchen | 21 | 0 | 13 |
| #553 | [2aa761cee2](https://github.com/jawadrao5555-alt/taxnest/commit/2aa761cee2ac40e336cfb10659c6f897c5274807) | Operations and continuity | 38 | 20 | 21 |
| #545 | [b4639cb6c0](https://github.com/jawadrao5555-alt/taxnest/commit/b4639cb6c0a5fb8df97260d0beed7e7a1d6f94ba) | Connect | 33 | 24 | 15 |
| #544 | [bd4ef728f1](https://github.com/jawadrao5555-alt/taxnest/commit/bd4ef728f1619cf8dd747d3b4b9fb253c667d925) | Connect | 22 | 9 | 15 |
| #543 | [50708fe8a2](https://github.com/jawadrao5555-alt/taxnest/commit/50708fe8a209aeb409711b4e973a9ce714846fa7) | Connect | 9 | 5 | 8 |
| #539 | [d69a935533](https://github.com/jawadrao5555-alt/taxnest/commit/d69a93553301cc6777220fe3580e48ace279cc95) | Connect | 30 | 12 | 19 |
| #538 | [86c7caf5c1](https://github.com/jawadrao5555-alt/taxnest/commit/86c7caf5c17d0f106fe16f72c1846b6556f8f6c2) | Connect | 18 | 10 | 13 |
| #537 | [ad1b8f9858](https://github.com/jawadrao5555-alt/taxnest/commit/ad1b8f9858e7b830ae8cf561ffb7305303470f51) | Connect | 14 | 9 | 3 |
| #536 | [57b25173a3](https://github.com/jawadrao5555-alt/taxnest/commit/57b25173a36b5f68434b7949410df0e69c1a908f) | Connect | 3 | 3 | 1 |
| #534 | [0a78f91dba](https://github.com/jawadrao5555-alt/taxnest/commit/0a78f91dba884a8dcec33e38ffda32854d3e1ace) | Connect | 17 | 4 | 13 |
| #533 | [79bb2a8efd](https://github.com/jawadrao5555-alt/taxnest/commit/79bb2a8efde7b7c018bbf0626fde23690af7649a) | Connect | 44 | 0 | 0 |
| #532 | [0b5de98fba](https://github.com/jawadrao5555-alt/taxnest/commit/0b5de98fbab463fbe43326f5c8178a544420c35a) | Existing holds | 7 | 0 | 2 |
| #529 | [7307a7ef34](https://github.com/jawadrao5555-alt/taxnest/commit/7307a7ef341aae0889cc7332d1caeccfb538b5bd) | Connect | 23 | 6 | 12 |
| #528 | [c146805831](https://github.com/jawadrao5555-alt/taxnest/commit/c1468058313f993410dc2e0f724c5ed78c7c6578) | Connect | 12 | 3 | 4 |
| #527 | [a1fc539d9b](https://github.com/jawadrao5555-alt/taxnest/commit/a1fc539d9b126d2f13f29448221b9ca9044ef928) | Connect | 20 | 11 | 5 |
| #526 | [c16086a745](https://github.com/jawadrao5555-alt/taxnest/commit/c16086a745db4aa3c340960c02b2897b3fbf6498) | Connect | 23 | 8 | 15 |
| #525 | [3082a03b36](https://github.com/jawadrao5555-alt/taxnest/commit/3082a03b367acde200ab308e07f93863c9af4e5f) | Connect | 26 | 8 | 20 |
| #510 | [b93feac0b8](https://github.com/jawadrao5555-alt/taxnest/commit/b93feac0b8889a4229805de65f0f3ef07d693773) | Apps and distribution | 10 | 5 | 9 |
| #508 | [2d70d7b646](https://github.com/jawadrao5555-alt/taxnest/commit/2d70d7b646922525668f3d62b77e60278d3fbf03) | Connect | 11 | 4 | 7 |
| #507 | [91eb8d2756](https://github.com/jawadrao5555-alt/taxnest/commit/91eb8d275687ded2cb2ce9a7fedc2849a25a1812) | Connect | 10 | 7 | 2 |
| #506 | [fbbfed12b4](https://github.com/jawadrao5555-alt/taxnest/commit/fbbfed12b4b2f45fe6ebc89b042505395d49bc82) | Connect | 12 | 5 | 6 |
| #505 | [04e950c281](https://github.com/jawadrao5555-alt/taxnest/commit/04e950c281bc8cba53550fed01d8ffbe0209c714) | Connect | 18 | 5 | 12 |
| #504 | [3e31bba31f](https://github.com/jawadrao5555-alt/taxnest/commit/3e31bba31f4b78f5d96662b2fcbb29ff0b6cbf00) | Connect | 7 | 1 | 4 |
| #503 | [c4009e09eb](https://github.com/jawadrao5555-alt/taxnest/commit/c4009e09eb02e459fedb8ba0734d08912cbd4053) | Connect | 4 | 2 | 1 |
| #501 | [bbd8bf2be7](https://github.com/jawadrao5555-alt/taxnest/commit/bbd8bf2be7b5d7f446ad4b054943a5461bb278e9) | Connect | 28 | 9 | 17 |
| #499 | [7419cc0e07](https://github.com/jawadrao5555-alt/taxnest/commit/7419cc0e079703e97f09cd2ad76b90a417a5fdd9) | Connect | 2 | 0 | 0 |
| #485 | [f7ccccb88a](https://github.com/jawadrao5555-alt/taxnest/commit/f7ccccb88a97d7fc51cf11145f04cb61946f7dbf) | ERP | 8 | 0 | 0 |
| #481 | [8eadf05bcd](https://github.com/jawadrao5555-alt/taxnest/commit/8eadf05bcdbdf52c3a2d9115ffa7677a6ced743d) | ERP | 8 | 7 | 0 |
| #478 | [d18e9699d0](https://github.com/jawadrao5555-alt/taxnest/commit/d18e9699d0a84bb46ec4f8e5d646bdee9ed6a5c5) | HR | 18 | 1 | 5 |
| #472 | [e3a0ca361d](https://github.com/jawadrao5555-alt/taxnest/commit/e3a0ca361d30528a635ddbaaeccbce3949723033) | Counter and kitchen | 30 | 8 | 12 |
| #456 | [475904fb6e](https://github.com/jawadrao5555-alt/taxnest/commit/475904fb6e0c5d9fa7e545fddf452fbc58489eb1) | Fiscal and product integrity | 23 | 4 | 14 |
| #453 | [1c4002ee9f](https://github.com/jawadrao5555-alt/taxnest/commit/1c4002ee9f1152c052dd7b5023b8e652f077fcd0) | Lab | 1 | 0 | 0 |
| #451 | [4dc2974a89](https://github.com/jawadrao5555-alt/taxnest/commit/4dc2974a8992386c04e0b694936ca5257e6a938f) | Lab | 1 | 0 | 0 |
| #449 | [4df8b7a591](https://github.com/jawadrao5555-alt/taxnest/commit/4df8b7a5914b5793819f5d088ecc96a2fe9948b1) | Lab | 1 | 0 | 0 |
| #448 | [8ede7a0374](https://github.com/jawadrao5555-alt/taxnest/commit/8ede7a0374110329c58f5699754a218d5735461b) | Lab | 16 | 7 | 6 |
| #447 | [e77c4d3634](https://github.com/jawadrao5555-alt/taxnest/commit/e77c4d363459c2c2d82accf7f4a42fa25b1e14ca) | Lab | 25 | 15 | 13 |
| #446 | [d4d98b14a6](https://github.com/jawadrao5555-alt/taxnest/commit/d4d98b14a616088c39b32af5efcce928b3b697f1) | Lab | 1 | 0 | 0 |
| #444 | [5b58fbce7c](https://github.com/jawadrao5555-alt/taxnest/commit/5b58fbce7c5cc0447bf1c05072dc6e71ed24f0ee) | Lab | 1 | 0 | 0 |
| #442 | [ab88b5f6da](https://github.com/jawadrao5555-alt/taxnest/commit/ab88b5f6da42bde12438b84ad213b5436e3f4efb) | Fiscal and product integrity | 1 | 0 | 0 |
| #441 | [7881c8b7f0](https://github.com/jawadrao5555-alt/taxnest/commit/7881c8b7f07d90d57b05395352ac9e09a3959b72) | Apps and distribution | 1 | 0 | 0 |
| #440 | [ebe3a39878](https://github.com/jawadrao5555-alt/taxnest/commit/ebe3a39878012474003bdef6d7fcf0b28c41085a) | HR | 3 | 3 | 1 |
| #439 | [67dc4a47f1](https://github.com/jawadrao5555-alt/taxnest/commit/67dc4a47f16ab7303ca34ece997a33fc8684c48a) | HR | 3 | 3 | 1 |
| #438 | [333b4abb35](https://github.com/jawadrao5555-alt/taxnest/commit/333b4abb35cd33047e19eec1085f1f9e93244a52) | HR | 3 | 3 | 0 |
| #437 | [1aa8f8a7ad](https://github.com/jawadrao5555-alt/taxnest/commit/1aa8f8a7add6aa97929538094974eb8ac45a6205) | HR | 3 | 3 | 0 |
| #436 | [be3acf8641](https://github.com/jawadrao5555-alt/taxnest/commit/be3acf86418dfcc99c8c872d5f4948953959094e) | HR | 3 | 3 | 0 |
| #435 | [360a593c10](https://github.com/jawadrao5555-alt/taxnest/commit/360a593c1017c05e4c41fa1f10d265f050f8696d) | HR | 3 | 3 | 0 |
| #434 | [f5cbdfad49](https://github.com/jawadrao5555-alt/taxnest/commit/f5cbdfad4963695842a27efca8b02a1003b23075) | HR | 12 | 9 | 2 |
| #430 | [a5f4c043f8](https://github.com/jawadrao5555-alt/taxnest/commit/a5f4c043f83d846da48b32192bc4ee982d3c286c) | Platform and support | 80 | 35 | 34 |
| #429 | [6ce9a3a2d1](https://github.com/jawadrao5555-alt/taxnest/commit/6ce9a3a2d1e9f24df213c9cf4a476a0238722ce7) | Restaurant, Caller and Rider | 1 | 1 | 1 |
| #428 | [045652bf14](https://github.com/jawadrao5555-alt/taxnest/commit/045652bf14a5a7bc62b510bb2fc8e7c6f124fc7e) | Counter and kitchen | 0 | 0 | 0 |
| #423 | [c3eccf1ab5](https://github.com/jawadrao5555-alt/taxnest/commit/c3eccf1ab54affaa853e4993940b700fbf5d934a) | Packages and billing | 1 | 0 | 1 |
| #417 | [e536ec1069](https://github.com/jawadrao5555-alt/taxnest/commit/e536ec10690c15387865f1143ad4a4d2807c18d0) | Restaurant, Caller and Rider | 18 | 5 | 18 |
| #403 | [b5a0e8ff41](https://github.com/jawadrao5555-alt/taxnest/commit/b5a0e8ff41dd2b2cc5e17ac904122e6e86c55c13) | Platform and support | 9 | 3 | 4 |
| #395 | [39ec256c2c](https://github.com/jawadrao5555-alt/taxnest/commit/39ec256c2c116b4cfe236d074b7a918bfe0905ed) | Platform and support | 10 | 4 | 8 |
| #394 | [f68330a7a6](https://github.com/jawadrao5555-alt/taxnest/commit/f68330a7a6c642f940c4760f000403365e438837) | ERP | 52 | 15 | 14 |
| #381 | [2fd6bdf32c](https://github.com/jawadrao5555-alt/taxnest/commit/2fd6bdf32c65d3527af5b0e474101385df00a022) | Restaurant, Caller and Rider | 0 | 0 | 0 |
| #378 | [ca87b15f3c](https://github.com/jawadrao5555-alt/taxnest/commit/ca87b15f3c1ec04358f263ff9c94abbaa0214b22) | ERP | 1 | 0 | 0 |
| #377 | [73fd862a97](https://github.com/jawadrao5555-alt/taxnest/commit/73fd862a972862783963c348a92a1bd92a88ac94) | ERP | 0 | 0 | 0 |
| #375 | [6369d67581](https://github.com/jawadrao5555-alt/taxnest/commit/6369d675812de7f5802ccea79fba45d162009959) | Apps and distribution | 0 | 0 | 0 |
| #374 | [c3a1f6936e](https://github.com/jawadrao5555-alt/taxnest/commit/c3a1f6936e48f2ffc13acfc27d1977655a8472c3) | Packages and billing | 1 | 0 | 0 |
| #373 | [5b2ba861eb](https://github.com/jawadrao5555-alt/taxnest/commit/5b2ba861ebb2c441d412122fef19a1d7c0654261) | Fiscal and product integrity | 1 | 0 | 0 |
| #338 | [8202a804a7](https://github.com/jawadrao5555-alt/taxnest/commit/8202a804a75e36dba3c168c3f4a21ea80eb7f53b) | Fiscal and product integrity | 1 | 1 | 0 |
| #337 | [cb3bcea0d0](https://github.com/jawadrao5555-alt/taxnest/commit/cb3bcea0d0a3e6a97a0a2d5c665b7fd489a9bff8) | Platform and support | 2 | 1 | 0 |
| #328 | [c182ff8d12](https://github.com/jawadrao5555-alt/taxnest/commit/c182ff8d12a575588555313cbeb7500fbb3eee7a) | Existing holds | 1 | 0 | 0 |
| #321 | [007070b434](https://github.com/jawadrao5555-alt/taxnest/commit/007070b434b1931f773558d8016185ba99cdf466) | Restaurant, Caller and Rider | 1 | 0 | 0 |
| #320 | [cf808cd9ea](https://github.com/jawadrao5555-alt/taxnest/commit/cf808cd9ea0587a2241412968d38a36129a54e4f) | Platform and support | 1 | 0 | 0 |
| #319 | [0c50c289a3](https://github.com/jawadrao5555-alt/taxnest/commit/0c50c289a33d2be60bdb0da610a0ec841f3e9c22) | Platform and support | 1 | 0 | 0 |
| #318 | [7df57ac5de](https://github.com/jawadrao5555-alt/taxnest/commit/7df57ac5de3a3df5140568ab945575741f22a3e7) | Fiscal and product integrity | 1 | 1 | 0 |
| #316 | [681e2645cb](https://github.com/jawadrao5555-alt/taxnest/commit/681e2645cbde404a1f4a282e6f8d9961bf1c70f0) | Packages and billing | 1 | 0 | 0 |
| #314 | [7942b795fb](https://github.com/jawadrao5555-alt/taxnest/commit/7942b795fb16328085c2ba2e3dbe1bb6c40ac070) | ERP | 2 | 0 | 0 |
| #313 | [4ec7c80a4c](https://github.com/jawadrao5555-alt/taxnest/commit/4ec7c80a4c1beac8864ac144c063776e23e3bfeb) | Fiscal and product integrity | 3 | 3 | 2 |
| #301 | [cc20a76742](https://github.com/jawadrao5555-alt/taxnest/commit/cc20a767426717f792a02248c9bd230a9ba09ad9) | Platform and support | 1 | 0 | 0 |
| #266 | [a9dc76e4be](https://github.com/jawadrao5555-alt/taxnest/commit/a9dc76e4bee4edb84972d6e6242a9fb11c48da95) | Fiscal and product integrity | 1 | 1 | 1 |
| #264 | [c4b42f42da](https://github.com/jawadrao5555-alt/taxnest/commit/c4b42f42da76473a3ed71f96b7bfe77eaa2f08ad) | Packages and billing | 1 | 1 | 1 |
| #237 | [ab5c6d6435](https://github.com/jawadrao5555-alt/taxnest/commit/ab5c6d64350f01544bb632800c54b58c9a5460a6) | Existing holds | 8 | 0 | 4 |
| #228 | [c43e312829](https://github.com/jawadrao5555-alt/taxnest/commit/c43e312829645d2e7c05420499a6ab5f0a315651) | Existing holds | 8 | 2 | 1 |
