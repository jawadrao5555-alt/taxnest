# Rolling bulk integration — 8 December 2026

This document is the loss-prevention register for the owner-requested rolling
bulk PR. The bulk branch starts at production-verified main
`0cf961a6e76e2fafeaa580c4904e6f577bdc97d3`.

## Release rules

- Source PRs remain open and their exact heads stay recorded below.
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

## Integrated in the first slice

| Source | Reviewed source head | Bulk decision |
|---|---|---|
| #562 | `51c9bcf885127c5bf21f3e364a6e24dc54f695b4` | Integrated the distinct Pending Deliveries / Delivery Board labels and corrected the mobile regression guard so `>` inside Alpine attributes cannot truncate button matching. Source PR preserved. |

## Complete open-PR inventory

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
| #375 | Draft | `377ae7a02c44` | FBR POS APK and safe Caller ID setup advice |
| #377 | Draft | `78f93fbacb06` | Isolated TaxNest ERP hospital demo fixture |
| #378 | Draft | `ca87b15f3c1e` | ERP fiscal flows for FBR POS, PRA POS and DI |
| #381 | Draft | `0aaeb0099eaf` | Refresh Rider delivery list after push and reconnect |
| #394 | Draft | `f68330a7a6c6` | School/Hospital IMS and DI integration |
| #395 | Draft | `39ec256c2c11` | Standalone category UX, reporting and franchise safety |
| #403 | Open / roadmap register | `b5a0e8ff41dd` | Audit follow-up and release evidence |
| #417 | Draft | `e536ec10690c` | Restaurant POS, onboarding and Rider consolidation |
| #423 | Draft | `c3eccf1ab54a` | Bulk billing rollout and company lifecycle |
| #428 | Draft | `6480552baaee` | Two independent POS windows in TaxNest Agent |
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
| #447 | Draft | `a96f7f4a80ec` | Laboratory ERP Phase 4 |
| #448 | Draft | `8ede7a037411` | Laboratory ERP Phase 5 |
| #449 | Draft | `4df8b7a5914b` | Laboratory ERP Phase 6 |
| #451 | Draft | `4dc2974a8992` | Laboratory ERP Phase 8 |
| #453 | Draft | `1c4002ee9f11` | Laboratory ERP Phase 10 |
| #456 | Draft | `475904fb6e0c` | DI Phase 4 — per-unit and mixed-rate invoices |
| #472 | Draft | `e3a0ca361d30` | Product Company IDs and Agent pairing |
| #478 | Draft / aggregate | `3acd07fa19f9` | TaxNest HR & Attendance commercial release |
| #481 | Draft | `8eadf05bcdbd` | Enterprise 360 Monitor financial projection |
| #485 | Draft / register | `f7ccccb88a97` | Advanced ERP development and release scopes |
| #499 | Draft / roadmap | `7419cc0e0797` | TaxNest Connect roadmap and safety gates |
| #501 | Draft | `bbd8bf2be7b5` | Connect sandbox API and Lab IMS bridge foundation |
| #503 | Draft | `c4009e09eb02` | Connect third-party sandbox demo |
| #504 | Draft | `3e31bba31f4b` | Connect super-admin sandbox operations |
| #505 | Draft | `04e950c281bc` | Connect partner and reseller workspace |
| #506 | Draft | `fbbfed12b4b2` | Connect Developer Portal and sandbox guide |
| #507 | Draft | `91eb8d275687` | Connect white-label branding preview |
| #508 | Draft | `2d70d7b64692` | Connect pricing and billing quote foundation |
| #510 | Draft / aggregate | `3b4f95bd61f7` | Android download and tutorial acceptance |
| #521 | Draft / aggregate | `529c4c1d3eef` | TaxNest Connect integration candidate |
| #525 | Draft | `3082a03b367a` | Connect IMS invoice verification and recovery |
| #526 | Draft | `c16086a745db` | Connect Local API, IMS recovery and receipt printing |
| #527 | Draft | `a1fc539d9b12` | FBR DI sandbox submission and recovery |
| #528 | Draft | `c1468058313f` | PRA sandbox submission and receipts |
| #529 | Draft | `7307a7ef341a` | Connect commercial purchases and DI usage |
| #530 | Draft | `07865c3f7f55` | Connect credential-boundary QA |
| #532 | Draft / field test | `0b5de98fbab4` | One-time Rs.1 FBR POS sandbox test |
| #533 | Draft / field test | `8ec65c64dd41` | Private IMS, DI and PRA field verification |
| #534 | Draft | `0a78f91dba88` | Reseller onboarding and branch permission |
| #535 | Draft | `ddfcfc825577` | Developer onboarding and sandbox access |
| #536 | Draft | `66fe99df1a0d` | Commercial settlement, renewals and white-label |
| #537 | Draft | `ad1b8f9858e7` | Custom domain enrollment and ownership |
| #538 | Draft | `86c7caf5c17d` | Local API printing for IMS receipts |
| #539 | Draft | `d69a93553301` | Receipt logo approval and fiscal originals |
| #540 | Draft | `9c563ca00246` | Partner logo proposals and owner delegation |
| #543 | Draft | `50708fe8a209` | IMS and central fiscal evidence boundary |
| #544 | Draft | `bd4ef728f161` | Restricted portal access for billing and keys |
| #545 | Draft | `b4639cb6c0a5` | School/Hospital native collection originals |
| #553 | Draft / operational hold | `e410cf175ac2` | Phase 1 public monitoring and terminal recovery |
| #554 | Draft / incomplete | `3ecae028a61a` | Phase 2 offline POS and kitchen continuity |
| #555 | Draft / operational hold | `8bc82ccc73c7` | Phase 3 restore and standby failover |
| #556 | Open / migration hold | `7c5fe52bbee3` | Retire taxnest.com.pk gradually |
| #559 | Draft / release hold | `93d2e1f0d5ba` | Admin Live Ops sales, receipts and PRA evidence |
| #562 | Draft / integrated | `51c9bcf88512` | Pending Deliveries and Delivery Board labels |

## Initial dependency order

1. Shared security baseline from deployed #561 (already in branch base).
2. Focused, low-risk current-main fixes such as #562.
3. Operational phases #553 → #554 → #555, each only after its own acceptance
   evidence; #556 cutover remains separate from preparation code.
4. #559 Live Ops only after coverage/performance/release holds clear.
5. Aggregate products (#478, #510, #521) after reconciling their source PRs
   without duplicating already-merged work.
6. Planning/specification PRs stay manifest-only until implementation and
   tests exist.

## Daily reconciliation checklist

- Refresh `main`, open PR list and every moved source head.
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
