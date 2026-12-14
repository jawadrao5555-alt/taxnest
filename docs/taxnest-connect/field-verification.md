# Original Connect sandbox field verification

At booking, read the current proposed [#521 head](https://github.com/jawadrao5555-alt/taxnest/pull/521) and have the owner select its exact 40-character candidate SHA in the restricted case. Repeat that comparison on test day. If the head moved, stop and select, retest and bind the current candidate. Historical runs in this guide do not select it. This campaign is unbooked. Project records reviewed do not identify an authorized operator, a private enrolled target or a physical printer available for this campaign. Dot coordinates scheduling and the independent reviewer evaluates the evidence. No production use is authorized. A signed-in live Admin page does not supply an isolated QA environment.

## Booking request for the owner

Using the existing restricted project channel, provide one private case per lane or one case with three separately scoped sessions. For each session, record the operator and approver, authorized provider sandbox and tenant/branch, allowed action and time window, approved synthetic test item/rate, and who can review the original provider record. For Local IMS include the registered QA POS and reviewed device, clean Windows installation slot, physical printer and scanner. For PRA include access to a physical printer/scanner for the saved receipt. Select the channel for private binary transfer and the place where unredacted originals may be kept. Send only availability or a non-sensitive case reference to Dot. The owner or provider custodian enters any credential through the approved secret channel.

Dot can offer these three separate bookings in Pakistan time (UTC+5) once the relevant enrollment, operator and witnesses are confirmed. No invitation has been sent or accepted.

| Proposed window | Session and requested participants | Required observation |
| --- | --- | --- |
| First agreed 75-minute slot after Windows and POS enrollment | Local IMS, Lab owner, Windows operator and POS custodian | One reviewed device, one original local acknowledgement, recovered receipt, physical print and reprint. Record central status separately. |
| First separate 60-minute slot with the enrolled DI custodian | FBR DI, DI operator and enrolled sandbox custodian | One standard-rate goods submission, original FBR response and same-identity recovery. |
| First separate 60-minute slot with the PRA custodian and printer | PRA, PRA POS operator and sandbox custodian | One reviewed service submission, original PRA response, recovered receipt, physical print and reprint. |

Replace any missed or unavailable slot. Until the relevant enrollment and authority are confirmed, use only the offline rehearsal below.

## Prepare the private environment

1. The QA custodian checks out the exact candidate on a clean private instance, independently verifies its SHA, provisions an empty disposable database and imports only synthetic fixtures. Use the existing Laravel dependency locks, migrations, native Agent pairing, admin grant screens and service-specific engine. The QA instance has its own OS account, database, keys, mail configuration and worker. Keep production URLs, sessions, credentials, queues, customer data and printers out. Start with fiscal switches off.
2. On the isolated checkout with its locked Composer and Node dependencies installed, run `bash scripts/rc-safe-run -- php scripts/rc-connect-cli-laravel.php --ims`. The `--ims` option is required for the simulated receipt and print checks. This existing guarded rehearsal exercises the Laravel/Agent workflow and simulated printing without external fiscal traffic. Preserve the normal restrictions on that runner. Its result cannot verify an enrolled sandbox provider. A real session uses the separately authorized private sandbox path under operator control.
3. In the private Laravel instance, an existing authorized admin checks **TaxNest Connect** for the active branch and issues a sandbox grant only for the selected service. Resolve the existing Health/Lab owner session, DI company or PRA POS company for that lane. Require the configured enrolled provider scope, supported item classifications and sandbox destination before enabling its dispatch gate. Check that no competing vendor route will send the same original. Retain another lane’s settings unchanged. Keep secrets in approved storage and separate the Local API bearer, scoped Connect grant, native Agent pairing credential and provider credential.
4. Before sending, save the candidate identity, approved scope, original test ID, reviewed sanitized item specification, starting dispatch counter and credential-free scope checks in the private case. The provider custodian keeps any authoritative raw evidence there under the existing retention policy. The portable worksheet exports no source ID, hash of taxpayer data, token, taxpayer number, endpoint, screenshot, QR, invoice payload or receipt number.

## Windows field handoff

The historical [Windows build for a0669ac](https://github.com/jawadrao5555-alt/taxnest/actions/runs/47180814214/job/144519256140) verifies its own source only. Its artifact contains native-window evidence but no EXE or portable ZIP. Historical hashes, installed versions and public installers cannot identify the current candidate’s binary.

The binary custodian obtains the privately retained, independently approved manifest and both binary outputs for the current candidate. If no matching packages are available, build from a clean private Windows checkout of that exact SHA with the locked Node 22.23.2 steps in [the Windows PR workflow](../../.github/workflows/agent-pairing-windows-pr.yml). Use its `npm ci --ignore-scripts` in `pra-agent`, `npm run build:win` with publication disabled, and `pra-agent/scripts/pr-package-evidence.js` with `EXPECTED_PR_HEAD` set to the case SHA to produce the manifest. Record the new binary sizes, SHA-256 and provenance in the private case, and have the custodian approve that manifest independently before transfer. Only approved outputs go to the field computer.

From the separate field-tooling checkout, the custodian stages only the two existing binaries and their sanitized manifest. The Windows operator then verifies the received bytes against the independently delivered manifest and current case SHA. Supply the following environment variables via the private workstation. The stage command requires an existing output parent and a new folder outside the candidate checkout. No command installs, publishes or transmits a binary.

```powershell
# FIELD_CANDIDATE_SHA is the current independently approved #521 SHA.
# FIELD_MANIFEST is the path to the approved, separately delivered JSON.
# FIELD_SOURCE is the exact candidate checkout with pra-agent/dist packages.
# FIELD_TRANSFER is the private handoff directory.
node scripts/connect-field-windows-bundle.cjs stage $env:FIELD_CANDIDATE_SHA $env:FIELD_MANIFEST $env:FIELD_SOURCE $env:FIELD_TRANSFER
if ($LASTEXITCODE -ne 0) { throw 'Private package was not staged.' }
# On the receiving PC, rerun with that PC's independent manifest and received directory.
node scripts/connect-field-windows-bundle.cjs verify $env:FIELD_CANDIDATE_SHA $env:FIELD_MANIFEST $env:FIELD_TRANSFER
if ($LASTEXITCODE -ne 0) { throw 'Do not install the received package.' }
```

Install only on the designated clean QA machine. Verify the displayed Agent version, reviewed native pairing and reporting-off heartbeat. In the isolated Lab setup, the non-impersonated owner selects the active branch and already reviewed native identity while enrollment is enabled and fiscal dispatch remains off. A setup heartbeat alone does not authorize a POS. Start the guarded local listener on numeric loopback and independently verify the native Agent is paired with the private loopback Laravel API. Use the selected physical printer, correct paper and a scanner that does not upload QR data. A portable launch, PDF, virtual printer or spooler notification cannot establish a successful physical installation or print.

A branded web origin, if included in the approved candidate, is a separate private rehearsal. On a clean browser profile use the controlled QA hostname under the custodian’s test namespace with its own trusted TLS certificate, isolated QA routing and the existing owner-issued verification flow. Compare the tenant-facing portal/receipt on the verified host with the original public-label QA host, decode the printed QR privately and check for cross-tenant branding. A pending, expired, revoked or unrelated hostname must never gain another tenant’s identity. Do not configure public DNS for a real customer or change production routing. A browser alias cannot replace the Agent relay’s `127.0.0.1` authority. If private DNS, TLS or host entitlement is missing, record the custom-domain check as unverified and leave the source host untouched.

## Run one original per authorized lane

| Lane | Operator action after private approval | What counts |
| --- | --- | --- |
| Local IMS | Enable only the enrolled Lab sandbox path and correct branch/device. Verify Local API capabilities before explicitly submitting one positive, fully settled mapped service through `POST /connect/local/v1/invoices/ims`. Read the same original via `GET /connect/local/v1/invoices/ims/recovery`. Confirm the physical printer in the Agent before each manual print. | Require `ims_local_accepted`, exact original number and QR, two scannable physical copies and one outbound attempt total. Preserve `central_verification=unknown` unless independent original-bound central evidence exists. Local acceptance alone cannot establish reporting. |
| FBR DI | Confirm the existing native sandbox seller/branch, standard-rate goods item mapping, scoped DI grant, DI intake/dispatch controls and active QA worker. Use `POST /api/connect/v1/fbr_di/invoices` for one supported invoice with `X-Connect-Mode: sandbox-submit`. Recover from the service’s `GET /invoices/recovery` path with the original external invoice ID header. | Require the original native sandbox FBR acknowledgement, `accepted`, matching original number and QR, and one outbound attempt. An approved mock, draft, queued item or 202 supplies no provider acceptance. Record any observed native paper print separately. |
| PRA | Confirm the POS company, active branch, reviewed PRA sandbox POS, matching service/rate mapping and supported cash/card settlement. Use `POST /api/connect/v1/pra_eims/invoices` with the same explicit sandbox-submit mode. Recover the saved original and open its authenticated `GET /api/connect/v1/pra_eims/invoices/receipt` through the existing client. | Require original-bound PRA code 100 with a valid full invoice number, `pra_accepted`, a matching decoded receipt QR and one outbound attempt. Print and reprint the saved receipt. Preserve all digits. Rejection or unknown status supplies no accepted receipt. |

For both Cloud lanes use the full service-prefixed recovery route and the original `X-Connect-External-Invoice-Id` header. Record private before/after counts for submit, read-only recovery and print/reprint. Compare the fetched number and decoded QR privately on the same original. Never send a new invoice because the first response was lost. On a timeout, mismatch, duplicate, rejection, access failure or missing evidence, stop sends, preserve the original hold and request the authorized custodian’s read-only original enquiry. If the provider exposes no approved original enquiry or central status, record the limitation and leave it unresolved. Do not force an ambiguous provider transaction to manufacture a test outcome.

At close the operator disables new sandbox dispatch for the tested scope, reviews queued originals, and preserves attempts for recovery. Do not clear evidence or remove the only active recovery grant while an attempted original still needs reconciliation. When reconciliation is complete, the custodian retires temporary grants/pairing according to the approved plan. Production activation, billing collection and external developer onboarding remain outside this campaign.

## Return a redacted observation

Use [the offline validator](../../scripts/connect-field-evidence.py) on an authorized workstation. It reads at most 2 KiB of pre-redacted JSON from standard input, accepts a fixed vocabulary and does not access a provider, database or network. It does not sanitize arbitrary provider logs. Use a case-specific private local folder, never a tracked file or public PR attachment. Run these commands from the worksheet tooling checkout using a private shell for each lane. First set `PRIVATE_QA_DIR` to an existing restricted folder.

```sh
# FIELD_CANDIDATE_SHA comes from the current approved #521 case.
: "${FIELD_CANDIDATE_SHA:?Select the current exact candidate}"
: "${FIELD_SOURCE:?Select the verified private candidate checkout}"
test "$(git -C "$FIELD_SOURCE" rev-parse HEAD)" = "$FIELD_CANDIDATE_SHA" || exit 2
SHA=$FIELD_CANDIDATE_SHA
LANE=lab_ims
umask 077
: "${PRIVATE_QA_DIR:?Set the existing restricted case directory}"
python3 scripts/connect-field-evidence.py template --expected-sha "$SHA" --lane "$LANE" > "$PRIVATE_QA_DIR/worksheet.json"
# The operator and custodian record observations using only the vocabulary below.
python3 scripts/connect-field-evidence.py check --expected-sha "$SHA" --lane "$LANE" < "$PRIVATE_QA_DIR/worksheet.json"
```

Use `lab_ims`, `fbr_di` or `pra_eims`. The reviewer independently verifies the SHA against the private case. The initial template records no field test. Change `origin` to `simulation` only for a rehearsal or `enrolled_sandbox` for a confirmed session. Set the three prerequisite fields to `confirmed` only after authorization, mapping and isolation have been checked. Allowed response observations include `unobserved`, `uncertain`, `rejected` or the exact accepted status for the selected lane. Record attempts as `unobserved`, `zero`, `one` or `multiple`. Record identity/QR comparisons as `unobserved`, `matched` or `different` and physical output as `unobserved`, `first_print_only`, `reprinted_same_original` or `failed`. Set `restricted_evidence_review` to `reviewed` only after examining the retained evidence. Only a separately verified original permits `ims_central=verified_original`.

Exit 2 means invalid input, exit 3 means a hold or incomplete observation, and exit 0 means a syntactically complete field packet is ready for independent review. It is self-reported. The independent reviewer compares the worksheet with the case’s private original evidence before making any acceptance finding. No worksheet grants release or overrides owner approval.
