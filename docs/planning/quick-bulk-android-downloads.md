# Prepare Android download and tutorial acceptance

## Scope and starting evidence

#375's changed download page matches current main. These sources primarily need link, signed device and content acceptance. Keep standard and Plus Caller ID choices independent.

This draft starts acceptance on main `81023d1eadda8d31a06d0c0a026e50659d8dea9a`. Add only demonstrated residual changes after comparing actual behavior on main against the source contract. No production action or external fiscal request is authorized by this draft.

## Source refs

- [#375](https://github.com/jawadrao5555-alt/taxnest/pull/375) at `377ae7a02c4463e68dfc8ec7769ce3d650125743`
- [#441](https://github.com/jawadrao5555-alt/taxnest/pull/441) at `7881c8b7f07d90d57b05395352ac9e09a3959b72`

## Acceptance

| Workflow | Source | Evidence needed |
| --- | --- | --- |
| Download availability | #375 | Verify that configured signed APK assets are served only when available, that the standard and Plus tracks remain independent, and that security settings stay enabled. |
| Real device and tutorial | #441 | Record supported Android install-over and fresh install with Play Protect enabled, app signature/version, safe Caller ID behavior, and tutorial narration, visuals and captions. Do not claim device evidence from synthetic manifest tests. |

## Release and closure

Record passing current-head required CI, relevant local regression and open acceptance items before owner review. Keep each source open while any part of its scope remains unverified. Once the exact release carrying its complete scope has successful deployment and live verification, record that evidence and close the corresponding source. If production already carries the complete source, use that exact deployment and acceptance evidence when deciding closure. Check whether source heads moved before closing them.
