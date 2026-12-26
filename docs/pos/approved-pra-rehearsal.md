# PRA offline workflows under local rehearsal

The first batch at `608df9d` follows the matrix below. The separate follow-up extends it under the conditions in the last section. This study combines the preserved #710 and #755 source with the #754 reader and local fixes. It has no installer or production activation. The field checks in [CX-0028](cx-0028-pra-satellite.md) still apply.

| Workflow | What can continue during WAN loss | What must stop |
| --- | --- | --- |
| Paired tills | Issue a separate online invitation from **Pair a restaurant cashier PC** for each approved cashier, client and drawer. Two dedicated clients can hold and settle their own cash orders through one reachable primary. | Reuse of the same drawer, account or device, a closed drawer, an exceeded plan limit, and work after lease expiry. Without numbered drawers only one client is supported. LAN or primary loss leaves the original primary as the only writer. |
| Scheduled stock offers | A company administrator reserves exact product lots while connected. A refreshed signed snapshot allows immediate primary cash checkout of multiple eligible tax-exempt products with exclusive pricing. Each lot is used in full once. | Recipes, partial lots, taxable inventory, regular-price mixes, held and satellite offers. Do not allocate against an independent disconnected writer or unresolved kitchen consumption. Existing single non-stock cash coverage remains separate. |
| Kitchen correction | An authorized primary administrator confirms the kitchen has not prepared the second of two identical portions. Held Orders records the reduction against the original revision and sends one correction ticket. Keep both units reserved until cash settlement after both print acknowledgments. | Prepared, unknown, previously edited, promotional or recipe portions. Never use whole cancellation after kitchen handoff to restore stock. Follow the existing kitchen review and waste procedures. |
| Rider | The assigned on-duty rider reserves one already submitted original cash delivery online. The same session can record departure and full collection within the eight-hour window and retry the original on reconnect. | Reassignment, partial cash, credit, another session, unsubmitted bills and additional collection. Unresolved claims block close. Expiration alone cannot prove no money changed hands. |

## Reconciliation and recovery

Keep original profiles, encrypted journals, allocation records, payment identities, rider outbox and signed receipts through recovery. Reopen the original order after any lost acknowledgment. Reconcile all writers and pending rider receipts before finalizing one reviewed report. Never repeat collection, handoff or printing to compensate for a missing acknowledgment. Reverting code is safe only after all outstanding grants, receipts and lots have been reconciled. Retain audit data and avoid destructive migration rollback.

Physical paired PCs, Windows restart, secure key storage, kitchen transport, Android build/device behavior, fiscal acceptance and a lost-phone reconciliation path still require separate evidence. Synthetic tests do not authorize these operations.

## Local regression evidence

- Frozen #710 restored the kitchen ingredient from 9 to 10 after whole cancellation of a printed ticket. Its cloud projector denied an ordinary printed-line replacement and accepted whole cancellation. The revised tests deny the cancellation on both sides. A queued or claimed handoff also stays protected.
- In the two-portion test the starting balance is 20. Availability remains 18 after a lost correction acknowledgment, restart, duplicate retry and the second print. The administrator's recorded confirmation plus validated cash settlement releases one unused unit. Final inventory is 19, with one Rs 151 payment, an original and a correction ticket.
- The signed offer case starts with 15 units across three products. Three lots of two leave 9 available. The sale uses two lots and collects Rs 180 once. An authenticated freeze, journal proof and reviewed report return only the third lot. A second close leaves 11 available.
- The primary records a Rs 540 cash count through the local cash API while offline. After restart the six order, KOT and payment events must reconcile before the writer can seal. The remaining close event stays queued until owner review. The owner supplies the observed count during review. The original close then receives its acknowledgment. This does not demonstrate automatic transfer of a cash count to the review form.

See PosOfflineReplayDayCloseTest, AgentCoreRestaurantProjectorTest, AgentCoreSaleDayCloseReplayTest and the Agent tests for the exact fixtures. The Rider tests use server controllers directly. The Android reservation uses the existing app-private preference store. Lost or expired reservations must remain blocked until reviewed. There is no automatic release.

## Separate follow-up to 608df9d

- **Primary cash sale.** Reserve each product online and refresh the original journal. New signed partial grants cap cumulative units across cash receipts. Earlier exact grants stay exact. A regular-price companion needs a separate signed lot and at least one discounted line on the same bill. Cash tax uses the existing shop mode and rate on the taxable basket. Third Schedule, non-whole-rupee net prices, credit, and secondary or held offer checkout stay excluded.
- **Recipe stock.** Allocation reserves each active base-unit recipe component against both the company and outlet balances. The receipt carries the signed parts and versions. A changed recipe or insufficient balance requires review. At close only unused quantities return. For two synthetic Rs 204 sales against lots of five, each receipt uses two units per product. The fifth unit returns once, including 0.25 L for the recipe. The ordinary inventory service records the sales.
- **Kitchen.** One authorized reduction can leave one or more of 2–199 original identical portions. Require explicit kitchen confirmation of the unprepared quantity. Preserve the original and one correction ticket, and keep every unit reserved until both acknowledgments and cash settlement by the original operator on the original device. Recipe and promotional corrections, substitutions, further edits, and full cancellation after handoff remain blocked.
- **Lost phone.** After the original capture window expires, an authorized administrator may use the delivery board to enter the original handover receipt reference and confirm full counted cash from the assigned rider. Preserve the original claim and settle once. Never collect again. Missing or uncertain cash remains unresolved and blocks Day Close. The later no-cash rule below applies only with explicit evidence.

Retain both the rider handover audit and lot debit history through rollback. Reconcile outstanding reservations, including partial lots, before changing software versions. No physical, provider or installer acceptance is recorded here.

## Kitchen and Rider handoff after dfbad0e

This checklist supersedes the historical exclusions above only for the listed cases.

### Verified with synthetic inputs

- [x] A primary administrator can reduce a single printed recipe line after confirming the unused portions. Five to two retains the original recipe versions, includes the configured waste and settles once for Rs 302 with Rs 41.66 tax.
- [x] Whole cancellation requires an unpaid single-line branch takeaway, original operator and device, reason, explicit zero preparation, a separate stop ticket and confirmation of kitchen receipt. Keep the original order and both tickets. Release availability only through reconciliation. An empty day seals the writer without creating an invoice report.
- [x] An expired Rider claim can be retired by a company owner or authorized manager with a no-cash attestation, documented evidence reference and reason. Retain the original claim and delivery. Uncertain collection stays on hold.
- [x] A same-item addition requires its own durable acknowledgement. Restart can resume only a claim interrupted before transport. After uncertain dispatch or lost acknowledgement, retain stock and block another addition and payment. In Kitchen attention, record the exact received slip only with authorized evidence. That record alone cannot authorize settlement, release inventory or reprint.

### Signed held offers and substitutions after owner approval

These cases supersede the historical exclusions above for one takeaway product on the original primary counter. The company administrator must have the correction permission, active lease, same journal and a verified head office or numbered outlet. Online allocation and a refreshed authenticated catalog must precede disconnection. No rate or new fiscal exemption is introduced.

- [x] **Hold and pay.** An allocated promotional lot with a signed partial grant keeps its original quantity and discount after the offer expires. A change must still qualify at edit time. A new immediate sale cannot spend the held quantity.
- [x] **Reduce or substitute once.** Confirm the affected portions are unprepared. Retain the original line and KOT. A reduction requires a positive remainder. A same-quantity replacement needs its own current signed product, recipe, price and tax allocation. Retain the kitchen note.
- [x] **Check both tickets.** Keep both allocations until the stop and replacement each have an acknowledgement and the authorized operator confirms kitchen receipt. On interrupted transport, check the exact ticket with the kitchen and record its receipt reference after restart. Do not retry uncertain dispatch. Missing evidence blocks settlement.
- [x] **Local evidence.** At outlets 0 and 7, the synthetic cart of two Rs 50 items with 10% off and 16% exclusive tax settles once at Rs 104, or Rs 52 for one item. Two Rs 100 replacements settle once at Rs 209. The recipe consumes 0.5 L out of 1.25 L after unused stock is released. The Day Close release test supplies a synthetic sealed writer. It does not demonstrate a physical end-of-day close.
- [x] **Deny outside scope.** Paired tills, changed operators or leases, mixed held carts, prepared or uncertain portions, missing or expired edit grants, repeated changes, non-whole-rupee net amounts, Third Schedule and non-cash settlement stay excluded. An expired lease still needs reconciliation even for a valid original hold.

The local checks are in `CounterHeldAllocationReplayTest`, `AgentCoreSaleDayCloseReplayTest`, `held-stock-offer.test.js` and `held-promotional-cashier.test.js`. The Agent checks the authenticated catalog and journal. Server replay verifies signed terms. Run them together with the migration in place.

### Head-office stock and reconciliation

- [x] The head-office lease and writer use the explicit string `0` on the wire. Only an eligible company with no branches and an unassigned administrator can obtain the head-office allocation. Business stock and transaction rows keep a company-scoped NULL branch. No synthetic branch is created.
- [x] Each product or recipe ingredient needs exactly one matching local balance. Missing or ambiguous balances, including a company ingredient total without an outlet row, must be reconciled. Never allocate from the total alone. A new branch, foreign lease, wrong journal or other tenant requires review.
- [x] Two synthetic immediate cash sales with a promotional product and a regular recipe product replay through the head-office counter. The standard Day Close request, signed freeze, preview and duplicate close checks leave Rs 408 cash, Rs 28 tax and 0.25 L unused. The held-order scenarios separately exercise the release service.

### Mixed takeaway holds and explicit cashier assignments

These local cases supersede the earlier single-product and paired-cashier exclusions only for the following grants.

- [x] Reserve each distinct product separately while online. Refresh the authenticated catalog. Each line needs its own signed basket terms, price, tax, portion limit, lot and any recipe components. At least one promotion must apply. The serialized lines must fit 6 KiB. Older single-product grants cannot authorize a mixed basket.
- [x] The original primary administrator may reduce one selected line to a positive quantity or replace it at the same quantity after confirming unused portions. Recheck every line at edit time. An unchanged order retains its original discount. Keep both lots reserved through uncertain kitchen outcomes. Resolve each missing ticket separately on the primary with evidence before payment.
- [x] At outlets 0 and 7, adding an exempt Rs 50 line to the preceding example gives Rs 154 unchanged, Rs 102 reduced and Rs 259 after substitution. Exclusive tax is Rs 14, Rs 7 and Rs 29 respectively.
- [x] To delegate, the administrator explicitly chooses and confirms the approved paired cashier, device and drawer when reserving each lot. Refresh before disconnecting. Only that cashier may hold and collect once through the reachable primary. Printing and receipt evidence stay on the primary. No delegated corrections, reassignment, cross-device payment, standalone immediate redemption or second writer.
- [x] A revoked cashier lease at replay requires reconciliation. Leave payment unacknowledged and reservations intact. An isolated primary cannot learn about a remote revocation until reconnection. Existing lease expiry still applies locally.
- [ ] Before integration apply the nullable delegate lease migration. Preserve old lot records. Rehearse actual paired PCs and numbered drawers, concurrent database contention, uncertain paper outcomes and a complete physical close separately.

### Release and field evidence outstanding

- [ ] Rebase and run hosted checks on the coordinated exact head after confirming dependencies. No installer or production activation is included.
- [ ] Confirm real kitchen paper and transport outcomes, separate enrolled PCs, LAN and primary loss, Windows and Android restart, concurrent database writes, and fiscal/provider acceptance separately. See [CX-0028](cx-0028-pra-satellite.md).
- [ ] Before rollback reconcile outstanding tickets, inventory, writer journals and claims. Preserve all acknowledgement and Rider audit records.
