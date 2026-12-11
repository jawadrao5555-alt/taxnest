# Phase 2 — Preserve offline POS and kitchen orders through restart and reconnect

Extend the existing Local Core modules and tenant switches. Keep current online defaults until each site passes its pilot.

- [x] Extend the real LocalCoreDomain harness to reopen the encrypted store and retry eight held orders in reverse order. Assert identical kitchen job IDs. Run node --test pra-agent/test/local-core-{counter-settle,shared-waiters,internet-cut-harness}.test.js in Bash. This uses synthetic orders and a mock cloud.
- [ ] Inventory counters, waiter devices, LAN printers, pairing and offline permissions. Confirm the store, menu and tax snapshot are usable before showing offline readiness.
- [ ] Use one local authority per outlet with authenticated LAN clients, durable order IDs and version checks. Test two cashiers, table edits, delivery, cash settlement and isolated tenants during a WAN cut.
- [ ] Keep local print intent durable. Distinguish queued, spooler accepted and physically confirmed. Require a tray check for uncertain jobs before labelled reprint.
- [ ] Reconcile exact totals, stock, payments, KOT IDs and callbacks after power loss, lost acknowledgements and reconnect. Respect PRA/FBR reporting rules. Never present a pending fiscal record as accepted.
- [ ] Run the Electron and physical printer tests. Pilot one outlet, then expand. On rollback stop new offline writes, preserve the store and drain or reconcile every outstanding ID.

## 11 December 2026 checkpoint

The Local Core tests exercise two cashiers, waiter permissions, table changes, encrypted reopen, partial acknowledgement and stable kitchen job IDs. The Laravel event endpoint returns a result and a separate rejection entry for the same rejected event. The Agent accepts that matching pair, retains the reason and continues to the next event. Conflicting results leave the original range queued for review or retry.

The Windows PR checks build a disposable installer, exercise pairing and interrupted-update recovery, and read the runner spooler without printing. The Linux Electron checks cover receipt rendering and reconnect. Neither run provides a shop’s printed slip. Keep the release in Draft until an authorized outlet checks its actual counters, Windows queues, paper output, stock, cash and fiscal statuses across loss of power or network. On rollback, stop new offline writes and retain the encrypted store until each outstanding ID is drained or reconciled.

### Announcement review

The proposed PRA restaurant notice is held for owner review after a verified Agent release and outlet pilot. It covers waiter pairing and kitchen slips for restaurants, including food outlets that use the restaurant counter inside a hotel. Room-only hotels are outside that audience. If a shared print-history change also merits an FBR POS notice, review that audience and its wording separately. This draft does not announce printer readiness, ship an installer or change a company’s offline setting.
