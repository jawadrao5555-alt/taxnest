# DI environment display and special tax acceptance

## Release baseline

This branch keeps the deployed #524 tree at `c9c1941b2aaca993b612ec51f662ca051aa1e516` and adds regression coverage and this record only. No invoice submission, rate change, customer configuration change or Windows Agent update is part of this release.

- [#458](https://github.com/jawadrao5555-alt/taxnest/pull/458) at `20aa5d8c40fb8903f1d153a0ddaa3f1e20f09fa9`
- [#456](https://github.com/jawadrao5555-alt/taxnest/pull/456) at `475904fb6e0c5d9fa7e545fddf452fbc58489eb1`

## Evidence and acceptance boundaries

- #458 shipped through [#461 live verification](https://github.com/jawadrao5555-alt/taxnest/actions/runs/45772501176/job/139748482401#step:6:1). Preserve the newer header, mobile sidebar and tax changes. The active company determines the dashboard label. Admin access mode is separate. The acknowledgement title uses the response environment and falls back to a neutral title when absent.
- #456 shipped through [#476 live verification](https://github.com/jawadrao5555-alt/taxnest/actions/runs/46033484587/job/140623527644#step:6:1). The current baseline retains the special-rate implementation, subsequent Lab guard and expanded Sandbox checklist. Do not replace these files with older source copies.

## Checks required on the release head

- PR checks: dashboard tests for two signed-in tenants, view-only and management sessions, and the existing DI packing suite for direct/packed quantities, mixed tax, per-kg FED, saved totals, PDF and payload. Require dependency audit, MariaDB, hosted browser and final validate.
- Hosted DI bounded reads: check both exact company labels at 1366 and 390 px, then navigate to Madadgar with the existing owner checks.
- DI financial browser: save and reopen synthetic drafts including retail cement. Exercise the real modal with synthetic Sandbox, Production and missing environment responses at both widths. This tests presentation only. Also check the separate withholding browser run when triggered.
- Record results on the PR. The checks above describe coverage and do not imply a pass.

## After deployment

Verify exact landed SHA and live verification before any closure. Recheck source heads and all requirements independently. Keep #456 open until authorized actual Sandbox SN021 (bulk and retail-packed cement) and SN022 (potassium chlorate) validation and acknowledgement results are reviewed per [the scenario checklist](di-special-tax-rates.md). No real fiscal acceptance is claimed here. Keep #458 open if any display or persisted-response evidence is missing.
