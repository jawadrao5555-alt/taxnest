# Phase 2 — Preserve offline POS and kitchen orders through restart and reconnect

Extend the existing Local Core modules and tenant switches. Keep current online defaults until each site passes its pilot.

- [x] Extend the real LocalCoreDomain harness to reopen the encrypted store and retry eight held orders in reverse order. Assert identical kitchen job IDs. Run node --test pra-agent/test/local-core-{counter-settle,shared-waiters,internet-cut-harness}.test.js in Bash. This uses synthetic orders and a mock cloud.
- [ ] Inventory counters, waiter devices, LAN printers, pairing and offline permissions. Confirm the store, menu and tax snapshot are usable before showing offline readiness.
- [ ] Use one local authority per outlet with authenticated LAN clients, durable order IDs and version checks. Test two cashiers, table edits, delivery, cash settlement and isolated tenants during a WAN cut.
- [ ] Keep local print intent durable. Distinguish queued, spooler accepted and physically confirmed. Require a tray check for uncertain jobs before labelled reprint.
- [ ] Reconcile exact totals, stock, payments, KOT IDs and callbacks after power loss, lost acknowledgements and reconnect. Respect PRA/FBR reporting rules. Never present a pending fiscal record as accepted.
- [ ] Run the Electron and physical printer tests. Pilot one outlet, then expand. On rollback stop new offline writes, preserve the store and drain or reconcile every outstanding ID.
