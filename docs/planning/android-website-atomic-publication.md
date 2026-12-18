# Android website publication candidate (#572)

This applies to the existing seven Android website downloads only. It does not change Windows Agent release discovery, native app code, signing, or V3 OTA. Existing static APKs and launch metadata are the fallback only before the first complete activation. Once an active fleet exists, disable the publication flag to freeze it, not to fall back to older bytes.

Publication needs both the owner-controlled `android-website-publish` Actions environment approval and explicitly enabled server configuration (`TAXNEST_ANDROID_WEBSITE_PUBLISH_ENABLED`, default off). The staged write API requires the exact GitHub workflow, main ref, manual event, intended audience, and environment subject. The workflow verifies a successful protected beta run, exact approved source, provenance, full seven-app manifest, and the existing signer certificate fingerprint before uploading. It holds no signing credentials.

Uploads verify exact size, SHA-256, package, and version, then install immutable hash-addressed private objects. A successful upload never changes a public link. Retry after interruption is safe: stage the same candidate, then activate only once all seven bytes are present and valid. One locked rename increases the whole public fleet atomically; same version with different bytes or an older version is rejected. An already-active manifest is idempotent. Current and previously activated generation URLs are pinned; unactivated artifacts have no public path. The website renders all seven cards from one manifest. Existing version endpoints keep their response shape.

Before real publication, verify the protected environment is enabled and reviewed, Apache rewrites only the approved APK filenames, PHP can accept the actual maximum fleet APK, and the serving processes share the same private local filesystem with atomic rename and flock. Retain old pinned generations and their referenced immutable blobs; orphan cleanup and retention are operational work, never blind directory removal. Do not treat synthetic APK tests as evidence of signing, served canonical-host acceptance, or physical handset upgrade.

### Failure recovery and rollback

- Before activation: if upload or validation stops at any of the seven entries, the existing complete public manifest stays active. Resume the same protected run or rerun the same approved build; matching objects stage idempotently. The activation step must validate all seven stored artifacts again. Never repair one public APK in place or re-enable per-app pointers.
- At activation or after a lost response: the old and new manifests are individually complete; the locked atomic rename is their only switch. The replaced public generation is saved before renaming, so old pinned links still serve its original immutable bytes while new lookups see the new fleet. Retry the same manifest to confirm its committed identity; if a newer fleet has since been approved, the older retry is rejected instead of rolling back that fleet. No mixed generation is made active during recovery.
- After a bad activation: stop further publication using the existing owner-controlled server flag, not a new public toggle. Keep the truthful current manifest and its files; prepare a forward-corrected set built from the known good application behavior, sign it through the approved beta process, and increase both versionName and versionCode for every APK whose bytes change. Byte-identical unaffected entries can retain their version. Then reapprove and activate the full fleet once. Old pinned links are history, not an installer downgrade path.
- There is intentionally no API that decreases versions or rewrites the active pointer to an older fleet. If the owner actually requires immediate rollback to lower app versions, that is a separate approval, Android install-policy, and evidence gap, not a corrective click supported by this candidate. Application-code rollback must not accidentally redirect the stable URLs to stale static APKs; preserve the active manifest-aware serving version until the owner approves an explicitly rehearsed recovery.

### Offline upgrade compatibility preflight

Use owner-approved copies of the currently distributed seven website APKs and the exact full-fleet signed beta. On a Linux workstation with Node.js, Bash, Python 3 and Android SDK Build Tools installed, keep the canonical APK filenames in two separate directories and run:

```bash
node scripts/verify-android-upgrade.mjs /path/to/prior-apks /path/to/candidate-apks "$ANDROID_HOME/build-tools/34.0.0"
```

The check only reads those local files. It verifies package/filename and Caller variant, both cryptographic signatures and signer continuity, and both version fields when bytes change. It refuses missing baseline APKs and does not install, download, sign or publish. Keep the approved artifact provenance and physical prior-to-candidate upgrade as separate checks. Caller and Caller Plus share one package ID; test each from its own prior installation on separate device slots or snapshots.
