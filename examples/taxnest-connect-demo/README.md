# TaxNest Connect third-party demo

An independent Node.js CLI for the sandbox invoice intake contract observed on TaxNest #501 at `033f4bfa874051e155936c6b2edbcba58d297dbf`. No application routes, database migrations, dispatch code or runtime dependencies are installed.

```sh
node examples/taxnest-connect-demo/demo.mjs
node --test examples/taxnest-connect-demo/demo.test.mjs
```

By default the client starts an in-memory mock on a temporary loopback port. It sends a synthetic PKR 100 invoice, retries the same body, and checks the original reference via status lookup. The mock has no fiscal transport, emits no fiscal number or QR, and its state does not survive restart. It compares exact bytes, not the gateway’s canonicalization. Its passed tests are not proof of provider acceptance.

## Authorized isolated fixture only

1. The QA operator must verify the isolated test deployment and disposable database through its trusted configuration. Confirm that Connect intake is enabled, the Lab IMS bridge is **off**, the fictional branch grant is sandbox-only, and no provider transport or production credentials are available. Do not use production data or settings.
2. Seed one synthetic accepted-for-intake fixture through a trusted QA setup, and retain its opaque reference. Expected state is `received`, no fiscal number/QR, and no central verification. Supply a separate `DEMO-` ID for the client to submit. The CLI's preflight checks the known reference using the same sandbox credential and refuses to POST if the result does not match. This verifies access to a fixture only; it does **not** independently prove deployment isolation or disabled dispatch.
3. Run the client on the isolated host against its numeric loopback listener. If the deployment is on a separate QA host and the operator has authorized SSH access, use a private SSH local port forward bound to `127.0.0.1` and verify the SSH host identity via the approved setup. Only forward to the verified QA listener; never use a public tunnel or a localhost proxy to production. Prefer the on-host option if the destination cannot be confirmed.
4. Provide the temporary sandbox credential privately in `CONNECT_DEMO_SANDBOX_TOKEN`, not as a command-line argument or in Git. Run:

```sh
node examples/taxnest-connect-demo/demo.mjs --local-sandbox http://127.0.0.1:8000 DEMO-001 <known-synthetic-reference>
```

Use a new ID only for a new scenario; for recovery keep the original identifier and payload. The client disallows redirects and non-loopback endpoints and never prints API credentials, fiscal codes or QR content.

## Remote destination hold

Do not point this tool at a public deployment. #501 does not expose a trusted authenticated preflight attesting that the deployment is isolated and that fiscal dispatch is disabled. A sandbox-scoped credential, HTTPS certificate, or sandbox invoice response alone does not prove those properties. Direct HTTPS submissions remain disabled pending a verified sandbox-only hostname and a trusted pre-submit environment/dispatch contract. There is no production submission or claim of FBR acceptance in this demo.
