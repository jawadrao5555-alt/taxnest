# TaxNest Connect third-party demo

An independent Node.js CLI for the sandbox invoice intake contract observed on TaxNest #501 at `2ee561133f137146fc8e8fa5e45a984decdd7262`. No application routes, database migrations, dispatch code or runtime dependencies are installed.

```sh
node examples/taxnest-connect-demo/demo.mjs
node --test examples/taxnest-connect-demo/demo.test.mjs
```

By default the client starts an in-memory mock on a temporary loopback port. It sends a synthetic PKR 100 invoice, retries the same body, and checks the original reference via status lookup. The mock has no fiscal transport, emits no fiscal number or QR, and its state does not survive restart. It compares exact bytes, not the gateway’s canonicalization. Its passed tests are not proof of provider acceptance.

## Authorized isolated fixture only

1. The QA operator must verify the isolated test deployment and disposable database through its trusted configuration. Confirm that Connect intake is enabled, the Lab IMS bridge is **off**, the fictional branch grant is sandbox-only, and no provider transport or production credentials are available. Do not use production data or settings.
2. Seed one synthetic accepted-for-intake fixture through a trusted QA setup, and retain its opaque reference. Expected state is `received`, no fiscal number/QR, and no central verification. Supply a separate `DEMO-` ID for the client to submit. The CLI first makes an authenticated `GET /api/connect/v1/capabilities` and requires the v1 sandbox FBR POS grant, dispatch OFF, intake-only readiness, no production support, and the legacy service schema. It then checks the known reference with the same credential. Either failure stops before any POST. Every POST includes `X-Connect-Mode: intake-only`; the server rejects it if the dispatch flag is no longer OFF, including after a successful preflight. The operator must still independently verify deployment isolation.
3. Run the client on the isolated host against its numeric loopback listener. If the deployment is on a separate QA host and the operator has authorized SSH access, use a private SSH local port forward bound to `127.0.0.1` and verify the SSH host identity via the approved setup. Only forward to the verified QA listener; never use a public tunnel or a localhost proxy to production. Prefer the on-host option if the destination cannot be confirmed.
4. Provide the temporary sandbox credential privately in `CONNECT_DEMO_SANDBOX_TOKEN`, not as a command-line argument or in Git. Run:

```sh
node examples/taxnest-connect-demo/demo.mjs --local-sandbox http://127.0.0.1:8000 DEMO-001 <known-synthetic-reference>
```

Use a new ID only for a new scenario; for recovery keep the original identifier and payload. The client disallows redirects and non-loopback endpoints and never prints API credentials, fiscal codes or QR content.

For a saved synthetic reference, run a read-only check without creating or retrying an invoice:

```sh
node examples/taxnest-connect-demo/demo.mjs --local-status http://127.0.0.1:8000 <known-synthetic-reference>
```

This performs only the same authenticated capability check and a GET of the specified reference, with exact-reference and intake-only validation. It requires the same operator-verified isolated listener and temporary credential. It does not verify fiscal acceptance.

To rehearse recovery of an already seeded synthetic invoice by its original external ID, retain the known reference separately as an independent safety check:

```sh
node examples/taxnest-connect-demo/demo.mjs --local-recover http://127.0.0.1:8000 DEMO-001 <known-synthetic-reference>
```

This read-only command requires `external_invoice_recovery_supported: true` during the same intake-only preflight, and checks the authenticated `receipt_status_contract`: local acknowledgement does not imply central reporting, uncertain results use the fixed v1 recovery GET without resubmission, and sandbox has no commercial metering. It then sends the original ID only in the `X-Connect-External-Invoice-Id` header on GET. It compares the returned reference with the known fixture. Missing or inconsistent recovery capabilities, a 404, mismatched status/reference, or unsafe fiscal data stops the command; it never falls through to a POST. This demonstration intentionally requires a known reference; it is not a production lost-reference recovery procedure. Avoid logging the ID header or bearer credential.

## Remote destination hold

Do not point this tool at a public deployment. The authenticated capabilities API verifies the active grant and dispatch setting; it is not a deployment-isolation or hostname attestation. A sandbox token, HTTPS certificate, or invoice response does not prove isolation either. Direct HTTPS submissions remain disabled; only the independently verified private loopback setup is supported. There is no production submission or claim of FBR acceptance in this demo.

## Internal production read-only smoke client

The original sandbox CLI above is unchanged. After a separately approved deployment, the TaxNest team can use the vendor-facing production API from an external machine without inviting a real vendor or enabling the sandbox workspace. This client uses only authenticated GETs to TaxNest's fixed HTTPS origin. It does not submit, retry, charge, issue a key, generate a bill, or make a provider call. An HTTP 2xx guide or receipt is not fiscal acceptance.

Use Node.js 20+ and provide the **approved, service- and branch-scoped** key via the process environment `TAXNEST_CONNECT_KEY`; never paste a key into a terminal command, ticket, chat, or test file. Set the shell variable `ORIGINAL_ID` to a known authorized existing original when asked for recovery. Start with the guide, then only read or preview the authorized original:

```sh
node production-readonly.mjs fbr_pos guide
node production-readonly.mjs fbr_pos recover "$ORIGINAL_ID"
node production-readonly.mjs fbr_pos receipt "$ORIGINAL_ID"
node --test production-readonly.test.mjs
```

Use `fbr_di` or `pra_eims` for guide and recovery with that service's independently approved key. The status summary suppresses IDs, fiscal numbers, and body content. For Lab, a local accepted result does not prove central reconciliation. Separately authorized live testing must match the saved original to the provider number and applicable QR, verify physical print where needed, and confirm only one paid usage charge on the original using billing evidence. No fiscal-write harness is included; don't workaround recovery by resubmitting.
