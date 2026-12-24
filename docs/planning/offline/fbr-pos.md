# FBR POS offline eligibility and recovery

**HOLD · Draft documentation only**

PRA POS work remains Pre-V3 under #403, #554 and #696. Implementation here is blocked until PRA completion, owner-approved field evidence and explicit clearance of the #629 planning hold. This plan extends the preserved #590 acceptance pattern. No executable changes, provider activity, rollout, publication or announcements. Existing production behavior and permissions remain unchanged.

**Entry points** — FBR counter and Android wrapper, FbrPosController, the FBR POS integration profile and saved IMS originals. Treat these as a separate product from the PRA counter that optionally reports to IMS.

1. Inventory current counter, device binding, registration, branch and cash-day identifiers. Agree what a licensed outlet may capture while disconnected. If no lawful offline policy applies, offer a draft only. Cache no reusable provider secrets on a handheld.
2. An enrolled counter could store a durable, explicitly provisional basket and local reference under bounded authority. A local write, stock reservation, cash posting, provider acknowledgement and printing each need separate status. No automatic card authorization. No fiscal QR, federal number, fee reclassification or accepted receipt from a local reference.
3. Reconnect must first check the same company, branch, registration, currency, tax-rule revision, shift and authority. A confirmed record uses its saved original. An ambiguous reply opens read-only reconciliation with the same identity. Block replay and route changes while uncertain. Keep a closed day closed.
4. Test two counters sharing a branch, a wrong branch and second company, device replacement, restart and lost replies. Match one authorized posted sale, tender and stock effect to its original. A physically uncertain print needs tray inspection before any labelled reprint. Obtain reviewed IMS rules and device evidence before deciding whether offline cash capture is allowed.
