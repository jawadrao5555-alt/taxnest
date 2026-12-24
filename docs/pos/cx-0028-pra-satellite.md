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
