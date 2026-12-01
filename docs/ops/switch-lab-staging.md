# Lab transfer rehearsal

This is a local/testing **staging** command, not a way to switch a live lab or to submit fiscal documents. It persists a separate encrypted rehearsal dataset. It does not post transactions, write to clinical or billing ledgers, or attach files to a patient portal. Run against a dedicated database with QA keys and keep fiscal and other external services disabled. Use fictional data for development, CI and screenshots. Use real extracts only in a separately approved environment and with the customer's documented authorization.

## Rehearse an initial batch

1. Confirm the QA lab company and active QA branch IDs. Use a stable opaque source code per vendor/export instance and the authorization ticket code. Never put patient identity or credentials on the command line.
2. Export separate datasets in dependency order: patients and tests first; then orders, samples, results, invoices, payments, balances and stock. Save spreadsheet paste as UTF-8 tab-separated text and use `--delimiter=tab`. Do not recalculate IDs or auto-convert MRNs to numbers in the spreadsheet. When using named source headers, supply `--map=canonical=header` once for each required field and each optional field to preserve; unmapped columns are intentionally ignored.
3. Separately obtain the count for that exact export scope. For invoices, payments and balances separately obtain the total in integer paisa. Preview the exact export:
   ```sh
   php artisan switch:stage-lab 12 34 synthetic-old-lab --dataset=patients \
     --file=/private/qa/patients.csv --authorization=QA-001 --expected-records=1
   ```
4. Review the row-number/error-code manifest and the expected counts/totals. Apply only with the returned `--apply=<approval_digest>` after the responsible operator verifies the manifest. The digest binds source bytes, company, branch, source, ticket, schema, selected fields and independent totals. It is not proof that an outside approver verified the underlying authorization ticket. The command is intended for a privileged local QA operator, not vendor users.
5. Run `php artisan switch:stage-lab 12 34 synthetic-old-lab --reconcile`. Compare all dataset counts against the independent source snapshot. Check invoices, payments and balances in paisa and require zero invoice balance mismatches. A financial arithmetic match is **not** cutover approval or proof of clinical equivalence.

Patient previews show source row numbers for MRNs that already occur in the company's QA ERP records or exceed the ERP's 32-character limit. Review these rows manually before planning a native import. Archived records and other branches of the same company count toward MRN collisions.

Every dataset requires `source_id`, original `source_date` (ISO YYYY-MM-DD) and a monotonically increasing positive integer `source_revision`.

| Dataset | Additional required columns |
| --- | --- |
| patients | `mrn,name` |
| tests | `test_code,name,amount_paisa` |
| orders | `patient_id,test_id` |
| samples | `order_id,barcode` |
| results | `sample_id,report_ref,result,verified_date` |
| invoices | `patient_id,invoice_number,amount_paisa`; optional `fiscal_reference` preserved as text |
| payments | `invoice_id,payment_reference,amount_paisa` |
| balances | `invoice_id,amount_paisa`, including a zero balance row for settled invoices |
| stock | `stock_code,quantity,unit` |

These are minimal staging schemas. Orders with multiple test lines, binary reports, refunds, lot/expiry stock, report signatures and timestamp/time-zone fidelity need vendor samples and clinically reviewed native mappings before a full cutover.

## Repeat extracts and failure recovery

- An exact repeated apply returns the original batch summary. On cumulative or incremental exports, identical records are unchanged; edits require a higher source revision. Duplicate/ambiguous identity, attempts to reassign history, stale edits and mismatched counts/totals block the whole batch. Previous encrypted values are preserved for review. Keep the QA encryption key stable throughout the rehearsal and follow authorized key retention procedures.
- Keep source software operational. A rejected batch makes no writes. For a previously accepted wrong extract, do not refresh migrations or erase a shared database. Preserve the manifests, recover the disposable QA database from an approved pre-batch snapshot, or review a corrected higher source revision. An operator-facing compensating undo workflow is not implemented.
- Before eventual cutover, freeze the source at an agreed boundary, get a final export, stage the delta, independently reconcile clinical report coverage and finance, exercise restoration, then get owner sign-off. Promoting staged rows into live modules, user-facing import/approval screens and switching billing are explicitly not implemented by this rehearsal. Historical fiscal references are stored as data and are never sent to IMS.

## Browser rehearsal (opt in, QA only)

In a disposable local/testing environment set `TAXNEST_SWITCH_LAB_REHEARSAL_BROWSER=true` before loading app configuration. Sign into the synthetic healthcare owner and open **Lab → Historical transfer rehearsal**. The link is absent by default; staff roles cannot open the route, and the route cannot run in production. Pick an in-company QA branch and enter the stable source code. Choose a dataset, set the delimiter, supply the approval ticket and independent reconciliation numbers, then paste or upload exactly one synthetic extract.

Use **Preview**. The screen displays counts and error codes but never the source rows. To stage, re-enter the exact same values and extract, tick the approval box, and press **Apply to QA staging**. The preview digest is tied to the signed-in owner/session and the exact extract; no upload/paste is retained in the page or session. Apply journals the authenticated actor ID. Use **Reconcile** with the same source and branch. Counts and arithmetic checks are not a live import or live cutover.
