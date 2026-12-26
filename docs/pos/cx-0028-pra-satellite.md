# CX-0028 · Restaurant continuity after #707

The matrix below describes the frozen #710 candidate. The local integration study is separate. See [the approved rehearsal](approved-pra-rehearsal.md) for its narrower workflow conditions and outstanding evidence.

Aligned with the protected #707 squash ad93da86 after production callback and public 1.13.67 verification. Modern candidate 1.13.68 only. No legacy publication.

| Journey | Acceptance before rollout |
| --- | --- |
| Dedicated secondary | Enroll one client PC online for one cashier and drawer. Only the primary owns the encrypted journal, stock, kitchen jobs and settlement. Collect each outage row below separately. |
| Rider | Require an authorized original and one collector. Prove disconnected dispatch, collection, competing reassignment and receipt recovery without creating a second bill. |
| Scheduled offer | Primary immediate cash only, one signed product line without inventory or a recipe. Verify exempt, exclusive and inclusive totals against the cases below. |
| Recalled edits | Bind the original lines, revision, recipe and stock to each kitchen delta. Resolve conflicts before taking cash. |
| Close | Reconcile all new origins before a signed freeze, one owner preview and one report. |

Use synthetic records only. Physical outlet, printer, installed client, operating system key storage and fiscal acceptance remain separate. Never reissue an uncertain print or payment. Retain all original journal data for rollback.

## Outage evidence required before rollout

All field rows are **pending**. Use synthetic orders only. Record both installed builds, outlet, drawer, masked cashier and journal identifiers, outage and restart times, original order and payment IDs, KOT job ID, and final acknowledgment and report counts. Never record credentials or pairing invitations.

| Failure point | Expected behavior and evidence to retain |
| --- | --- |
| WAN down, LAN and primary reachable | With valid pre-enrollment, use the secondary to hold and settle an eligible order for cash. Show local confirmation without waiting for internet, one primary journal, one kitchen job and one pending payment. Restore WAN. Verify the same originals synchronize once. |
| Primary unreachable or LAN down after durable Hold, before acknowledgment | Stop the client workflow. No fallback writer, replacement order or repeat KOT. Reconnect to the original primary profile after restart. Match the open order and its one kitchen job. Resolve any uncertain paper outcome before proceeding. |
| Primary unreachable or LAN down after durable cash save, before acknowledgment | The secondary must block new writes and treat the payment as uncertain. Do not collect again, reprint, issue another KOT or promote a writer. Restore the original primary and client profiles. Match the settled order and original payment reference. Verify one payment and one KOT job. |
| Reconciliation after either outage | Recover the original acknowledgments, including any pending kitchen result. Check one stock effect per sold quantity and one cash posting after settlement. Day Close must stay blocked while an enrolled writer is outstanding. After reconciliation, verify one signed freeze, fresh owner review and one final report. |

Local evidence is split across tests. `pra-agent/test/cashier-lan.test.js` stops the loopback TLS listener after a durable Hold or cash commit and before the reply on outlets 0 and 7. The secondary stays blocked. After restart, the original Hold is open with one queued KOT and no sale, or the original cash sale is settled with one queued KOT. Duplicate submissions are automated idempotency probes only. `PosOfflineReplayDayCloseTest::test_lan_cashier_replay_seals_only_after_original_cash_ack_and_closes_once` separately verifies cloud replay and close. A continuous test from listener failure through server reconciliation and final close remains outstanding. Abrupt host power loss, actual network partitions and physical paper counts remain unverified.

## Dedicated cashier test path

The current candidate supports one dedicated client PC for one cashier and drawer. Both installations require valid company enrollment, Offline Mode and a positive Local Core heartbeat. Use a fresh client with no existing counter journal or open POS. On the primary sign in as the restaurant POS admin, enable LAN TLS and obtain the current authenticated snapshot. In the Agent LAN panel, open **Pair one extra restaurant cashier PC**, specify the host drawer ID if required, then **Create invitation**. Transfer the private invitation directly. Never paste it into a support ticket. On the client select **Use this PC only as cashier client**, open POS and sign in online with the separate cashier account within three minutes.

The signed-in host must stay open and reachable on LAN. Only the primary writes the journal. The client uses the restricted Hold and cash interface for dine-in or takeaway. No independent till, offline enrollment, guest draft recovery, card authorization or provider acceptance. After WAN loss check the original under Held Orders and recent local cash sales. Never re-enter an uncertain sale. A confirmed local save can still be pending sync. Revoke host access to stop the client immediately. Cloud role changes take effect on authenticated recheck or lease expiry. Re-enrollment is deliberately gated by existing writer leases. Do not reuse a client as a standalone writer or remove the app profile.

The additive lease migration preserves client and ticket bindings during rollback. Before reverting application code stop paired counters, reconcile original events and kitchen outcomes, revoke access, and let outstanding grants expire. Retain all journal files. Reverting to an older cloud cannot enforce the new client fence.

Two Node processes exercise TLS over loopback, encrypted Local Core, Desktop IPC, the POS page builders and browser adapter. They use synthetic authentication responses and key storage. A second test passes the Agent’s actual enrollment headers through the Laravel endpoint and returns the issued grants. It drives takeaway Hold, one simulated KOT, cash and two identical sync batches through a real snapshot and cloud projectors. On each outlet type, the final report stays blocked before reconciliation. After the primary restarts and receives the original acknowledgements it seals once. The owner closes once with Rs 270 cash, Rs 251.38 net and Rs 18.62 tax. Each product loses one unit. See PosOfflineReplayDayCloseTest and cashier-lan.test.js.

Installed Electron login, actual key storage and LAN, hardware, paper and live reporting remain unverified. Neither test contacts a provider.


## Scheduled cash offer boundary

A primary enrolled counter may settle one eligible signed catalogue product (exempt, tax-inclusive or tax-exclusive) for cash without inventory or a recipe. The amount after the scheduled discount must be positive and in whole rupees. The authenticated journal receives a server-signed price tied to the device, actor, company, outlet and lease. The Agent compares the displayed offer against this record using its own clock. The server checks the original event time, lease, product, quantity and amount before posting. A lost acknowledgement reuses the original ID. Changes in authority, product or reporting require reconciliation. Never re-enter an uncertain sale.

The synthetic fixture in `AgentCoreSaleDayCloseReplayTest::test_scoped_snapshot_offer_posts_one_cash_receipt_after_offer_end_and_rejects_tampering` uses one product line, two units at Rs 50 and a 10% scheduled discount. Its configured cash rate is 16%. The following are observed replay amounts in rupees, not a rate prescription or provider acceptance.

| Immediate primary cash case | Recorded net | Recorded tax | Cash |
| --- | ---: | ---: | ---: |
| Exempt | 90.00 | 0.00 | 90.00 |
| Tax exclusive | 90.00 | 14.00 | 104.00 |
| Tax inclusive | 77.59 | 12.41 | 90.00 |
| Inclusive with `inclusive_card_save`, paid in cash | 77.59 | 12.41 | 90.00 |

Verify the same transaction and single payment on replay after expiry. Reject altered lease, scope, price, discount, quantity, tax or timing evidence.

Mixed, stock or recipe-backed offers, secondary clients, discounts on top of an offer and held restaurant offers remain unavailable offline. No fiscal acceptance, offline card authority or customer rollout is implied.
