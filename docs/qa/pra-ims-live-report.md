# Match local PRA + FBR IMS acknowledgements to the Live report

A local device may issue an FBR number before the central report is available.
The Agent retries an undelivered callback, but it has no documented read-only
central lookup. A number, QR, elapsed time or successful local POST alone cannot
prove central reporting. Existing explicit central callbacks still work.

## Company admin workflow

1. Open Tax Integrations, FBR POS IMS, Match FBR Live report.
2. In the correct company's eFBR IMS report select Live. Copy the invoice table
   with column headings. Alternatively supply UTF-8 CSV or TSV, up to 250 rows
   and 512 KiB. Convert spreadsheets first. Preserve identifiers and ISO dates.
   Omit buyer columns where possible. The parser discards them.
3. Review exact matches and exceptions. Confirm once only after checking the
   original Live report. A pasted report cannot independently prove its origin.
4. Reopen the receipt. The FBR reference stays the same. Pending cases remain
   visible. Never resend a bill to obtain a different status.

Only already locally acknowledged production records qualify. Compare company,
POS, invoice number, USIN, date, type, sale, tax, quantity, discount, further tax
and frozen IMS balance. For example, a 232 IMS balance plus a separate 1 POS
fee gives a 233 customer receipt. Comparing the receipt total would be wrong.

The encrypted 15-minute preview binds the actor, company, session token,
normalized rows, digest and matching IDs. Apply rechecks under locks and rolls
back on changes to eligible IDs or conflicting federal records. Each transition
keeps earlier attempts and records the admin, time, evidence and SHA-256.
No dispatch, automatic print, device update or fiscal configuration change.

## Verification and remaining work

Run PosFederalAutomationTest and PosImsPortalReportTest in the disposable test
environment. Check a mixed preview, stale review, replay, QR continuity, and
cross-company isolation. Validate the portal export format with redacted rows
before rollout. Existing single-record recovery remains available for exceptions.

Fully unattended follow-up still needs an authoritative supported read-only
status source for the installed IMS version. Verify its central semantics and
identity fields before adding retries. Do not poll a submission endpoint.
