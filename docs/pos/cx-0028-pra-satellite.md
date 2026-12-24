# CX-0028 · Restaurant continuity after #707

Stacked on #707 at 9d90129622e32325c6ac480aa60bb6249d2f0665. Keep Draft until protected deployment, callback and official modern 1.13.67 publication are verified. Reconcile the incremental changes against the deployed squash before review. Modern candidate 1.13.68 only.

| Journey | Acceptance before rollout |
| --- | --- |
| Separate cashier PC | Enroll online with a dedicated cashier identity and device credential. One primary encrypted journal owns the table, stock, kitchen job and settlement. Cut WAN, race requests, lose the reply, restart, check immutable IDs, revoke, and prove no fallback writer. |
| Rider | Require an authorized original and one collector. Prove disconnected dispatch, collection, competing reassignment and receipt recovery without creating a second bill. |
| Offers | Bind product, signed price, outlet, validity window and quantities through replay. No stacking, stale repricing or invented approval. |
| Recalled edits | Bind the original lines, revision, recipe and stock to each kitchen delta. Resolve conflicts before taking cash. |
| Close | Reconcile all new origins before a signed freeze, one owner preview and one report. |

Use synthetic records only. Physical outlet, printer, installed client, operating system key storage and fiscal acceptance remain separate. Never reissue an uncertain print or payment. Retain all original journal data for rollback.

## Dedicated cashier test path

The current candidate supports one dedicated client PC for one cashier and drawer. Both installations require valid company enrollment, Offline Mode and a positive Local Core heartbeat. Use a fresh client with no existing counter journal or open POS. On the primary sign in as the restaurant POS admin, enable LAN TLS and obtain the current authenticated snapshot. In the Agent LAN panel, open **Pair one extra restaurant cashier PC**, specify the host drawer ID if required, then **Create invitation**. Transfer the private invitation directly. Never paste it into a support ticket. On the client select **Use this PC only as cashier client**, open POS and sign in online with the separate cashier account within three minutes.

The signed-in host must stay open and reachable on LAN. Only the primary writes the journal. The client uses the restricted Hold and cash interface for dine-in or takeaway. No independent till, offline enrollment, guest draft recovery, card authorization or provider acceptance. After WAN loss check the original under Held Orders and recent local cash sales before re-entering anything. A confirmed local save can still be pending sync. Revoke host access to stop the client immediately. Cloud role changes take effect on authenticated recheck or lease expiry. Re-enrollment is deliberately gated by existing writer leases. Do not reuse a client as a standalone writer or remove the app profile.

The additive lease migration preserves client and ticket bindings during rollback. Before reverting application code stop paired counters, reconcile original events and kitchen outcomes, revoke access, and let outstanding grants expire. Retain all journal files. Reverting to an older cloud cannot enforce the new client fence.

Local tests exercise the Laravel endpoint separately from two Node processes using real TLS over loopback, encrypted Local Core, Desktop IPC and the browser command adapter. Authentication responses and OS key storage are synthetic in the Node test. The installer, actual shop network, physical printers, and an uninterrupted full Electron-to-Laravel pairing and close still require verification.
