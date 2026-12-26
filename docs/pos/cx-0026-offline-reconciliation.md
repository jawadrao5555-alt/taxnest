# CX-0026 · PRA offline reconciliation after #706

Based on protected #709 at e577ad72673b77d37f4e778b3a8d9304f44de4b0. Modern Agent 1.13.67 is a separate candidate. Keep installed 1.13.66 and its per-printer reconciliation intact. No legacy package, notice, production change or field acceptance is included.

## Tested slices

- The original primary branch cashier can add one more of the same printed whole-rupee product after each completed kitchen ticket. Each revision has its own stock reservation, command and delta KOT. The cash path supports an undiscounted zero-tax or inclusive menu line. Recompute tax on the combined menu amount. Never multiply rounded unit tax.
- The shop window in the authenticated snapshot applies to both cashier windows and the encrypted immediate-sale journal. Expiry blocks new work until refresh. Original event replay remains available for reconciliation. A fresh offer blocks a stale full-price cart. This does not grant offline promotional pricing.
- Head-office inventory retains NULL business scope. The signed replay exercises direct stock and checks rollback on duplicate balances. Recipe stock checks retain a separate company balance and avoid duplicate consumption.
- A new assignment card cannot replace an outstanding Rider cash or credit decision. Preserve the original event through restart and reconcile against the recorded receipt.
- An authorized finding for a prior-day unserved rejected Hold survives cancellation and the next trading day for the same device and encrypted journal. Each freeze rechecks the original scope, denial, actor, order and signed chain. Cash, reservations, later revisions and attempted or uncertain paper still block the local proof. The finding cannot acknowledge the rejected original. Each day requires a fresh challenge, proof and preview.
- Same-PC POS 2 uses the primary journal with its own signed cashier authority. Independent PCs must not create a second writer. Delivery Holds still transfer collection online. Signed offer consumption and broader stock parity remain incomplete.

## Acceptance still required

| Cashier journey | Extend the existing implementation | Negative case and evidence required |
|---|---|---|
| Delivery and rider collection | Use PosFulfillment, RestaurantPosController and AgentCoreRestaurantProjector. Preserve service, original contact, assignment revision, branch, charge and responsible collector across Hold, payment and receipt. Keep rider balance separate from cash in the drawer. | Reassign while disconnected, retry a stale collection, restore an uncertain receipt and reconnect twice. One assignment and collection or a visible reconciliation stop. Never synthesize a paid delivery. |
| Recalled edits and delta KOT | Use the original aggregate, revision, line IDs and signed journal. Commit stock deltas, amendment and a kitchen delta identity together. Reuse the existing local print ownership and cloud acknowledgment. | Race Waiter with cashier, stale base, split quantity, interrupted printer callback, restart and re-delivery. Never reissue a complete slip. A new mixed-service bill is prohibited by PosFulfillment. Preserve historical splits without creating another one. |
| POS 2 and multiple restaurant counters | Use the same shop Local Core, actor-bound enrollment and individual session revocation. Preserve the existing immediate-sale limits until the POS 2 device, user, outlet, terminal, stream and lease are validated for every operation. | Two devices claim one table, expire a lease, lose LAN and switch users. One commit, no authority transfer by timeout. Separately test zero recorded branches and an explicit branch. |
| Promotions and advanced stock | Freeze scoped, expiring, verifiable pricing and eligible quantities. Tie recipe version, ingredient and branch stock reservations to one order revision. Retain existing manager decisions and price checks. | Exercise expired or changed offers, mixed taxable and exempt items, stale ingredients, simultaneous last stock, cancellation and duplicate replay. No retrospective repricing, negative stock or silent discount. |
| Final reconciled Day Close | Extend AgentCoreCashDayProjector and the existing shared close engine. Reconcile each writer's original IDs and signed sequence through the cutoff before a single authorized close. Separate parked, rejected, print-uncertain and fiscal-pending states. | Disconnected writer, pending Hold, rider balance, lost ACK, duplicate close, branch mismatch, late replay after retention. No premature final report or recreation of disposed bills. |

## First regression

PosOfflineReplayDayCloseTest exercises two authenticated cashiers on a single branch through the existing invoice POST. Distinct keys arrive out of order. Both are retried before the authorized owner closes the day, then each original is replayed after the next day begins. Verify a single close report, independent invoice numbers, exact payments and unchanged stock, fiscal, print, deletion and replay records.

This tests only the existing server after both original writes have arrived. It grants no offline authority and proves neither a live outage nor a physical upgrade. Keep real devices, driver output at 58 and 80 mm, lost power, regulator acceptance and live owner operations behind separate authorization. Preserve prior journals and avoid any automatic retry of uncertain fiscal or physical outcomes.

## Offline invoice cutoff

PosOfflineCloseCutoff compares a server roster and one frozen original list per writer with actual projected offline invoices. A missing counter, mismatched outlet or attempt, unseen original, or late bill blocks a final decision. The final check must repeat under the close lock. The test supplies synthetic seals and invokes the existing owner endpoint after rechecking. Retry retains one report.

This comparison alone cannot attest disconnection or prevent subsequent writes. Do not accept an HTTP client roster, a heartbeat, an empty cloud queue, elapsed lease or a sequence number alone as a seal. Before activation, bind authenticated journal freeze and membership changes to the same company lock, include pending non-invoice events and all close paths, then release the freeze only after final acknowledgement or audited cancellation.

## Enrolled writer fence in the 1.13.67 candidate

On the first authenticated writer snapshot the encrypted Local Core journal records a stable UUID. The existing snapshot POST enrolls that journal for the outlet's trading date. On a participating date the cloud also counts eligible devices with overlapping lease windows that have yet to send a journal. An expired lease, a new empty store or an empty inbox cannot sign for a missing enrolled journal.

Use Day Close → Freeze counters for close only after staff finish their work. Reconnect each device with its original encrypted profile. The next authenticated snapshot parks new writes for the reviewed day under the local journal lock. The subsequent poll signs the challenge against the exact lease chain after the queue drains. A pending close may await its own report. Rejected events require reconciliation. Refresh and check amounts again before the existing close action. Resume after sync cancels the request under the same authorization and records the actor. Wait for a fresh counter snapshot before entering another bill. Drawer-only counting remains independent.

The additive writer table retains history on rollback. Never downgrade a frozen counter or delete a journal to unblock a close. All-legacy dates have no enrolled roster. Old installations cannot supply a journal proof. Enroll the original profiles online before relying on this protection. A missing historical profile or a rejected original needs manual investigation. End-to-end deployed polling, real devices, a restored backup and simultaneous InnoDB writers still need controlled evidence. No physical, fiscal or installation acceptance follows from the synthetic tests.

## Waiter reconnect and the separate #710 candidate

The paired Waiter reads My Orders and table occupancy from the shop PC while the existing counter scope matches the company, outlet and waiter. A reconnect alone does not transfer authority. On denied scope, retry after restoring the original pairing. A table shift needs the cloud path. Refreshing a list sends no order, settlement, shift or print command.

The following correction applies **only** to [#710 at ff3f673a](https://github.com/jawadrao5555-alt/taxnest/tree/ff3f673a3c290681d0eb3315edb1f6509acb8591). Keep it with the scheduled cash offer matrix when that candidate is realigned. This Waiter change grants no offer authority.

| #710 journey | Evidence and outstanding checks |
|---|---|
| Immediate scheduled cash | AgentCoreSaleDayCloseReplayTest covers one eligible signed product on the primary counter, without inventory or a recipe. The exempt case pays 90. The taxable exclusive case pays 104 including 14 tax. The inclusive and inclusive_card_save configurations pay 90 including 12.41 tax. All payments are cash. The original event replays once after expiry and rejects altered evidence. |
| Unsupported offers | Keep mixed lines, inventory, recipes, held orders, secondary clients, stacked discounts and card payments outside that grant. |
| Cashier and close | The paired client shares the primary journal. Loopback processes exercise lost replies and restart. The owner must reconcile every enrolled writer and original acknowledgment before closing. Verify separate installed PCs, actual key storage, network loss and printer outcomes in the field. |
| Rider and recalled orders | A saved Rider choice still needs authenticated confirmation before dispatch or collection. Only the eligible repeat of the original line has a tested incremental kitchen ticket. Broader edits and disconnected collection remain separate work. |
