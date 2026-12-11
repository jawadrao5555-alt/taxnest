# Connect private QA · Agent 1.13.54

Candidate `7993153513a0122d9cacd6b15a5bc0d19de2659a` is proposed for field testing only. Confirm the owner selected that exact [#521 head](https://github.com/jawadrao5555-alt/taxnest/pull/521) before testing. Stop if it changes. Keep all originals, completed sheets, credentials and binaries in the restricted case. All three sheets start unobserved. No release is authorized.

[Windows job](https://github.com/jawadrao5555-alt/taxnest/actions/runs/47688379716/job/146205029285) built and measured two disposable outputs. Its measurements are in windows-qa-build.json. The job retained only test evidence. This kit contains no executable installer. A private rebuild can differ and needs independent approval of its own hashes.

## Private Windows preparation

Extract this kit outside a fresh full checkout on an isolated Windows x64 builder with Git, Python 3.10+, Node 22.23.2 x64 and npm. Check SHA256SUMS against the trusted copy. Use an unsigned QA environment without production credentials. Dependency downloads are required. From this extracted folder in PowerShell, set the paths to restricted locations and run

```powershell
$sha = '7993153513a0122d9cacd6b15a5bc0d19de2659a'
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
