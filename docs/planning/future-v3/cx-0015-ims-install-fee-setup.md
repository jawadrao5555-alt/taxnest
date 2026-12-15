# CX-0015 | Lock the IMS reporting classification at setup

Status: planning only; blocked on exact fee authority and coverage. No billing, onboarding, or provider behavior changes in this draft. Keep independent from #667, which corrects the live-route check for PRA checkout.

## Setup behavior

- Offer the classification to an authorized installer during fiscal setup: **Standard FBR POS IMS** or **SRO-based reporting (requires approval)**. Do not offer a free-standing fee toggle or label the second choice “fee exempt” without evidence.
- Enter the company, branch, FBR POS registration and production environment. Standard provisioning follows the existing eligibility rule; a chargeable bill collects Rs 1 once. For an SRO candidate, require the official reference, applicable provision, effective date and scope, with supporting evidence reviewed by an authorized tax admin. Until approved, keep the selection pending and preserve the existing fee rule; it must not suppress the fee or alter reporting.
- Store the confirmed classification server-side for that fiscal registration and retain it on both legacy x86 and modern x64 agents, upgrades, reinstalls, and PC replacements. Show it read-only after activation. No local toggle, unsigned packet override, or cashier/installer edit. An authorized admin may make an audited correction with approval, reason and effective date; never silently rewrite original invoice amounts or signed offline snapshots.
- A legally verified no-fee classification omits the fee and fee row on future eligible receipts. Fee treatment must not disable fiscal reporting, acknowledgements, or eligible QR generation. PRA-only and local paths remain unaffected.

## Offline fee-policy cutover

- A confirmed policy version records taxpayer/outlet/POS registration, production environment, permitted invoice classes, authority reference, effective period, and approval. Freeze the applicable version and the 0/1 fee with the same finalized local invoice identity and signed totals. Checkout, posting, deduplication, reprints and reporting consume that record, not the policy active on sync or print day.
- Test a sale finalized before the approved effective timestamp but uploaded after it, a new sale after refresh, then duplicate sync and reprints for both. Repeat across legacy x86 and modern x64. Verify customer settlement, saved receipt/PDF and fiscal summary, and verify that provider reporting, acknowledgement and QR behavior do not change.
- Before rollout, agree how a terminal with an expired or unverifiable policy handles a new offline sale beyond the cutoff. Show a clear review state; never silently grant zero or reprice an already finalized invoice. This draft does not choose or implement any fallback.

## Release gates

1. Verify exact final notification and clause, applicability to the company/branch/POS, effective date, and whether it really changes the *per-invoice customer fee*. A draft, data-sharing label, or distinct integrator setup fee is not evidence of exemption.
2. Verify backend/permission tests for unsupported, pending, verified and expired classifications, cross-tenant access and audit history. Verify standard eligible charge once, zero fee on approved scope only, and preserved old/offline invoice totals through POS and restaurant flows, print and PDF.
3. Verify identical x86/x64 setup, persisted classification across update and re-pairing, and no disabled reporting side effect. Existing automated tests/CI only pre-deploy, with owner-approved live verification afterward. No separate QA.

Official reference for the standard fee: [original S.R.O. 1279(I)/2021](https://download1.fbr.gov.pk/SROs/202110110104124427SRO1279-2021.pdf). [S.R.O. 288(I)/2026 as published](https://download1.fbr.gov.pk/SROs/2026218112270512SRO288dated18.02.2026.pdf) is a draft; do not infer a fee exemption from it or assume it is the notification intended here.
