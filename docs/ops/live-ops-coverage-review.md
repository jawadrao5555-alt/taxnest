# Admin Live Ops coverage review

6 December 2026. Source review against main 18bf12cc and redacted report observations. No production session or hardware test. Tracks #319 and #403.

## 9 December 2026 focused follow-up

The five-minute collector now persists its first retained slot in the system settings table. A deployment does not rewrite that marker. Daily coverage counts only completed slots at or after that start; earlier finished slots are a separate unavailable-history number. For example, a first retained 08:15 PKT reading viewed at 08:23 is 1/1 post-start coverage with 99 earlier unavailable slots, not 99 missed readings. Healthy state changes may still collapse into one event line, so coverage is calculated from retained slot keys rather than event-row count. Cache loss after the marker remains an explicit post-start gap; the marker does not invent missing samples or backfill history.

Admin-wide specialist FBR POS and DI sources that require a company adapter are labelled “Company check”. They link to the authorized product/company directory, explain why no global result exists, and are not counted as fiscal failures. Missing schema, a read error and a source skipped by the request time budget remain “No Data”. A recorded event still does not prove provider acceptance.

The Daily Ops result now starts with three readable columns: working checks, attention/evidence gaps and owner next checks. Every card includes a word status, verification time, source and detail link; the legend includes Healthy, Attention, Down, Stale, No Data, Not Applicable and Reporting OFF. Date/product/company/branch navigation stays tenant-scoped. Product diagnostics add a company-owned counter selector with Agent version, signal age, assigned printer and last retained print attempt. It does not claim that paper printed.

Relevant work from #553–#555 was compared rather than copied wholesale. Existing Agent/printer telemetry and local probe history are reused through current main; backup success, isolated restore and off-host alert delivery stay separate Unverified blockers because this report has no independent proof. #554 offline-continuity code does not make a retained queue healthy by itself. #555 rehearsal scripts are not treated as a successful restore event.

## Daily Ops as the starting point

Select Pakistan dates once. The report shows eligible and listed shop counts, prioritises flagged shops, and separates the current system snapshot from business dates. Expand a shop to see dated receipts and available saved closing amounts, then open an existing gated diagnostic with the same shop and dates. Settlement evidence now labels allocation entries (bills that received cash) separately from the receipt's fully-settled bill count. It also discloses undated PRA receipts and an unavailable or bounded allocation history instead of treating those gaps as zero. A second bounded drill-down shows at most 200 retained dated PRA receipts across the selected diagnostic scope: numeric receipt ID/time, safe receipt kind, branch ID where retained, amount, allocation count, fully-settled count, partial status and outstanding-after. New receipts also retain a bounded immutable snapshot of open and selected bill counts in the tenant, panel, actor branch/stream and optional date/reference scope used at receipt creation. Legacy rows explicitly remain unavailable; history is never reconstructed. Literal references, customer data and bill identifiers are not copied into this snapshot. For retained rider IDs, the same bounded sample shows the newest timestamped `outstanding_after` event per rider and day. That field is the whole rider khata immediately after that receipt; it is neither a current value nor a branch balance. Undated rider events stay separate. Branch balance is explicit unavailable because a receipt branch ID does not change the meaning of the rider-level after-balance field. It never includes notes, staff or customer details. A later dashboard count is still a different current scope and is never presented as historical receipt evidence. Exact invoice lookup still requires a reference and follows its own lookup semantics. Specialist operations remain available. Cards are limited to configured products and the existing company cap.

Slow request samples cover the whole host. The reader checks the dated Laravel file and next-day gzip rotation, newest dates first, with an 8 MiB decompressed budget and a half-second soft deadline. Only counts, maximum duration and HTTP 5xx counts leave the reader. GET print polling is separate. Missing history, a partial scan and a recorded sample cannot guarantee availability. No shell commands or new privileges.

## Diagnostic menu

| Operation | Evidence and work remaining |
|---|---|
| DAILY_OPS | This change compares retained completed rows and saved closes by day. Add pagination for omitted shops and align independently capped lists. |
| COMPANY_DIAGNOSTIC | This change shows dated receipt counts, bounded allocation-entry totals, fully-settled bill counts, amounts, undated-receipt gaps and a redacted 200-row per-receipt drill-down. It also shows the latest retained timestamped whole-rider after-balance event per rider/day within that bounded sample. It does not claim a current balance, and branch balance remains unavailable because no authoritative branch-level after-balance is retained. POS cash receipts do not retain a supported immutable reversal event source, so reversal evidence is explicitly unavailable; a returned or later-changed bill is not inferred as a reversal. Add an approved immutable reversal chain and branch-level balance snapshots before making those claims. Do not reconstruct an original UI selection or historical open total when no immutable snapshot exists. Separate current device state from historical events. |
| BILLING_SUMMARY | Whole-scope completed-row totals are calculated separately from bounded company detail, truncated detail is explicit, and positive-stored credit notes are separated as sale count, return count, gross, returned and signed net totals. Add saved close comparison, discounts and payment splits; verify representative MariaDB load before operational acceptance. |
| BILLING_BY_COMPANY | Whole-scope totals no longer shrink to the capped company detail. Provide detail pagination and show the same distinction per branch and company. |
| PROBLEMATIC_COMPANIES | Separate no retained rows, saved sales, no activity and unavailable evidence. Avoid treating zero as proof of no business. |
| COMPANY_HEALTH | Label observation time. Link historical settings and outages only where retained. |
| SERVER_HEALTH | Add protected time series for boots, service interruptions, probe gaps, resource saturation and queue delay. Show unavailable when history is missing. |
| PRA_HEALTH | Company invoice samples now use the same completed business-date query as counts. Label separately timed logs and distinguish disabled reporting, no eligible work and confirmed submissions. |
| AGENT_HEALTH | Show installed vs target version, last heartbeat, failed update stage, local outbox age and reconnect history per terminal. |
| PRINTER_HEALTH | Trace KOT creation, claim, fetch and confirmation separately. Distinguish unknown physical outcome. Never auto-reprint an uncertain job. Show omitted attempts. |
| ERROR_SUMMARY | Company print errors now follow the requested dates. Separate latest update telemetry and rolling log samples. Group repeated incidents and expose coverage. |
| INVOICE_DIAGNOSTIC | Keep exact company and reference matching. Link saved calculations to order, payment, receipt and print history with redaction. |

## Next acceptance work

1. Reconcile delivery review, assignment, dashboard and shop cash by the same company, branch, permissions, filters and observation time. Show overlapping sets and exclusion reasons. The dated summary can now demonstrate that bills receiving cash and fully-settled bills differ under partial payment, but 97 eligible, a 50-bill UI selection, 47 left and a later dashboard count of 10 still require an immutable scoped snapshot or authorized original evidence. Receipt entries can repeat. Never infer historical membership from current rows alone.
2. Preserve evidence before normal retention removes it, subject to approved retention policy. Show unavailable periods and distinguish business date from event time. Separate expected cash from counted cash.
3. Give recent diagnostics a gated, redacted history view and a scoped export. Keep proposal, approval, execution and verification separate. Display queued commands, expiry, outcomes and audit references.
4. Apply consistent date, coverage and product identity labels to FBR reconciliation, DI invoices, ERP and product reports. Verify isolation and authorization across every drill-down.
5. Compare outages with deployment times and independent probes. Extend polling separation to additional verified endpoints. Provider-side events and physical printer outcomes require independent evidence.

Rollback this increment through the protected code release path. No schema, credential, receipt, access or retention change. Keep historical diagnostic records. Verify current and historical views on mobile and desktop before release.

## SaaS-wide acceptance plan

The gated Admin report now lists the product directory separately from automatic POS checks. Product links preserve dates and the directory paginates. Directory membership is not a health measurement. A shop outside a ranked billing slice is checked independently before reporting no retained sales. This does not reconstruct deleted bills.

Track each product, vertical, branch and platform service as measured, partial, unavailable or not applicable. Show source, last observation, expected cadence, missing intervals, scope and affected counts. Never mark unavailable evidence healthy. Test new product registration and deny cross-company access on every detail and export.

1. Add bounded background summaries for DI, FBR POS, POS and every ERP vertical. Include HR, subscriptions, access, integrations and unsupported modules in a coverage register. Avoid running a full diagnostic per tenant in one HTTP request.
2. Store dated incident history for boots, resource pressure, database, jobs, email, schedules, deploy SHA, backups and restore tests. Correlate external DNS, TLS and availability probes. Provide an independent read-only status view during primary outages. No privileged shell in Admin.
3. Trace bill, payment, settlement, reversal, fiscal acknowledgement, offline sync and KOT events with scoped identifiers. The current receipt drill-down proves retained settlement events only; the application has no supported immutable POS receipt reversal-event source, so it cannot prove a reversal or absence of reversals. Explain differences by branch, time, permissions and filter. Distinguish acknowledgement from physical output.
4. Provide a searchable Pakistan-time incident timeline, deduplicated alerts, recovery evidence and redacted exports with access auditing and approved retention. Test missing probes, outages, stale sources and duplicate events. Keep remediation separately authorized.

## Admin history and shareable summaries

Only the gated Admin Daily Ops view adds these live reads. They are separate from the stored diagnostic digest and runner response. Refresh by running the report again. The language selector remembers English, Urdu or Roman Urdu locally. It copies only the selected preview on request, with manual selection on clipboard denial. Fixed translations use counts and dates. Review even aggregate information before sharing. Unmapped issues still require technical review.

The scheduler samples every five minutes. Its first retained slot marker is persistent and is not reset by a deployment. Cache entries expire 14 days after the last write and may disappear earlier. Use a persistent cache shared by web and scheduler on the same monitored host. Multiple hosts need independent host identity before attributing a reset. No prior readings can be backfilled. The existing two-minute site probe is local. Its bounded current and rotated log scan shows gaps and classifications, never a provider verdict. Missing post-start samples, unavailable pre-start history, blocked probes and downtime are distinct. Use an independent external monitor with separate status hosting for primary outages. No external service is provisioned here.

Product activity uses registered event timestamps, product ownership and fixed discriminators. Special pilot and ledger adapters remain separate. A two-second soft budget stops starting additional checks, not an in-flight SQL query. Counts stop above 5,000. Measure query latency before release and move heavy scans to background collection. Counts do not establish correct settlement, physical printing, legal acceptance, email delivery or backup restorability. The event lists show retained failures, last release record changes and prior report observations only.

After protected release verify scheduler samples across two intervals, cache visibility, product scopes, history gaps, the three previews and copy fallback with non-sensitive data. Roll back via protected code release if needed. Cached numeric samples expire without manual cleanup. No new credentials, external sends or repair commands.

## Limits checked before release

The shareable summary flags gaps in five-minute readings, unavailable history and capped product counts in all three languages. Schema checks are reused only within one report. Product ownership and activity queries still run separately.

An isolated SQLite run used one synthetic shop, 5,001 same-day POS rows and 31 warm reads of AdminDailyEvidence with query logging. SQL calls fell from 107 to 69 per read. Median time changed from 5.44 to 4.67 ms and p95 from 5.79 to 7.70 ms. This small run demonstrates fewer queries. It cannot establish a latency improvement or predict production performance.

Before release repeat on representative isolated MariaDB data across products, including sparse dates, concurrent reads and the widest allowed range. Check query plans and tail latency. Move costly scans out of the request if necessary. The soft deadline cannot interrupt an individual scan.

The native release-candidate lab now provisions synthetic POS, DI, FBR POS and Healthcare evidence over the widest seven-day range. Three isolated workers each perform one warm read and three measured reads concurrently. The proof checks the exact bounded source states, redaction, a MariaDB index plan, p95 duration and query-count ceiling. This remains disposable synthetic evidence; it does not measure production data or establish external monitoring completeness.

## Verify sharing when clipboard permission is delayed

Run `node --test scripts/tests/live-ops-summary-browser.test.mjs` in the isolated browser environment. The test uses synthetic translations and a simulated clipboard at 390 and 1280 pixels. It complements the PHP report and redaction tests. If the selected language or finding changes during a copy, the earlier text may already be on the clipboard. Copy the current preview again before sharing. A rejected write selects text manually only if the original preview is still displayed.
