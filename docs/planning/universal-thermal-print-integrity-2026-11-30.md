# Universal thermal print integrity — independent release scope

Status: implementation and local verification recorded below. GitHub CI, Windows and physical printer acceptance are release gates. Separate from #492.

## Field evidence and boundaries

Pizza Italiano Cafe, 29 Nov 2026 20:49 PKT, order ORD-261129-91D2A, Dine-In GT2: the supplied VOID KOT photo shows Spin Roll and water bottles with unresolved raw_block_11 and Blade/PHP number_format expressions in the quantity column. The footer appears on a separate paper section. The actual cancelled quantities are not recoverable from the photo alone. The owner separately reports a single receipt splitting into two or three paper pieces as item count increases. Distinguish physical page cuts from duplicate jobs or intentional copies. Audio was not independently transcribed in this review; review original three messages in Work mode and record any other confirmed complaints. Do not publish raw customer evidence or private data.

## Initial repository investigation (main)

- [Agent printer](../../pra-agent/src/printer.js): shared silent printing serializes jobs per queue, loads HTML in a sandboxed window, waits for fonts, and calls Electron print. Dynamic paper measurement is conditional on an explicit queue paper profile; otherwise usePrinterDefaultPageSize is true. This is a concrete investigation lead, not proof of this shop incident.
- [Thermal measurement](../../pra-agent/src/thermal-paper.js): accepts only explicit 58/80mm profiles, measures print-media content, adds 3mm, rejects invalid/overflow dimensions and heights over 2000mm. Investigate actual configured profiles, driver page height and limits, measurement of overflowing content, CSS pagination and footer placement. Preserve safe failure behavior and nonthermal defaults. Do not silently force thermal sizes onto A4 queues.
- [Local KOT](../../pra-agent/src/local-kot.js): contains an 80mm auto page rule; examine compatibility with browser and measured Agent routes.
- [PRA 58mm receipt](../../resources/views/pos/receipts/receipt_58mm.blade.php) and [FBR POS UI](../../resources/views/fbr-pos/universal.blade.php): inspect actual rendered routes, including fiscal and local receipt variants.
- Previous work: [#330](https://github.com/jawadrao5555-alt/taxnest/pull/330) driver defaults; [#333](https://github.com/jawadrao5555-alt/taxnest/pull/333) opt-in content-sized paper; [#383](https://github.com/jawadrao5555-alt/taxnest/pull/383) KOT queue/delta behavior; [#410](https://github.com/jawadrao5555-alt/taxnest/pull/410) ERP collection paper sizes; [#487](https://github.com/jawadrao5555-alt/taxnest/pull/487) strict printer routing. Preserve these protections.
- GitHub code search returned no hits for the literal VOID quantity expression and related queries; exact template/compiler source remains to be located with a full checkout. Do not claim a confirmed root cause yet.

## Implementation requirements

1. Reproduce the VOID KOT raw expression using actual Blade compiler and rendered output, inspect inline PHP/raw block handling, view cache and render-to-print payloads. Fix source; assert correct integer and fractional cancelled quantities, partial/full cancellation, multiple lines, long names, modifiers, reprints. Do not alter cancellation/inventory semantics.
2. Trace the split receipt from logical document ID through HTML/PDF, browser layout, queue/job dispatch, Agent sizing, driver page count and physical cut behavior. Compare opt-in thermal sizing and default-driver paths; record printer model, paper profile, Agent version, print mode and redacted job references where available. Fix verified causes with shared code where suitable. A single logical thermal document should remain continuous with all items, totals, QR and footer and only one end cut, within supported hardware limits. For unsupported length or printer capabilities, report a safe actionable error or supported continuous mode; do not silently truncate or duplicate. Do not retry an ambiguous spool handoff automatically.
3. Preserve intentional copies, separate kitchen-department tickets, authorized reprints, per-counter/branch routing, queue serialization, offline behavior, fiscal identity and A4 pagination. No changes to Day Close or protected SaaS archive.
4. Audit all implemented paths, not just the reporting company. Map each product to actual templates, controllers, renderers and transport, and use shared helpers rather than company-specific overrides. Preserve product-specific statutory formats and existing configurations.

## Product acceptance matrix

| Product | Required coverage |
|---|---|
| PRA POS | Local/fiscal receipts, ordinary/add-on/VOID KOT, reprints, waiter/cashier, mixed modes |
| FBR POS | Local/fiscal receipts, applicable KOT and reprints |
| Standalone POS | Receipts and applicable KOT, local/online |
| Dual POS 1 and 2 | Both routes independently, counter and offline behavior |
| Digital Invoicing | Supported thermal invoice routes; preserve A4/PDF |
| Restaurant ERP | Applicable receipts, KOT, kitchen routing |
| Hospital ERP | Collection/payment receipts and applicable documents |
| Laboratory ERP | Applicable billing and collection receipts |
| School ERP | Fee/collection receipts and applicable documents |
| Distribution ERP | Existing implemented print routes only; do not build unrelated features |
| Other ERP / Guest House | Discover all actual invoice/voucher/thermal routes; record N/A with evidence |

For each applicable route test 58mm and 80mm, short and long documents (1, 2, 3, 5, 10, 20, 50, 100 items where supported), long names, discounts, taxes, modifiers, QR/footer, integer/fractional quantities, cancellation and reprints. Inspect actual rendered output for correct quantities and absence of leaked template markers, clipping, missing content, unintended pagination and duplicate dispatch. Verify browser and Agent paths, print page dimensions, print queue counts and driver settings. Physical printer evidence is separate from synthetic PDF/Chromium/Windows CI; use isolated QA with fiscal submission disabled. Record supported length limits and any physical acceptance gaps.

## Release gate

Use this independent draft branch and PR. Do not modify #492 or its source PRs (#490, #479, #480, #482). Review compatibility with #492's customer snapshot and durable transaction retry changes; coordinate Agent version reservation and final integration order without publishing an installer or release prematurely. Use latest main for final validation. Rebase/retest if main changes. Require focused regression tests, full applicable suites, fresh exact-head CI, Windows packaging/recovery and physical thermal acceptance. Provide before/after output and product-wise results; do not weaken tests or claim unverified incident causes. No merge, deploy, Approval Relay, production record edits or unauthorized fiscal transactions without owner approval. Keep Draft until acceptance is complete.

## Confirmed reproduction and implementation

- VOID KOT used an inline Blade PHP block directly adjacent to an escaped echo in the quantity cell. Rendering the old template with Laravel emitted `@__raw_block_11__` and the literal PHP expression for both lines. The same fixture after the fix prints `2` and `1.25`; the dish names, table, and cancellation note remain present.
- Thermal receipts relied on the driver's finite form length. Chromium rejected `size: 80mm auto` and its 58mm equivalent as invalid page dimensions. On a synthetic 140mm form, the actual long PRA receipt templates reproduced six pages at both widths. With content-sized output, each rendered one page with all 40 items, PKR 1,300.00 total, the PRA QR image, and the footer. The shop driver, queue form and physical cutter behavior still require observation.
- Served thermal receipts share one before-print sizing helper, with paper width declared by the receipt layout. The Agent reuses its existing print-media measurement, exact target queue and single spool submission for declared thermal receipts. Local queue widths override the receipt width. A4 layouts and an explicitly selected Windows paper mode retain driver sizing. A driver failure does not automatically submit another job.
- The shared paths cover PRA and standalone receipts and their reprints, FBR receipt layouts, supported Dual/IMS and Digital Invoicing previews, restaurant proof bills, hotel statements, and health, hospital and FBR school collection receipts. The kitchen uses the same corrected VOID HTML in the browser and Agent. Unmarked documents and queues still use the existing driver/profile rules. Reviewed standalone School ERP's fee receipt and lab report/label views use different document types. Full physical coverage, browser checks on those modules, and Distribution ERP verification against post-#492 main are pending.

| Before, synthetic VOID KOT | After, synthetic VOID KOT |
| --- | --- |
| ![Unresolved Blade in quantity cells](evidence/thermal-493/kot-before.png) | ![Whole and fractional quantities](evidence/thermal-493/kot-after.png) |

Local PHP coverage: 97 passed, one existing opt-in native MariaDB claim-timestamp test skipped, 1,080 assertions. Focused Agent suite: 27 passed. Chromium reproduced the fixed-form split and checked content sizing for desktop and mobile viewports and reprints. Native Electron launch on the local runner was blocked by operating-system permissions before the renderer began. Track the native Windows workflow and physical evidence at the final commit.
