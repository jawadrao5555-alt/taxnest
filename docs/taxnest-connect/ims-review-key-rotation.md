# IMS central-review key rotation

The independent central reviewer signs the immutable original IMS identity,
fiscal number and archived evidence hash. The active Ed25519 public key
(`TAXNEST_CONNECT_IMS_REVIEW_PUBLIC_KEY`, base64) is the **only** trust anchor
allowed to authorize a new review. This is independent of vendor grants,
Agent credentials, POS IDs and provider credentials.

## Retained evidence

Keep previously trusted outgoing public keys in
`TAXNEST_CONNECT_IMS_REVIEW_RETIRED_PUBLIC_KEYS`, a JSON array of base64
Ed25519 public keys (default `[]`). These are verification-only trust anchors
for signatures already committed to `connect_ims_central_reviews`, including
reviews produced before this change. They are never used to admit a new
review. The key list is trusted deployment configuration, not request or
database input. Never put private keys in the application configuration.

For a separately authorized rotation, the custodian must:

1. Preserve the outgoing public key in the retained list, retaining any older
   trusted keys as well; verify the prepared config against the archived keys.
2. Replace the active public key with the new key in the same configuration
   rollout. Refresh cached configuration and restart the reconciliation
   workers so no process continues admitting new evidence with retired keys.
3. Check saved originals' central-reviewed status and existing billing ledger
   through authorized read-only routes before allowing further reconciliation.
   If a required trust anchor is absent, historic verification fails closed;
   do not recreate a review or charge to repair it.
4. Keep the old private signing key out of new review operations. If a key is
   suspected compromised, do not automatically retain it as trusted; an
   independently reviewed incident response is required.

Exact retries of an already verified stored signature are read-only; an
alternate signature must be valid under the active key for the same original
and evidence. No retry changes acceptance time, signature, or the charge.
Existing uniqueness constraints and transaction boundaries remain unchanged.

No schema migration or backfill is needed. This procedure does not grant
permission to rotate live keys, send invoices, collect payment or deploy.
