# TaxNest Codex intake and audit sequence

Owner decision recorded 12 December 2026, Pakistan time.

- Every genuinely new TaxNest issue or feature raised from this handover onward, regardless of module or channel, goes into the Codex intake on `codex/workspace`. For each new implementation, use a dedicated `codex/*` work branch and open a new PR with its own GitHub number. Do not start new work on Cursor or Replit branches.
- Place a unique sequential identifier at the beginning of each new Codex PR title: `[CX-0002]`, `[CX-0003]`, and so on. Keep the GitHub PR number alongside it. Before opening PRs in parallel, reserve distinct numbers in the shared audit register; never recycle a number.
- Existing work and fixes needed to finish an existing requirement remain in their existing queue and #403. A new discovery date does not make a legacy obligation new. Android OTA is the explicitly recorded V3 exception in #629.
- Keep V3 planning separate from implementation. New intake is not an instruction to begin held V3 work, merge to `main`, run Relay or deploy. Use normal owner approval gates for releases.
- No closure or deletion of legacy branches until their requirements, replacement PRs, deployed proof and dependencies have been reconciled, and the owner approves the explicit deletion list. Do not create separate QA/staging.

## Number register

| Codex ID | GitHub PR | Purpose |
| --- | --- | --- |
| CX-0001 | #629 | Planning transfer into Codex workspace only |
| CX-0002 | [#636](https://github.com/jawadrao5555-alt/taxnest/pull/636) | Verified automatic IMS counter handover for PRA POS (Draft planning) |
| CX-0003 | [#637](https://github.com/jawadrao5555-alt/taxnest/pull/637) | Agent IMS readiness and same-profile regression (implementation Draft; follows CX-0002) |

Next unassigned: **CX-0004**.
