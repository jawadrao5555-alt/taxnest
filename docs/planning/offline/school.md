# School ERP offline eligibility and recovery

**HOLD · Draft documentation only**

PRA POS work remains Pre-V3 under #403, #554 and #696. Implementation here is blocked until PRA completion, owner-approved field evidence and explicit clearance of the #629 planning hold. This plan extends the preserved #590 acceptance pattern. No executable changes, provider activity, rollout, publication or announcements. Existing production behavior and permissions remain unchanged.

**Entry points** — NestErps school vertical, routes/school-erp.php and routes/school-erp-fees.php, campus enrollment, attendance and school collections.

- Evaluate only bounded, encrypted attendance drafts for an assigned class and term. Resolve roster revision and campus on reconnect. Student profiles, guardian access, absence messages and report cards require a separate privacy decision. Do not extend HR permissions to pupils.
- Collections, waivers, fee receipt numbers, cash-day actions and reversals remain online unless accounting owners approve a separate contract. Never present an unsynced request as a paid balance or a card authorization.
- Test conflicting attendance by two teachers, a transferred pupil, term lock, role expiry, tablet loss and lost acknowledgement. Expect a single attendance decision with an audit trail or an explicit conflict. An uncertain collection must first resolve to the original receipt, without another ledger write.
