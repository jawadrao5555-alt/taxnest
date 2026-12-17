# Windows Agent download refresh

The same canonical inventory serves the public Downloads card and its modern
EXE/ZIP links. Without this opt-in, the existing 10-minute application cache is
unchanged. Old x86 download handling and update policy are separate.

The optional completion workflow never checks out triggering code and cannot
write releases. It is dormant unless repository variable
`TAXNEST_AGENT_DOWNLOAD_REFRESH_ENABLED` is explicitly true. The app route
also defaults off via `AGENT_DOWNLOAD_REFRESH_ENABLED`. Review workflow-run
claims and audience, shared cache and lock support across app nodes, and the
protected deployment and release ordering before any owner-authorized opt-in.
The separate OIDC audience grants only an exact-version cache refresh; it
cannot mint or use approval credentials, write files, publish assets, or
modify any release. Unknown/mismatched releases and stale callbacks do not
invalidate the cache. An idempotent historical build may get a non-success
response rather than replace a newer release. A failed callback does not
affect the actual Windows release, and the normal cache interval remains.

After approved rollout, check the public card plus both modern links and
compare the reported version, SHA-256 and manifest source to the actual
successful release. Separately verify the signed installed Windows upgrade,
pairing/queue retention and reboot recovery on authorized hardware; redirected
headers or artifact hashes alone do not prove installed behavior.

Android website/cohort publication is separate. Confirm each of the seven
public cards maps to its own expected APK, version and signed artifact, then
verify installed updates and device workflows independently. Passing hashes
or endpoint availability do not establish card mapping, upgrade behavior,
or physical operation. Do not conflate this with Android OTA.
