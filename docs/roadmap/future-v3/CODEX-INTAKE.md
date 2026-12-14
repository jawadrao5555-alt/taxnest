# TaxNest Codex intake and audit sequence

Owner decision recorded 12 December 2026, Pakistan time. For the 14 December parallel-work update and the specific features authorized to start, see the [current V3 status](INDEX.md#current-status--14-december-2026-pkt).

- Every genuinely new TaxNest issue or feature raised from this handover onward, regardless of module or channel, goes into the Codex intake on `codex/workspace`. For each new implementation, use a dedicated `codex/*` work branch and open a new PR with its own GitHub number. Do not start new work on Cursor or Replit branches.
- Place a unique sequential identifier at the beginning of each new Codex PR title: `[CX-0002]`, `[CX-0003]`, and so on. Keep the GitHub PR number alongside it. Before opening PRs in parallel, reserve distinct numbers in the shared audit register; never recycle a number.
- Existing work and fixes needed to finish an existing requirement remain in their existing queue and #403. A new discovery date does not make a legacy obligation new. Android OTA is the explicitly recorded V3 exception in #629.
- Keep V3 planning separate from implementation. New intake is not an instruction to begin held V3 work, merge to `main`, run Relay or deploy. Use normal owner approval gates for releases.
- No closure or deletion of legacy branches until their requirements, replacement PRs, deployed proof and dependencies have been reconciled, and the owner approves the explicit deletion list. Do not create separate QA/staging.

## Windows Agent parity

Owner direction, 12 December 2026 PKT. Legacy Windows x86 and modern Windows x64 are two builds of the same TaxNest Agent. Keep the same user-facing billing, IMS discovery and recovery, receipts/printing, sync, status and security behavior wherever supported. When either build reports a bug, check both builds for the same root cause; implement and test the fix in both where affected. Keep shared logic and regression tests in one place, with only OS, installer and updater adapters separated.

Keep independent package identities, version sequences, signatures/checksums under their approved policies, download links and update feeds. Do not rename existing install profiles, change device identity, copy credentials, or let one channel install the other. Verify clean install, supported upgrade/reinstall, scoped pairing continuity and rollback for each affected build on its exact source before release. Record, per build, whether it is affected, the running tests and release evidence. For a platform-specific exception, document the exact incompatibility, safe workaround and a tracked follow-up; do not mark the other build fixed without proof. Owner approval/Relay and post-deploy verification constraints remain in force. Do not provision a separate QA environment.

## Number register

| Codex ID | GitHub PR | Purpose |
| --- | --- | --- |
| CX-0001 | #629 | Planning transfer into Codex workspace only |
| CX-0002 | [#636](https://github.com/jawadrao5555-alt/taxnest/pull/636) | Verified automatic IMS counter handover for PRA POS (Draft planning) |
| CX-0003 | [#637](https://github.com/jawadrao5555-alt/taxnest/pull/637) | Agent IMS readiness and same-profile regression (implementation Draft; follows CX-0002) |
| CX-0004 | [#642](https://github.com/jawadrao5555-alt/taxnest/pull/642) | Saved IMS queue recovery evidence |
| CX-0005 | [#643](https://github.com/jawadrao5555-alt/taxnest/pull/643) | Live Ops report contrast and DI notice acknowledgement |
| CX-0006 | [#644](https://github.com/jawadrao5555-alt/taxnest/pull/644) | TaxNest Connect integration candidate |
| CX-0007 | [#645](https://github.com/jawadrao5555-alt/taxnest/pull/645) | Pre-V3 #638 Admin readability: eight priority routes (Draft; #639 separate) |
| CX-0008 | [#648](https://github.com/jawadrao5555-alt/taxnest/pull/648) | Pre-V3 Admin contrast follow-up |
| CX-0009 | [#650](https://github.com/jawadrao5555-alt/taxnest/pull/650) | Complete report exports and printable summaries; owner authorized start 14 December 2026; Draft |

Next candidate: **CX-0010**, subject to checking existing reservations and GitHub before assigning it.

## V3 feature intake

- [Coming Soon, elaan and Customise POS NEW badges](COMING-SOON-AND-NEW-BADGES.md) — agreed 14 December 2026; recorded, no implementation branch yet.
