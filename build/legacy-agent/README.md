# PRA Agent legacy release rules

Maintain separate Windows 10/11 and legacy x86 downloads and update channels. The legacy target is Windows 7 SP1, Windows 8 and Windows 8.1. Publish support claims only for tested operating systems.

Legacy x86 starts at v7.0.0 and uses the 7.x series. Keep the modern app on its own version sequence. Display the Legacy x86 label alongside the version in release notes and downloads.

For every change to the modern PRA Agent, review legacy applicability in the same development cycle. Reuse shared billing, fiscal, queue and printing logic. Keep platform adapters and packaging separate. Record the legacy implementation and test evidence with the feature, or track the specific compatibility blocker and remaining work. A legacy platform blocker must not hold back the modern release.

Release legacy work in this order:

1. Online connection, company/device pairing, billing and silent receipt/KOT printing. Pilot first on ShabbirComputer, then verify Windows 8 and 8.1.
2. A separate legacy update feed. Test update and rollback with pending records and confirm that neither agent accepts the other package. Enable automatic updates only after those checks pass.
3. Incremental offline features, using the current modern agent as the parity baseline. Verify offline startup, receipts and KOT, queue durability, reconnect and duplicate prevention before enabling each capability.
