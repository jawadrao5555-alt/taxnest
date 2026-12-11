# Connect private QA · Agent 1.13.54

Candidate `f5b6abb8035a1abfb8a5edfdf451eddc84271698` is proposed for field testing only. Confirm the owner selected that exact [#521 head](https://github.com/jawadrao5555-alt/taxnest/pull/521) before testing. Stop if it changes. Keep all originals, completed sheets, credentials and binaries in the restricted case. All three sheets start unobserved. No release is authorized.

No binary or approved manifest is included. Build privately from this exact source. Do not reuse older hashes. The verifier rejects the transfer manifest and its hard links as approval. A copy alone cannot prove provenance. Obtain a separately reviewed manifest through the restricted channel.

## Private Windows preparation

Extract this kit outside a fresh full checkout on an isolated Windows x64 builder with Git, Python 3.10+, Node 22.23.2 x64 and npm. Check SHA256SUMS against the trusted copy. Use an unsigned QA environment without production credentials. Dependency downloads are required. From this extracted folder in PowerShell, set the paths to restricted locations and run

```powershell
$sha = 'f5b6abb8035a1abfb8a5edfdf451eddc84271698'
$src = 'C:\QA\clean-source'
if ((git -C $src rev-parse HEAD) -ne $sha) { throw 'Wrong source' }
py -3 private-build.py $src C:\QA\new-measurements.json
if ($LASTEXITCODE) { throw 'Stop before transfer' }
```

An independent custodian reviews the source, EXE, portable ZIP and measurements. Obtain the approved manifest separately. Never substitute the disposable workflow manifest or self-approve. Only then stage to a new private folder and verify again on receipt using the independently supplied manifest.

```powershell
node scripts/connect-field-windows-bundle.cjs stage $sha C:\QA\approved.json $src C:\QA\transfer
if ($LASTEXITCODE) { throw 'Stop transfer' }
node scripts/connect-field-windows-bundle.cjs verify $sha C:\QA\approved.json C:\QA\transfer
if ($LASTEXITCODE) { throw 'Reject package' }
```

Follow field-verification.md in the exact checkout for the full restricted procedure. Local IMS requires a reviewed enrolled POS, clean install, one original acknowledgement, recovery, physical print and reprint, QR comparison and separate central evidence. DI requires an enrolled sandbox, approved goods mapping and original FBR recovery. PRA requires an enrolled service POS, original USIN, recovery and physical print, reprint and QR comparison. A missing response requires original reconciliation before any further attempt. Keep each service independent.

## Candidate checks

This candidate withholds sandbox intake responses if local pairing or running state is lost during submission or recovery. It replaces the loopback listener after Agent re-pairing, binds PRA recovery to the saved request, rejects case-variant DI acknowledgement collisions, refuses inactive custom-domain tenants and accepts only a bounded PNG at the attended print boundary. An unknown outcome must be reconciled using the original identifier. Do not repeat the submission.

No Windows measurement from an earlier candidate applies. Rebuild both private artifacts and obtain independent approval for this exact source and these exact bytes.

Before using the extracted kit, obtain the standalone verify-unpacked.py from the matching case in a trusted checkout. Keep that verifier and the archive outside the extracted directory. Run `py -3 verify-unpacked.py field-kit.zip C:\QA\unpacked` and stop on any failure. The standalone review-lanes.py checks separate private worksheet copies against the pinned validator. Neither script approves an installation or a transaction.
