# Admin Live Ops coverage review

6 December 2026. Source review against main 18bf12cc and redacted report observations. No production session or hardware test. Tracks #319 and #403.

## Daily Ops as the starting point

Select Pakistan dates once. The report shows eligible and listed shop counts, prioritises flagged shops, and separates the current system snapshot from business dates. Expand a shop to see dated receipts and available saved closing amounts, then open an existing gated diagnostic with the same shop and dates. Exact invoice lookup still requires a reference and follows its own lookup semantics. Specialist operations remain available. Cards are limited to configured products and the existing company cap.

Slow request samples cover the whole host. The reader checks the dated Laravel file and next-day gzip rotation, newest dates first, with an 8 MiB decompressed budget and a half-second soft deadline. Only counts, maximum duration and HTTP 5xx counts leave the reader. GET print polling is separate. Missing history, a partial scan and a recorded sample cannot guarantee availability. No shell commands or new privileges.

## Diagnostic menu

| Operation | Evidence and work remaining |
|---|---|
| DAILY_OPS | This change compares retained completed rows and saved closes by day. Add pagination for omitted shops and align independently capped lists. |
| COMPANY_DIAGNOSTIC | This change shows dated receipt counts, bill entries and amounts. Add per-receipt allocation, partial payments, reversals and unresolved balances. Separate current device state from historical events. |
| BILLING_SUMMARY | Counts retained completed rows. Add saved close comparison here too, with gross, returns, discounts, net and payment splits. |
| BILLING_BY_COMPANY | Show the same distinction per branch and company. Disclose capped totals and provide pagination. |
| PROBLEMATIC_COMPANIES | Separate no retained rows, saved sales, no activity and unavailable evidence. Avoid treating zero as proof of no business. |
| COMPANY_HEALTH | Label observation time. Link historical settings and outages only where retained. |
| SERVER_HEALTH | Add protected time series for boots, service interruptions, probe gaps, resource saturation and queue delay. Show unavailable when history is missing. |
| PRA_HEALTH | Company invoice samples now use the same completed business-date query as counts. Label separately timed logs and distinguish disabled reporting, no eligible work and confirmed submissions. |
| AGENT_HEALTH | Show installed vs target version, last heartbeat, failed update stage, local outbox age and reconnect history per terminal. |
| PRINTER_HEALTH | Trace KOT creation, claim, fetch and confirmation separately. Distinguish unknown physical outcome. Never auto-reprint an uncertain job. Show omitted attempts. |
| ERROR_SUMMARY | Company print errors now follow the requested dates. Separate latest update telemetry and rolling log samples. Group repeated incidents and expose coverage. |
| INVOICE_DIAGNOSTIC | Keep exact company and reference matching. Link saved calculations to order, payment, receipt and print history with redaction. |

## Next acceptance work

1. Reconcile delivery review, assignment, dashboard and shop cash by the same company, branch, permissions, filters and observation time. Show overlapping sets and exclusion reasons. Verify 97 eligible, 50 received, 47 left and a separate mixed case where only 10 qualify. Receipt entries can repeat. Never infer historical membership from current rows alone.
2. Preserve evidence before normal retention removes it, subject to approved retention policy. Show unavailable periods and distinguish business date from event time. Separate expected cash from counted cash.
3. Give recent diagnostics a gated, redacted history view and a scoped export. Keep proposal, approval, execution and verification separate. Display queued commands, expiry, outcomes and audit references.
4. Apply consistent date, coverage and product identity labels to FBR reconciliation, DI invoices, ERP and product reports. Verify isolation and authorization across every drill-down.
5. Compare outages with deployment times and independent probes. Extend polling separation to additional verified endpoints. Provider-side events and physical printer outcomes require independent evidence.

Rollback this increment through the protected code release path. No schema, credential, receipt, access or retention change. Keep historical diagnostic records. Verify current and historical views on mobile and desktop before release.
