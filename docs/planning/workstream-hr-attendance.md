# Prepare commercial HR and Attendance workstream

## Source snapshot

Baseline main: `81023d1eadda8d31a06d0c0a026e50659d8dea9a`. These are the source heads audited for this workstream. Recheck each before final integration.

- [#478](https://github.com/jawadrao5555-alt/taxnest/pull/478) at `d361b25ce0c62c2a0227d169dc4ddd70b0c509f3`
- [#440](https://github.com/jawadrao5555-alt/taxnest/pull/440) at `ebe3a39878012474003bdef6d7fcf0b28c41085a`
- [#439](https://github.com/jawadrao5555-alt/taxnest/pull/439) at `67dc4a47f16ab7303ca34ece997a33fc8684c48a`
- [#438](https://github.com/jawadrao5555-alt/taxnest/pull/438) at `333b4abb35cd33047e19eec1085f1f9e93244a52`
- [#437](https://github.com/jawadrao5555-alt/taxnest/pull/437) at `1aa8f8a7add6aa97929538094974eb8ac45a6205`
- [#436](https://github.com/jawadrao5555-alt/taxnest/pull/436) at `be3acf86418dfcc99c8c872d5f4948953959094e`
- [#435](https://github.com/jawadrao5555-alt/taxnest/pull/435) at `360a593c1017c05e4c41fa1f10d265f050f8696d`
- [#434](https://github.com/jawadrao5555-alt/taxnest/pull/434) at `f5cbdfad4963695842a27efca8b02a1003b23075`

## Work and acceptance

| Source | Remaining verification or implementation |
| --- | --- |
| #478, #434, #440 | Use current HR runtime and #478 implementation as reference. Complete remaining standalone activation, company linkage, subscriptions, permissions and effective-dated workspace policies. |
| #435, #437, #438 | Complete and verify schedules, raw punches, corrections, leave, exits, payroll, locked periods and bonus rules against existing data. |
| #436, #439 | Verify supported mobile and biometric distribution, duty-only consent, PIN/device mapping and duplicate-safe offline sync. Real phone or hardware evidence remains required where applicable. |

## Current-main verification

The branch includes `f7cde2ea6d2e64d7d84a020a991ac9f3b7341169` (#518). It carries linked workspace provisioning and recipient-bound employee invitations.

- Native PHP 8.4.28 passed 18 HR feature tests and 360 assertions. Coverage includes ownership and tenant boundaries, login and two-step verification, invitation expiry and revocation, employee-only membership, attendance, reviewed leave and field duty, and frozen payroll exports.
- Healthcare attendance, existing POS payroll output and synthetic biometric import/ADMS regressions passed 33 tests and 132 assertions on the same tree.

Commercial subscriptions and entitlement rollout, mobile distribution and supported physical biometric hardware acceptance remain open. The biometric suite exercises server-side fixtures and import handling.

## Reviewed attendance corrections

Employees can request a check-in or check-out correction for their own shift. A different workspace member with attendance approval can accept or reject the request. Original punches and each review are retained. Attendance reports show approved times alongside recorded punches, and an approved arrival can satisfy the arrival requirement for a normal checkout.

Native PHP 8.4.28 passed 51 tests and 545 assertions across standalone HR, the existing Healthcare attendance flow, and synthetic POS biometric ingestion and import. Verification covers duplicate requests and decisions, rejected attempts across workspace and employee boundaries, an overnight shift, and preservation of recorded times. A disposable MariaDB 10.6.23 completed the new migration. Loopback Chromium accepted an employee request at 390px and a second user's approval at 1366px, then displayed the corrected and original times together.

## Final release

This draft stages the scope and acceptance ledger. Resolve demonstrated gaps against current main and record tests and acceptance against the exact module head. The module branch is reviewed before it is integrated into the final consolidated release. Its CI does not substitute for fresh combined CI on that release. Keep the source and module PRs open until the approved final squash SHA is deployed and live verification passes for the covered requirements. Keep any partially covered source open until its outstanding work is accepted.
