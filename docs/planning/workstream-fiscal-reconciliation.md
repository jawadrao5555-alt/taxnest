# Prepare fiscal reconciliation and standalone FBR workstream

## Source snapshot

Baseline main: `81023d1eadda8d31a06d0c0a026e50659d8dea9a`. These are the source heads audited for this workstream. Recheck each before final integration.

- [#442](https://github.com/jawadrao5555-alt/taxnest/pull/442) at `ab88b5f6da42bde12438b84ad213b5436e3f4efb`
- [#378](https://github.com/jawadrao5555-alt/taxnest/pull/378) at `ca87b15f3c1ec04358f263ff9c94abbaa0214b22`
- [#373](https://github.com/jawadrao5555-alt/taxnest/pull/373) at `5b2ba861ebb2c441d412122fef19a1d7c0654261`
- [#338](https://github.com/jawadrao5555-alt/taxnest/pull/338) at `8202a804a75e36dba3c168c3f4a21ea80eb7f53b`
- [#318](https://github.com/jawadrao5555-alt/taxnest/pull/318) at `7df57ac5de3a3df5140568ab945575741f22a3e7`
- [#313](https://github.com/jawadrao5555-alt/taxnest/pull/313) at `4ec7c80a4c1beac8864ac144c063776e23e3bfeb`
- [#266](https://github.com/jawadrao5555-alt/taxnest/pull/266) at `a9dc76e4bee4edb84972d6e6242a9fb11c48da95`
- [#228](https://github.com/jawadrao5555-alt/taxnest/pull/228) at `c43e312829645d2e7c05420499a6ab5f0a315651`

## Work and acceptance

| Source | Remaining verification or implementation |
| --- | --- |
| #442, #228 | Reconcile accepted evidence against the observed IRIS Annex-C return period and source fields with authorized fixtures. CCI fiscal submission requires actual verified source data and authorization. |
| #378, #373, #318, #338 | Trace FBR POS, PRA and DI fiscal route acknowledgement, retries, returns and reprints through the existing distinct reporting paths. Preserve opt-in and original invoice identity. |
| #313, #266 | Carry remaining DI integrity and selling-pack conversion through saved line, PDF and fiscal payload. Billing-cycle work depends on Admin billing. Coordinate verified rate and environment scope with #511. |

## Final release

This draft stages the scope and acceptance ledger. Resolve demonstrated gaps against current main and record tests and acceptance against the exact module head. The module branch is reviewed before it is integrated into the final consolidated release. Its CI does not substitute for fresh combined CI on that release. Keep the source and module PRs open until the approved final squash SHA is deployed and live verification passes for the covered requirements. Keep any partially covered source open until its outstanding work is accepted.

## Digital Invoice trade discount drafts

The manual form accepts an item discount as PKR per line or a percentage of the line. The API and standard Bulk Import accept `discount` as an optional PKR amount for the entire line, with up to two decimal places. A percentage is saved as its calculated PKR amount. Use the tax-exclusive gross unit selling price for `price` and the recalculated sales tax for `tax`. The line must retain a positive net sale value.

| Case | Expected saved values |
| --- | --- |
| Standard sales tax, PKR 1,000 gross, PKR 100 trade discount, 18% | Net value 900, GST 162, amount 1,062 |
| Third Schedule, same selling amounts, printed MRP 1,200, 18% | Net sale value 900, MRP tax base 1,200, GST 216, amount 1,116 |
| No discount or a historical invoice | Existing price, tax, proof and submission behavior |
| Smart Source Import with a discount on the source document | Retain source evidence and the existing net price conversion |

The draft feature covers sale invoices in base selling units. Discounted packing lines, credit or debit notes, and fixed or mixed tax treatments need their own calculation and reconciliation cases.

Discounted drafts are held before FBR validation or submission. The [PRAL DI API v1.12 field table](https://download1.fbr.gov.pk/Docs/20257301172130815TechnicalDocumentationforDIAPIV1.12.pdf#page=12) defines an item discount field. Its JSON examples use zero. Before enabling fiscal reporting, obtain authorized sandbox evidence that the regulator records the expected net sale, discount, GST, MRP and payable amounts from a nonzero discount without a second deduction. Reconcile the accepted item and invoice totals with the TaxNest draft and PDF. This checkpoint covers discounted drafts and leaves the other #313 requirements open.
