# Rolling bulk integration — 8 December 2026

This document is the loss-prevention register for the owner-requested rolling
bulk PR. The bulk branch starts at production-verified main
`0cf961a6e76e2fafeaa580c4904e6f577bdc97d3`.

The owner corrected the scope on 8 December 2026: only source PRs numbered
`#500` or lower may be considered for this bulk. Source PRs `#501` and
above continue on their own existing branches, reviews and deployment path.
They must not be copied, closed, replaced or delayed by this bulk.

## Release rules

- In-scope source PRs remain open and their exact heads stay recorded below.
- Reject every source PR numbered `#501` or higher, even when it is green or
  otherwise compatible. Those PRs continue independently.
- A source is integrated only after overlap, dependency, tenant/fiscal safety,
  duplicate work and current-main compatibility are reviewed.
- Planning-only, superseded and explicit HOLD PRs remain in the register but
  their code is not silently shipped.
- Each integrated slice gets targeted tests and fresh exact-head required CI.
- The bulk stays Draft until the complete included-source manifest, rollback
  notes and all required checks are green. No merge, Relay or deploy is
  authorized by this register.
- Refresh this inventory before every bulk update. If a source head moves, the
  new SHA must be reviewed; it is never absorbed automatically.

## Integrated slices

None yet. The initial #562 experiment was removed in full before release when
the owner corrected the scope. #562 continues independently on its source PR.

## Complete in-scope open-PR inventory (#500 and lower)

Status here describes the source PR at the initial inventory. “Open” does not
mean release-ready; the bulk review applies the rules above.

| PR | Source state | Exact source head | Title |
|---:|---|---|---|
| #228 | Open / evidence HOLD | `c43e31282964` | CCI pilot: list missing evidence cells without changing HOLD |
| #237 | Explicit HOLD | `ab5c6d64350f` | POS online-transfer confirmation — redesign as optional per cashier |
| #264 | Specification only | `c4b42f42da76` | Digital Invoicing quarterly, semi-annual and annual billing |
| #266 | Specification only | `a9dc76e4bee4` | Smart UOM & Packing for product setup and DI sales |
| #301 | Draft | `cc20a7674267` | Planning master: complete SaaS audit and nine ordered bulk workstreams |
| #313 | Draft | `4ec7c80a4c1b` | Planning bulk B04: Digital Invoice integrity, reporting, billing cycles and Smart UOM |
| #314 | Draft | `7942b795fb16` | Planning bulk B09: Future ERP queue and shared-platform readiness |
| #316 | Draft | `681e2645cbde` | Planning bulk B01: Company lifecycle, subscriptions, payments and packages |
| #318 | Draft | `7df57ac5de3a` | Planning bulk B05: FBR POS fiscal delivery, returns, reporting and pharmacy integrity |
| #319 | Draft | `0c50c289a33d` | Planning bulk B06: Whole-SaaS diagnostics, Agent evidence and release reliability |
| #320 | Draft | `cf808cd9ea05` | Planning bulk B07: Security, permissions, privacy, retention and recovery |
| #321 | Draft | `007070b434b1` | Planning bulk B08: Onboarding, support, updates and accessibility |
| #328 | Draft | `c182ff8d12a5` | Udhaar Book: parked customer-credit and rider settlement contract |
| #337 | Draft | `cb3bcea0d0a3` | Admin and whole-SaaS diagnostics implementation kickoff |
| #338 | Draft | `8202a804a75e` | FBR POS and Digital Invoice remaining integrity kickoff |
| #373 | Draft | `5b2ba861ebb2` | Standalone FBR POS fiscal acknowledgement parity |
| #374 | Draft | `c3a1f6936e48` | Shared quarterly and semi-annual billing rollout |
| #375 | Draft / duplicate current main; exact CI green | `6369d675812d` | FBR POS APK and safe Caller ID setup advice |
| #377 | Draft / duplicate current main; CI pending | `73fd862a9728` | Isolated TaxNest ERP hospital demo fixture |
| #378 | Draft | `ca87b15f3c1e` | ERP fiscal flows for FBR POS, PRA POS and DI |
| #381 | Draft / duplicate current main | `2fd6bdf32c65` | Refresh Rider delivery list after push and reconnect |
| #394 | Draft | `f68330a7a6c6` | School/Hospital IMS and DI integration |
| #395 | Draft | `39ec256c2c11` | Standalone category UX, reporting and franchise safety |
| #403 | Open / roadmap register | `b5a0e8ff41dd` | Audit follow-up and release evidence |
| #417 | Draft | `e536ec10690c` | Restaurant POS, onboarding and Rider consolidation |
| #423 | Draft | `c3eccf1ab54a` | Bulk billing rollout and company lifecycle |
| #428 | Draft / duplicate current main; exact CI green | `045652bf14a5` | Two independent POS windows in TaxNest Agent |
| #429 | Draft | `6ce9a3a2d1e9` | POS WhatsApp, receipt, KOT, numbering and QR Menu follow-ups |
| #430 | Draft / prior bulk | `a5f4c043f83d` | Earlier consolidation of PRs #400–#430 |
| #434 | Draft | `f5cbdfad4963` | HR Phase 01 — foundation and employee directory |
| #435 | Draft | `360a593c1017` | HR Phase 02 — attendance and shift engine |
| #436 | Draft | `be3acf86418d` | HR Phase 03 — mobile apps and duty location |
| #437 | Draft | `1aa8f8a7add6` | HR Phase 04 — leave, exits and incident review |
| #438 | Draft | `333b4abb35cd` | HR Phase 05 — payroll and bonus |
| #439 | Draft | `67dc4a47f16a` | HR Phase 06 — biometric device integration |
| #440 | Draft | `ebe3a3987801` | HR Phase 07 — subscriptions and TaxNest integrations |
| #441 | Draft | `7881c8b7f07d` | Android install and tutorial acceptance |
| #442 | Draft / plan | `ab88b5f6da42` | FBR SRO 2271 and Annex-C verification |
| #444 | Draft | `5b58fbce7c5c` | Laboratory ERP Phase 1 |
| #446 | Draft | `d4d98b14a616` | Laboratory ERP Phase 3 |
| #447 | Draft / exact CI green; report designer pending | `1fddbcba299b` | Laboratory ERP Phase 4 |
| #448 | Draft | `8ede7a037411` | Laboratory ERP Phase 5 |
| #449 | Draft | `4df8b7a5914b` | Laboratory ERP Phase 6 |
| #451 | Draft | `4dc2974a8992` | Laboratory ERP Phase 8 |
| #453 | Draft | `1c4002ee9f11` | Laboratory ERP Phase 10 |
| #456 | Draft / already merged duplicate | `475904fb6e0c` | DI Phase 4 — per-unit and mixed-rate invoices |
| #472 | Draft | `e3a0ca361d30` | Product Company IDs and Agent pairing |
| #478 | Draft / exact CI green; acceptance pending | `d6d80f572e80` | TaxNest HR & Attendance commercial release |
| #481 | Draft | `8eadf05bcdbd` | Enterprise 360 Monitor financial projection |
| #485 | Draft / register | `f7ccccb88a97` | Advanced ERP development and release scopes |
| #499 | Draft / roadmap | `7419cc0e0797` | TaxNest Connect roadmap and safety gates |

## Initial dependency order

1. Reconcile roadmap/register PRs without copying duplicate implementation.
2. Integrate focused, compatible implementation slices from #500-and-lower
   sources only after their original failures and dependencies are verified.
3. Reconcile HR and Laboratory aggregate sources after their ordered phases.
4. Planning/specification PRs stay manifest-only until implementation and
   tests exist.
5. Explicit HOLD sources remain excluded until the owner changes the hold.

## Hourly checkpoint — 8 December 2026, 10:35 PKT

- #375 reconciled to current main. Its original downloads change is already
  byte-identical on main, so its tree now has zero changed files. Keep as
  duplicate/source history; do not integrate.
- #428 reconciled six conflicts by retaining newer main behavior. The resolved
  tree equals main and the Dual POS work is already covered by merged history.
  Keep as duplicate/source history; do not integrate.
- #456 conflict rehearsal produced a tree identical to main. Merged #476 and
  #511 already carry its implementation and regression coverage. No empty
  reconciliation commit was pushed; SN021/SN022 field verification remains.
- #381 reconciled its sole `applyMePayload` conflict by retaining main's token
  argument, which is the stricter stale-account-response guard required by the
  source PR itself. Its complete resolved tree is byte-identical to current
  main, so it is duplicate/source history only. Fresh exact-head CI is pending.
- #377 exact CI proved the branch-only `DatabaseMigrations` lifecycle change
  unsafe: five demo tests errored during SQLite rollback of a legacy indexed
  column. The change was removed, preserving main's already-green fixture
  cleanup and every source safety check. The resolved tree now equals current
  main; fresh exact-head CI is pending on `73fd862a9728`.
- #447 reconciled the deployed PKI 1.6.4 lock without dropping its 20 Phase 4
  paths. Direct formulas and exact-head CI are green; the configurable medical
  report designer remains an implementation gate.
- #478 reconciled current main and added one bounded Super Admin-only,
  audited/idempotent workspace suspend/reactivate slice. Full HR/mobile,
  biometric, billing, site and acceptance gates remain.
- #375, #428, #447 and #478 completed their fresh exact-head required CI
  successfully. The first two remain zero-diff duplicates. #447 still lacks
  the promised configurable medical report designer, and #478 still lacks its
  wider HR/mobile/biometric/billing/site acceptance; neither is Ready.
- No application slice was copied into #563 in this checkpoint. Source PRs
  remain independent and Draft.

## Daily reconciliation checklist

- Refresh `main`, open PR list and every moved source head.
- Reject source PR #501 and above; leave their branches and deployment flow
  independent.
- Record closed/merged/superseded sources before removing any code.
- Compare touched paths and dependency order before integration.
- Preserve tenant, fiscal, offline queue, printing and saved configuration
  behavior.
- Run relevant targeted tests, source failure reproductions and
  `git diff --check`.
- Run required full CI on the exact bulk head. Keep Draft while red, running,
  held, stale or insufficiently verified.
- Update the included-source manifest, conflict decisions, risks and rollback
  notes in the bulk PR body.
