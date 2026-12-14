# V3: Coming Soon, release announcements, and Customise POS NEW badges

Accepted 14 December 2026 (PKT). This is a planning record, not a release or customer announcement.

## Customer flow

- Use one Admin-managed entry per feature, with only two customer-facing states: **Coming Soon** and **Ab Available**. Control website and company-panel visibility independently; both default off. Apply product, company/branch where applicable, and entitlement/role targeting before exposing the entry. Do not expose internal PRs or unconfirmed dates.
- Show Coming Soon in the website's existing **What's Coming** tab and in **What's New → Coming Soon** wherever the audience is eligible. Keep **What's New → Ab Available** separately visible on the website and in the company panel.
- Only after protected deployment and feature verification may an authorized Admin move the same entry to **Ab Available**. The transition removes the Coming Soon listing and publishes the relevant product/company elaan through existing announcement controls, exactly once for that release. Coming Soon never triggers a bell or popup. Dismissing the live elaan does not hide the permanent Ab Available card.
- In **Customise POS**, show **NEW** beside the menu and each updated authorized setting. Track seen state per user, company, product and change version. A section is marked seen only after that user opens the updated section; merely opening the menu, dismissing the elaan, or another user's visit changes nothing. The menu stays NEW while any accessible update is unseen. A subsequent change version can appear NEW again.

## Implementation and release checks

1. Reuse the existing What's Coming (/upcoming products) and What's New/App Updates paths and their controls. Keep preview, deployment verification, published audience and elaan linkage auditable. Do not automatically publish from this roadmap.
2. Test Draft/hidden, upcoming, release, retry/no duplicate elaan, and withdrawn/unavailable states; include an unrelated company and a user without access. Verify both website tabs and company panels at desktop/mobile. Preserve existing release history and read-only View-as behavior.
3. Test two users, two company scopes, multiple unseen settings, reopening and reload, dismissal independent of badge, and a newer change version. A read-only delegated session must not save seen state.
4. Implement on its own Codex branch after it is separately placed in the [current V3 implementation queue](INDEX.md#current-status--14-december-2026-pkt), with its own CX identifier. Keep #648 and existing releases unchanged. Use existing automated tests and CI; no new QA/staging, release or production publication without owner approval.
