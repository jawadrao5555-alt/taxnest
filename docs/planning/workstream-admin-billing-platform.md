# Prepare Admin billing and shared-platform workstream

## Source snapshot

Baseline main: `81023d1eadda8d31a06d0c0a026e50659d8dea9a`. These are the source heads audited for this workstream. Recheck each before final integration.

- [#472](https://github.com/jawadrao5555-alt/taxnest/pull/472) at `e3a0ca361d30528a635ddbaaeccbce3949723033`
- [#423](https://github.com/jawadrao5555-alt/taxnest/pull/423) at `c3eccf1ab54affaa853e4993940b700fbf5d934a`
- [#402](https://github.com/jawadrao5555-alt/taxnest/pull/402) at `bae51874d3eb8c9352490ba0f41f3706b4e0dbaf`
- [#401](https://github.com/jawadrao5555-alt/taxnest/pull/401) at `16445f41f1549b6c9b4b21a04572251651324c8d`
- [#374](https://github.com/jawadrao5555-alt/taxnest/pull/374) at `c3a1f6936e48f2ffc13acfc27d1977655a8472c3`
- [#264](https://github.com/jawadrao5555-alt/taxnest/pull/264) at `c4b42f42da76473a3ed71f96b7bfe77eaa2f08ad`
- [#337](https://github.com/jawadrao5555-alt/taxnest/pull/337) at `cb3bcea0d0a3e6a97a0a2d5c665b7fd489a9bff8`
- [#395](https://github.com/jawadrao5555-alt/taxnest/pull/395) at `39ec256c2c116b4cfe236d074b7a918bfe0905ed`
- [#403](https://github.com/jawadrao5555-alt/taxnest/pull/403) at `b5a0e8ff41dd2b2cc5e17ac904122e6e86c55c13`
- [#321](https://github.com/jawadrao5555-alt/taxnest/pull/321) at `007070b434b1931f773558d8016185ba99cdf466`
- [#320](https://github.com/jawadrao5555-alt/taxnest/pull/320) at `cf808cd9ea0587a2241412968d38a36129a54e4f`
- [#319](https://github.com/jawadrao5555-alt/taxnest/pull/319) at `0c50c289a33d2be60bdb0da610a0ec841f3e9c22`
- [#316](https://github.com/jawadrao5555-alt/taxnest/pull/316) at `681e2645cbde404a1f4a282e6f8d9961bf1c70f0`
- [#301](https://github.com/jawadrao5555-alt/taxnest/pull/301) at `cc20a767426717f792a02248c9bd230a9ba09ad9`

## Work and acceptance

| Source | Remaining verification or implementation |
| --- | --- |
| #472 | Verify product-specific and old Company IDs, aliases, sequence concurrency, archived reservation and installed Agent pairing before any migration change. |
| #423, #374, #264, #316 | Reconcile carried billing against #422, #433 and #476. Complete remaining billing periods, exact pricing, renewal, failed payment/retry, entitlements and cancellation. Coordinate quote and pricing coverage with #512. |
| #402, #401, #319, #337, #395 | Verify company/branch-scoped usage, collections, Live Ops, Agent evidence, standalone reporting and franchise permissions. Route shared healthcare dependencies to its workstream. |
| #320, #321, #403, #301 | Complete remaining access, retention, onboarding and accessibility outcomes. Retire cross-workstream planning trackers only after each linked requirement is resolved. |

## Scoped Agent Health verification

Current base: `2bcf74ba5a964359b522b6d8ecadcc0c2b85278d` (#511).

Admin Live Ops now displays an overall state and each reported counter's heartbeat state when a super admin runs Agent Health for a selected company. A registered counter with no recorded heartbeat is Unknown, an older heartbeat still reports Offline, and fresh measured counters retain the existing healthy status. The original diagnostic payload retains its routing booleans.

The focused formatter and complete Live Ops feature suites passed on native PHP 8.4.28 with **101 tests and 469 assertions**. The authenticated Admin route test checks the rendered states across heartbeat changes and excludes a second company's device. The standalone PHP reproduction also covered missing telemetry and mixed counter order.

The Company ID migration and installed Agent pairing, billing lifecycle, broader Admin browser acceptance and cross-product Live Ops requirements remain tracked above.

## Final release

This draft stages the scope and acceptance ledger. Resolve demonstrated gaps against current main and record tests and acceptance against the exact module head. The module branch is reviewed before it is integrated into the final consolidated release. Its CI does not substitute for fresh combined CI on that release. Keep the source and module PRs open until the approved final squash SHA is deployed and live verification passes for the covered requirements. Keep any partially covered source open until its outstanding work is accepted.
