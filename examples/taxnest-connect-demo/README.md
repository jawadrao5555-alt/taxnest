# TaxNest Connect third-party demo

An independent Node.js CLI for the sandbox invoice intake contract observed on TaxNest #501 at `033f4bfa874051e155936c6b2edbcba58d297dbf`. No application routes, database migrations, dispatch code or runtime dependencies are installed.

```sh
node examples/taxnest-connect-demo/demo.mjs
node --test examples/taxnest-connect-demo/demo.test.mjs
```

By default the client starts an in-memory mock on a temporary loopback port. It sends a synthetic PKR 100 invoice, retries the same body, and checks the original reference via status lookup. The mock has no fiscal transport, emits no fiscal number or QR, and its state does not survive restart. It compares exact bytes, not the gateway’s canonicalization. Its passed tests are not proof of provider acceptance.

For an independently authorized **local test instance** of #501, verify the application is in intake-only sandbox mode with its Lab IMS bridge disabled, and grant a fictional branch a sandbox credential using the existing admin workflow. Make that credential available privately to the local process via `CONNECT_DEMO_SANDBOX_TOKEN` and run:

```sh
node examples/taxnest-connect-demo/demo.mjs --local-sandbox http://127.0.0.1:8000 DEMO-001
```

A loopback address alone does not prove an application is safe; do not point the command at a tunnel or reverse proxy to a live instance. For a new scenario, use a new `DEMO-` identifier. For retry or recovery, keep the original identifier and payload. The client disallows redirects and non-loopback endpoints and never prints API credentials, fiscal codes or QR content.

Scope: contract demonstration only, not a production fiscal client, no production configuration and no claim of real FBR acceptance.
