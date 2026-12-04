# Prepare Android download and tutorial acceptance

## Scope and starting evidence

#375's download page is already in production. Its standard Caller ID, Caller ID Plus and FBR POS cards use settings for their version labels. The update APIs read the hosted APK manifest, so the labels can disagree with the downloaded files.

The public download check on 4 December 2026 found Caller ID and Plus labeled `1.7.0` and FBR POS labeled `1.1.1`. All three links returned HTTP 200 and the version APIs and APK manifests reported `1.7.1`, `1.7.1` and `1.2.0` respectively. The APK v2 signatures and content digests matched the pinned TaxNest certificate. The separate Plus APK carried the documented notification-listener permission.

## Source refs

- [#375](https://github.com/jawadrao5555-alt/taxnest/pull/375) at `377ae7a02c4463e68dfc8ec7769ce3d650125743`
- [#441](https://github.com/jawadrao5555-alt/taxnest/pull/441) at `7881c8b7f07d90d57b05395352ac9e09a3959b72`

## Acceptance

| Workflow | Source | Evidence needed |
| --- | --- | --- |
| Download availability | #375 | Check each card against its own hosted manifest. Keep the configuration and file checks independent. Verify Plus-only, both Caller ID builds, standard-only, missing FBR POS APK, and the configured-version fallback when the manifest cannot be read. Confirm the Play Protect guidance remains visible for Plus. |
| Real device and tutorial | #441 | Record supported Android install-over and fresh install with Play Protect enabled, app signature/version, safe Caller ID behavior, and tutorial narration, visuals and captions. Do not claim device evidence from synthetic manifest tests. |

## Local verification

The `/download` route regression reproduced the stale Plus label before the fix. After the fix, `php vendor/bin/phpunit --no-progress tests/Feature/AppVersionApkBackedTest.php` passed all 5 tests and 28 assertions. Real loopback Chromium at 1366 and 390 pixels showed the stale configured labels before the fix and each synthetic APK's version afterward. The three links and Play Protect guidance remained visible and the browser reported no local request or script errors.

## Release and closure

Record passing current-head required CI, relevant local regression and open acceptance items before owner review. Keep each source open while any part of its scope remains unverified. Once the exact release carrying its complete scope has successful deployment and live verification, record that evidence and close the corresponding source. If production already carries the complete source, use that exact deployment and acceptance evidence when deciding closure. Check whether source heads moved before closing them.
