# Connect billing

For a synthetic purchase rehearsal, local, testing and staging environments require explicit `TAXNEST_CONNECT_BILLING_REHEARSAL=true`, `TAXNEST_CONNECT_TERM_REHEARSAL=true` and `TAXNEST_CONNECT_PURCHASE_REHEARSAL=true`. Production ignores these settings. Admission and DI usage posting remain hard-disabled in deployment config.

All commercial switches in `config/taxnest-connect-billing.php` are disabled by default. The integration candidate does not issue production credentials, make a live fiscal submission, collect overage payments, or alter existing package grants.

## Quotes and payment review

Billing administrators issue an immutable scoped PKR quote through `/admin/connect/billing/companies/{company}/quotes`. A UUID retry recovers the same quote only when the submitted terms match. Each quote freezes a service, term, integer paisa price, discount, allowance, overage price and expiry.

With purchase and activation explicitly enabled, the owner can open `/{panel}/connect/billing/quotes` in the appropriate signed-in company panel and submit bank payment evidence for a specific quote. Repeated identical evidence is idempotent. Changed evidence, a foreign company, expired offer, support role and impersonation are rejected. Files are private and tied to their content hash. Rejection requires a new quote for a corrected purchase.

A billing administrator reviews the original evidence at `/admin/connect/billing/companies/{company}/quotes/{reference}/review` and independently confirms the bank reference and exact received amount. A single transaction binds the verified proof to the quote, writes the existing immutable invoice and payment receipt, and grants the paid service. White-label terms carry zero invoice allowance and zero overage. A normalized bank reference already allocated to another Connect or package purchase requires reconciliation. Existing base subscriptions, package quotas, and fiscal permissions remain separate.

An explicitly approved early renewal of a documented active term starts at the old term's exclusive end. Months use the same month-end clamping as first purchase. Retries cannot rewrite a renewal, stack a second successor on the same term, or revive revoked rights. New sales can be disabled while previously allocated bank references stay protected.

## Usage

`PaidInvoiceUsage::admit` is an internal seam for a new original in a previously authenticated grant scope. It atomically freezes the quote, paid term and original identity. Existing invoices keep their original binding. A separate recovery path must authenticate and return existing fiscal evidence without applying present-day admission checks.

`recordAcceptedDi` is an internal, disabled reconciliation operation. It reads a retained production FBR success for the bound native DI invoice, checks the original encrypted payload and native reference, verifies the regenerated native wire payload, item integrity, acknowledgment and term dates, then serializes one accrual per accepted original. The purchased allowance is counted first, after which the original per-invoice price accrues. Recovery and printing do not create sales or collect money. A missing or uncertain provider record is never counted. The owner panel shows term usage only where this adapter is enabled.

There is no production Connect grant issuer, DI posting scheduler or production-bound DI dispatcher in this workstream. POS/IMS local acceptance, PRA, sandbox and simulation cannot accrue usage. Live provider confirmation, external bank reconciliation procedures, real MariaDB concurrency and attended pilot review remain separate release checks. In a separately enabled, isolated finance rehearsal, billing administrators can issue and settle verified overage invoices and record scoped adjustments. No actual money moves.

The Super Admin overview links each approved company to its negotiated quote workspace. Owners use the existing product panel and private invoice and receipt downloads. All new sales and financial review stay disabled in production.
