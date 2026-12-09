# TaxNest future roadmap V3

**HOLD — planning only. Do not start implementation.**

Start only after the work of **all pre-existing PRs** is complete and its disposition and acceptance are recorded in #403 and the V3 master. This includes the existing bulk and the separately owned Connect work. A green check, a partial landing or the passage of time cannot lift this hold. Sources may remain open for evidence. Count duplicate or superseded work only through its accepted successor. Unresolved holds stay pending. The V3 planning PRs themselves are outside this prerequisite.

Until then keep Draft. No coding, integration into #563 or Connect, Ready transition, release approval, Relay, deployment or announcements. Existing teams continue their previously assigned work. Priority applies only after the hold clears.

## Prior work register

Open PR snapshot on 9 December 2026, before this plan, at main `defc47a2d47a6ad2598548f54649e26ffa64e161`. Reconcile against #403, including any older unmet work omitted from this snapshot. Record successor, accepted SHA, evidence, remaining dependencies and disposition per source. Keep #574, legacy retirement and protected publication restrictions intact. Connect stays with its own team.

#228, #237, #264, #266, #301, #313, #314, #316, #318, #319, #320, #321, #328, #337, #338, #373, #374, #375, #377, #378, #381, #394, #395, #403, #417, #423, #428, #429, #430, #434, #435, #436, #437, #438, #439, #440, #441, #442, #444, #446, #447, #448, #449, #451, #453, #456, #472, #478, #481, #485, #499, #501, #503, #504, #505, #506, #507, #508, #510, #521, #525, #526, #527, #528, #529, #530, #532, #533, #534, #535, #536, #537, #538, #539, #540, #543, #544, #545, #553, #554, #555, #559, #563, #565, #566, #567, #570, #571, #572, #573, #574, #575, #576, #577, #578

## Scope

Items 01–25 extend the original plan. Items 26–35 capture separate additions. These are proposals, not assertions that functionality is missing. Each child targets this planning branch. The master PR description indexes the children.

| ID | Later priority | Area | Proposed improvement | Example acceptance check |
|---|---|---|---|---|
| V3-01 | P1 | Owner ki Aaj ke Kaam screen | Branch comparison, top items, aakhri sync aur har maslay ka zimmedar dikhayein. | Purana data unknown ho. Branch totals authorized detail se milein. |
| V3-02 | P2 | Nuqsan ka jaiza | Waste, missing cost aur ghair wazeh farq alag dikhayein. | Adhoori cost par coverage aaye. Gross ko net profit na kahein. |
| V3-03 | P2 | Purchase suggestion | Lead time, reserved, pending supply aur missed demand se quantity nikalein. | Open order dobara suggest na ho. Purchase manual rahe. |
| V3-04 | P2 | Phansa hua stock | Umar, sell-through aur cost value dikhayein. Seasonal maal alag ho. | Purana magar reserved maal free stock mein na aaye. |
| V3-05 | P2 | Branch transfer | Purchase se pehle branch request, dispatch aur partial receiving dekhein. | 10 bheje, 8 sahi aur 1 damaged mila to 1 pending rahe. |
| V3-06 | P2 | Expiry se supplier credit | Batch ki return deadline se credit milne tak follow-up rakhein. | Expired stock aur pending supplier credit alag rahein. |
| V3-07 | P1 | Udhaar recovery | Due age, disputed raqam, wada aur agla call dikhayein. | Partial payment ke baad sirf baqi raqam due ho. |
| V3-08 | P2 | Staff exceptions | Void, return aur discount ko shift sales ke ratio se dekhein. | Asal bill khule. Kam volume par automatic ilzam ya fine na ho. |
| V3-09 | P1 | Cash milan | Opening, paid in/out, refund aur pehla cash count mehfooz ho. | Cash aur card mix bill mein drawer sirf cash se badle. |
| V3-10 | P0 | Printer aur receipt | 58/80mm, A4/A5, Urdu, station aur driver mismatch ka test. Cloud par silent support wazeh ho. | Chhoti/lambi physical print mein matn poora ho. Blank tail naapain. Unknown driver ko pass na karein. |
| V3-11 | P0 | Offline recovery | Local save, server sync, fiscal jawab aur print ki halat alag ho. | Restart aur retry par aik sale ho. Gum jawab mein original trace ho. |
| V3-12 | P3 | QR aur kiosk | Table, notes, modifiers, combos aur sold-out check. Kiosk demand par. | Double tap se aik order ho. Badli qeemat dobara confirm ho. |
| V3-13 | P3 | Apna online store | Company ka menu, branch availability, delivery area aur pickup waqt. | Band branch ka order na lage. Customer sahi store dekhe. |
| V3-14 | P3 | Courier COD | Manifest, tracking, returns, fee aur remittance milayein. | 10,000 mein 500 fee aur 9,000 receipt par 500 baqi ho. |
| V3-15 | P3 | Loyalty aur digital receipt | Points, return reversal, receipt aur consent wali offers alag rakhein. | Reprint se points dobara na banein. Opt-out par offer na jaye. |
| V3-16 | P2 | Recipe variance | Recipe, count, waste, portions aur transfer se khapat milayein. | 14 kg actual, 12 expected aur 0.5 waste par 1.5 review ho. |
| V3-17 | P2 | Menu margin | Popularity, packaging aur channel fee ke baad fi item bachat. | Naya rate purani sale ka margin na badle. |
| V3-18 | P2 | Kitchen ka waqt | Station, order change, ready aur handover time alag naapein. | Sirf badli lines sahi station ko jayein. Cancelled ka waqt alag ho. |
| V3-19 | P3 | Guest house | Safai, inspection, split folio aur desk se room status ka farq. | Unresolved room auto allot na ho. Split se kul bill na badle. |
| V3-20 | P3 | Distribution routes | Route, booking, partial delivery, return aur recovery jorein. | Offline booking replay par stock dobara kam na ho. |
| V3-21 | P3 | HR attendance | Mobile aur biometric milayein. Company ki effective policy lagayein. | Late sync par double absence ya deduction na ho. |
| V3-22 | P3 | Lab tracking | Sample, pending worklist, review aur authorized report ka rabta. | Correction ke baad pehla version mehfooz aur doosri company se juda ho. |
| V3-23 | P1 | Purana data lana | Excel mapping, preview, opening totals aur batch reversal. | Wahi file do baar lane se opening ya customer duplicate na ho. |
| V3-24 | P1 | Consultant month close | Sales, tax, accounts aur receipts ka milan. Excel aur correction history. | Late entry ka version farq nazar aaye. Koi automatic filing na ho. |
| V3-25 | P4 | AI se sawal jawab | Sirf authorized reports par Urdu jawab, waqt aur source link. | Adhoore data par had bataye. Koi posting na kare. |
| V3-26 | P1 | Tez counter billing | Barcode aliases, Roman Urdu search, favourites aur cashier shortcuts. | Milte naam mein sahi item chunay. 20 sample bills ka waqt aur ghaltiyan naapain. |
| V3-27 | P2 | Size, rang aur pack | Har variant ka barcode, rate aur stock. Piece, box aur batch ka rishta. | 12 ka box bechne par 12 pieces kam hon. Doosra rang mutasir na ho. |
| V3-28 | P2 | Branches mein customer pehchan | Ijazat wali branches mein aik profile, history aur controlled exchange. | Shared phone par khud merge na ho. Alag company ka balance na khule. |
| V3-29 | P1 | Branch kharchay aur net nateeja | Voucher, expense head, branch aur cost allocation jorein. | Cash expense aik dafa gina jaye. Adhoore kharchon par net provisional ho. |
| V3-30 | P3 | Tamam orders aur pickup | Counter, QR, web aur ijazat yafta partners aik queue mein. Reserve se collection tak status. | Same external ID retry par aik order. Cancellation stock aik martaba chhore. |
| V3-31 | P2 | Rozana chhoti stock ginti | High-value items ka rotating count, cutoff aur recount. | Count ke darmiyan sale ko shortage na samjhein. |
| V3-32 | P2 | Supplier receiving aur quality | PO ke muqable mein received, short, damaged, accepted aur credit record karein. | Rejected maal saleable na ho. Partial delivery ka PO khula rahe. |
| V3-33 | P1 | Category ke mutabiq pehla bill | Retail, restaurant, pharmacy ya hotel setup, sample bill aur hardware checklist. | Sample live totals mein na aaye. Existing settings na badlein. |
| V3-34 | P0 | Support reference aur follow-up | Masked reference, app version, error stage, zimmedar aur resolution. Repeat alerts jorein. | Wahi masla aik khula kaam ho. Logs mein secrets ya private data na aaye. |
| V3-35 | P1 | Role aur approval ka jaiza | Cashier, manager aur franchise ki effective permissions preview aur audit history. | Badla cart purani approval par pass na ho. Doosri branch ka data na dikhe. |

## After the prerequisite is met

Compare each item with then-current main, accepted source changes and outstanding restrictions. Record existing coverage, unique gap, dependencies, responsible maintainer, test evidence and rollback. Reuse verified work. Do not replay migrations, fiscal activity, customer notices or transactions. Preserve tenant and branch separation, existing settings and old clients. Use synthetic fixtures, regression tests and independent device evidence where needed. Follow AGENTS.md and protected owner release rules. Planning checks do not certify implementation.
