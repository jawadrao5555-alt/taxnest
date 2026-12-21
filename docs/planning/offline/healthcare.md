# Healthcare ERP offline eligibility and recovery

**HOLD · Draft documentation only**

PRA POS work remains Pre-V3 under #403, #554 and #696. Implementation here is blocked until PRA completion, owner-approved field evidence and explicit clearance of the #629 planning hold. This plan extends the preserved #590 acceptance pattern. No executable changes, provider activity, rollout, publication or announcements. Existing production behavior and permissions remain unchanged.

**Entry points** — NestErps health vertical including the legacy health alias, facility reception, appointments, pharmacy, laboratory and billing. Coordinate with #601 and the #451 / #653 clinical evidence gates.

- Default to no patient cache. Review whether an encrypted, minimal, expiring check-in request is permissible under facility policy. Bind any proposal to a current role, facility, patient match, consent and device. No clinical decision, order execution, dispensing, QC override, result release, patient notification or financial posting while disconnected.
- Do not design analyzer or patient-portal behavior until approved protocol, specimen identity, units, QC, release authority, consent and revocation contracts exist. Never represent an unverified lab result as released.
- Test wrong patient or branch, revoked staff, device loss, duplicate check-in and a newer chart or released lab revision. Recover against the original record with explicit conflict review. No shadow chart or duplicate bill. Require clinical lead and privacy sign-off before deciding any capture scope.
