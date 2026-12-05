# Migration — Retire taxnest.com.pk gradually while preserving mail, orders and installed clients

Target taxnest.pk for all new installs, public links, APIs and mail. Keep the legacy bridge and registration during verification. This PR does not switch DNS or remove any client route.

- [x] On 5 December 2026 public DNS showed both apex names on the same VPS. Legacy MX was 0 . (rejects inbound delivery even if forwarding rules exist). New MX points at mail.taxnest.pk. SPF and monitoring-only DMARC were published. Confirm DKIM and real delivery separately.
- [x] Preserve the ACME directory rewrite exception in the bridge installer. The live certificate was renewed earlier. Public checks returned 308 to the canonical homepage and 200 for both legacy POS login names.
- [x] Add a private aggregate log reader. Pipe each rotated Apache combined legacy access log into python3 scripts/ops/legacy-traffic.py after decompression. Keep time windows locally. Empty or malformed coverage fails closed. Generic traffic and missing devices require investigation even with zero observed writes.
- [ ] Save both authoritative zones, TTLs, Apache config, mailboxes, aliases, certificates and client versions privately. Verify the HostCry archive and isolated DB/mail restore. Record rollback ownership and renewal dates.
- [ ] Verify new mailbox delivery, replies, bounce handling, SPF/DKIM alignment and DMARC. Inventory old recipients before deciding on temporary mail routing. Do not assume aliases receive mail with Null MX.
- [ ] Inventory Desktop, Rider, Caller, Waiter, PWA, DI integrations, callbacks, app updates and bookmarks. Move one outlet at a time. Reconcile browser-origin storage, unsent bills, KOT, cash and callbacks before changing hostname. Never clear old storage or redirect API POSTs blindly.
- [ ] Verify each device on the new origin, including dormant counters when they return. Compare aggregate traffic and reconcile one real transaction per pilot. Restore the previous endpoint if errors increase, without submitting again.
- [ ] Only retire compatibility routes after all dependencies are accounted for, mail and restores pass and a representative traffic window is clear. Preserve domain ownership and HTTPS redirects for residual links. Update the Phase 1 probe expectations at cutover. Record final evidence before closing.
