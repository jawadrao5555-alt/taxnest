## v1.13.69

- With automatic updates enabled, a verified newer Windows ZIP can be saved while you work. Installation waits for an idle Agent, clear queues and a fresh release offer. Hidden POS windows and active LAN hosts still count as busy.
- Only an explicitly saved ON enables automatic downloads and installation. Missing or invalid settings stay OFF. Use a quiet maintenance window for the first upgrade from older versions.

## v1.13.67

- Candidate for enrolled journal freeze, same-PC cashier isolation and scoped additional kitchen tickets. Keep the original profile and reconcile unresolved originals before closing.

## v1.13.66

Stage print files exclusively, retry storage once before dispatch and distinguish full storage from uncertain output.

## v1.13.65

- POS 1 refreshes active counter authorization in the background while connected. Keep the same signed-in account and shop PC. Expired or changed authority requires online sign-in.

## v1.13.64

- POS 1 can enroll online for offline cash billing at an authorized single head office with no saved branch records. Reconnect and reconcile before changing branch configuration. An updated server and a fresh online sign-in are required.

## v1.13.63

- New offline kitchen tickets retain the saved 58 or 80 mm roll after the shop PC receives a refreshed settings snapshot. Existing printer profiles still override document sizing. Legacy jobs retain their previous default.
- Long names and kitchen notes can wrap on narrow tickets. Check the physical roll and driver before use.

## v1.13.62

- Update the Windows packaging dependency for property lists. Existing pairing, printer settings and billing behavior are unchanged.

## v1.13.40 (2026-11-27)
**Windows Agent package for the dual-counter POS update**

- Include the independent cashier sessions, supported offline billing, and reconnect recovery from the POS and Agent release.
- Existing company pairing, printer selections and previously published versions are preserved.

## v1.13.29 (2026-11-02)
**Customer bulk on the latest printer foundation**

- Include the customer-bulk presentation changes while preserving 1.13.28 opt-in thermal paper sizing, Windows-default paper behavior and timeout handling.
- Keep saved company/device/printer choices and all dependency versions unchanged. Installed Windows and physical-printer acceptance remain separate from source/build checks.

## v1.13.27 (2026-11-02)
**Use the selected printer's paper size for automatic printing**

- Ask the selected Windows queue for its saved paper size when printing without a dialog. Omitting the size alone allowed Electron's A4 fallback, even when the printer was configured for a thermal roll.
- Apply the correction through the shared print function used by cloud jobs, local KOTs and the Desktop print bridge. Preserve printer assignments, layouts, copies, job ordering and duplicate-print protection.
- Version 1.13.26 belongs to the separate customer-bulk PR. This proposed version does not overwrite an existing release. Native Windows packaging and a physical printer retest remain required before claiming the reported blank-slip incident resolved.

## v1.13.23 (2026-10-24)
**FBR IMS preparation remains visible after company pairing**

- An authenticated FBR company can check or explicitly install its local IMS from Agent settings in both cloud and fiscal-device reporting modes. The screen explains that installing IMS does not change the company reporting mode.
- PRA fiscal-device guidance stays scoped to PRA; PRA cloud, disconnected and unknown-product states do not show the FBR installer. Saved company, device, printer and reporting configuration is preserved.
- Package this change under a new immutable version; published v1.13.22 is preserved. Version and actual build date remain visible. Distribution requires the separate owner approval and exact-source Windows release; no installer runs automatically because this card becomes visible.

## v1.13.20 (2026-10-17)
**Actual Agent version and packaging date on the settings screen**

- Show the running application version and actual packaging date/time in readable header rows. Source commit is not displayed.
- Generate build metadata during packaging; startup never substitutes the PC startup date. Missing/invalid metadata displays an explicit unavailable date.
- Keep the metadata display independent of the rest of settings initialization; preserve configuration, printer assignments, fiscal sync and update behavior.
- Verify build metadata inside the produced Windows app.asar. Installed-PC acceptance requires the owner-approved Windows release and a test PC.

# TaxNest PRA Sync Agent — Changelog

## v1.13.16 (2026-10-03)
**Release the reviewed Agent security updates under a new immutable version**

- Package the dependency security updates and native LAN certificate implementation merged in PR #144. The previously published v1.13.15 release and its assets remain unchanged.
- Existing LAN certificate identity and pairing pins are reused; company, device and printer configuration is preserved.
- Replace the build-only legacy Electron downloader chain with the checksum-verified downloader already used by Electron. No further updater or printing behavior changes. Windows packaging and installation require the owner-approved release flow and a real test PC before claiming field verification.

## v1.13.15 (2026-09-28)
**Scoped IMS display and verified Windows update handoff**

- Show FBR IMS setup only to authenticated FBR fiscal-device companies. PRA fiscal-device companies see PRA-specific local IMS guidance; cloud modes do not show an IMS installer.
- Wait for this Agent process to quit before ZIP replacement, verify the copied app.asar, attempt rollback on failure and report install-stage outcomes after restart. The downloaded archive still requires the canonical SHA-256 manifest check.
- Preserve existing printer/device settings and bound repeat handoff attempts. Windows installation needs a real test PC and owner-approved immutable release build before claiming field verification.

## v1.13.14 (2026-09-27)
**Release the bounded Windows update recovery from PR #123**

- Package the updater changes merged in PR #123 under a new immutable version. The existing v1.13.13 release belongs to an earlier source commit and is preserved.
- Remember automatic install handoff attempts across Agent restarts. After two unsuccessful attempts for the same target version, show the manual-install option instead of repeatedly launching the update; retain the update log for diagnosis.
- This release metadata change preserves saved company, device and printer settings. Windows packaging and installation still require verification through the owner-approved release flow and a test PC.

## v1.13.11 (2026-09-25)
**Branded Windows Agent icon**

- Embed the Agent's own TaxNest icon in the Windows executable and installer. Start Menu and desktop shortcuts that point to the Agent executable then use this icon; NestPOS keeps its separate icon.

## v1.13.10 (2026-09-25)
**Branded startup identity, visible version, and scoped updater shutdown**

- Windows executable resources now carry TaxNest PRA Agent name/version/icon (resource editing was disabled), while code signing remains disabled. The Agent's own Windows icon is explicitly packaged for its EXE and Start Menu shortcut, separately from the NestPOS icon. Startup registration uses the branded name. A legacy Electron entry is removed only when it points to the exact running Agent executable; other installations and Electron apps are left alone.
- The Agent settings header and tray menu show the actual packaged version.
- Automatic ZIP update quits the current Agent gracefully instead of terminating every Agent executable on the computer. Other installations, printer assignments, and configuration are preserved; locked files trigger the existing rollback.

## v1.13.9 (2026-09-25)
**Portable Agent appears in Windows Installed Apps for removal**

- The ZIP-installed Agent now registers its existing per-user uninstall flow on startup, including installs upgraded in place from earlier versions. NSIS installations retain their own separate uninstaller entry.
- The portable uninstall command clears only its own Windows entry, shortcuts and application files; Agent configuration and Local Core data remain untouched. Printer assignments and print behavior do not change.

## v1.13.8 (2026-09-25)
**Print-job claim binding for the shared PRA/FBR desktop Agent**

- The Agent sends the active claim token when fetching print content and reporting a print result. The server rejects stale content fetches and ignores old results after a job is re-claimed, without changing saved company, counter, or printer assignments.
- This new immutable version packages the Agent change merged in PR #109. Previously installed Agents remain compatible but need to update before they send claim tokens; software acknowledgement alone does not confirm physical paper output.

## v1.13.7 (2026-09-19)
**FBR callback diagnostics — local acceptance evidence ab release ke sath package hoti hai**

- FBR fiscal-device callback ab Agent version, requested environment, client environment, IMS endpoint version aur bounded diagnostic evidence server ko bhejta hai.
- Queue replay bhi yehi bounded evidence preserve karti hai; raw token, full response ya sensitive printer/config detail release payload ka hissa nahi banti.
- `v1.13.6` immutable rehta hai; PR #90 ke changed Agent inputs ke liye naya patch release `v1.13.7` use hota hai.

## v1.13.5 (2026-09-15)
**Release-chain safety update — existing tag kabhi overwrite nahi hoga**

- Protected Agent build inputs badalne ke baad naya immutable release version use hota hai; purana `v1.13.4` tag move, overwrite ya recreate nahi hota.
- Agent runtime, PRA/FBR submission, printing, offline mode, company/device isolation aur saved settings ka behavior unchanged hai.
- Yeh release PR #75 ke hardened build workflow ko package karta hai; koi customer configuration migration nahi hai.

## v1.13.3 (2026-09-09)
**Receipt foran queue ho, aur missed realtime wake par bhi chand seconds mein uth jaye**

- Pending PRA status ka background refresh chalta rehta hai, magar finalized receipt ab uske peeche 4.8 seconds tak nahi rukti. Pending slip ka wazeh PRA clarifier aur fiscal submission behavior unchanged hai.
- Healthy WebSocket par koi wake miss ho jaye ya socket half-open ho to HTTP recovery sweep ab 30 seconds ke bajaye maximum 5 seconds ka gap rakhti hai.
- Realtime wake ab bhi immediate hai; fallback single in-flight poll, server long-poll, duplicate guard aur company/device isolation ko unchanged rakhta hai.

## v1.13.2 (2026-09-05)
**Purana domain har raste se khud theek — aur settings screen bhi foran new domain dikhaye**

- Settings read, manual Test/Save, Agent startup aur network-client boundary sab exact legacy `taxnest.com.pk` URL ko `https://taxnest.pk/api/agent` par normalize karte hain.
- POS login se auto-configuration ke baad Settings form foran reload hota hai; purana stored domain screen par stale nazar nahi rehta.
- Server-side legacy Agent bridge purane URL par phansay update-capable Agents ko heartbeat aur self-update lene deta hai; browser/app traffic ka sole official domain `taxnest.pk` hi rehta hai.
- Windows release build canonical top-level-folder ZIP khud banata hai, taa-ke self-update asset workflow ke flat ZIP se overwrite na ho.

## v1.13.1 (2026-09-04)
**Purana domain khud theek — chalti hui shops automatically `taxnest.pk` par**

- Startup par exact legacy `taxnest.com.pk` / `www.taxnest.com.pk` Agent configuration automatically `https://taxnest.pk/api/agent` par migrate hoti hai.
- Shop ke custom, localhost aur LAN server URLs bilkul nahi badalte.
- Same-company auto-configuration ab credentials ke sath server URL bhi verify karti hai, is liye purana domain silently config mein reh nahi sakta.

## v1.13.0 (2026-09-03)
**Realtime silent printing — server par repeated polling kam, receipt/KOT wake signal par foran pick hoti hai**

- Agent authenticated WebSocket par sirf lightweight `job ready` wake signal leta hai; actual print job ab bhi existing company/device-scoped secure API se claim hoti hai.
- Healthy realtime connection ke dauran repeated HTTP polling 30-second recovery sweep tak kam ho jati hai. Gateway, internet ya WebSocket mein koi masla ho to Agent automatically purani polling cadence par aa jata hai—printing ka naya single point of failure nahi.
- Reconnect exponential backoff+jitter ke sath hai, credentials URL/logs mein nahi jate, aur one-device jobs sirf usi registered counter ko wake karti hain.

## v1.12.0 (2026-09-03)
**Local-First Offline Mode — internet band honay par bhi shop ka kaam Local Core mein mehfooz rehta hai**

- Added the production Local TaxNest Core behind the existing Offline Mode switch and authenticated per-company/device rollout gate. Supported local operations are accepted immediately into an encrypted append-only journal and synchronize to the cloud in order when internet returns.
- Billing and restaurant operations use immutable, idempotent events with company, branch, device, user and permission scope. Local receipts clearly show `LOCAL / PRA PENDING` until cloud/regulator synchronization completes.
- Corruption, an unreadable encryption key, a revoked device, permission drift, low disk space or a removed rollout gate all fail closed instead of silently creating a second source of truth.
- Added authenticated same-install recovery snapshots, torn-write recovery, durable cloud outbox, health telemetry, bounded retry handling and clean shutdown.
- Sensitive Core traffic enters only through the authenticated NestPOS Desktop bridge or certificate-pinned native clients. Existing PRA sync, Waiter and Caller ID behavior remains unchanged whenever Offline Mode is off.

## v1.11.0 (2026-08-29)
**LAN Mode: juday huay devices ab naam ke sath dikhte hain, har ek alag hataya ja sakta hai**

- Pehle agent window sirf ginti batata tha ("Juday huay devices: 3"). Kaunsi device hai, ye pata nahi chalta tha — aur ek ghalat device hatane ka wahid tareeqa "sab bhool jayen" tha, jis ke baad baqi tamam devices dobara pair karni parti thin.
- Ab har device apni line par hai: device ka naam, uska kaam (waiter tablet / Caller ID phone / counter), aur uske samne "Hatayen". "Sab bhool jayen" pehle ki tarah mojood hai.
- Device ka shanakhti number uske pairing token ka one-way hash hai — token khud na window mein dikhta hai, na kisi jawab mein jata hai.
- Ye fehrist sirf agent ki apni window mein hai. LAN par iska koi address banaya hi nahi gaya, is liye shop ke WiFi par lagi hui koi cheez shop ki devices ginn nahi sakti (ek test isi baat ki pehradari karta hai).
- Device hatane se pairing code nahi badalta — code waise hi ek dafa ka hai, aur badal dene se wo code kharab ho jata jo owner ne abhi kisi ko likhwaya ho.
- Sath hi: naya `build-win.bat` — Windows PC par sirf double-click karne se installer ban jata hai, command type karne ki zaroorat nahi.

## v1.10.0 (2026-08-29)
**LAN Mode: ab tablet/phone par asal pairing screen khulti hai (Task 1533)**

- **Nayi pairing screen**: LAN Mode chalu hone par agent jo address batata hai (masalan `http://192.168.1.17:8531`) — usay tablet ya phone ke browser mein kholne par ab NestPOS ka apna, phone-size pairing page khulta hai. Pehle wahan sirf `{"ok":false,"error":"pair_required"}` jaisa raw JSON aata tha, is liye koi device pair ho hi nahi sakti thi.
- Page par 6 hindson ka code, device ka naam aur device ka kaam (waiter tablet / Caller ID phone / counter) poochha jata hai. Sahi code daaltay hi device pair ho jati hai, agent window mein "Juday huay devices" barh jata hai aur agle device ke liye naya code ban jata hai.
- **Ek dafa pair, hamesha pair**: wohi device dobara yeh address kholay to seedha uska status page khulta hai — code dobara nahi maanga jata.
- **Status page**: agent version, is device ka naam, server theek chal raha hai ya nahi, aur is PC par aayi hui recent calls (khud ba khud refresh hoti hain). Sath hi "Is device ko hata dein" — device khud ko unpair kar ke naye sire se pair kar sakti hai.
- **Har masla saada jumlay mein**: ghalat code, bar bar ghalat koshishein (10 minute ka lock), LAN Mode band, server band, aur shop ke network se bahar se aaya hua request — sab ka jawab ab ek chhota sa Roman Urdu jumla hai, JSON blob nahi.
- **Security waisi hi**: pair honay se pehle page shop ka naam, device count ya code — kuch nahi batata; page ka poora CSS/JS isi server se aata hai (bahar se kuch load nahi hota); JSON API, uske CORS rules aur counter ka caller-popup lane bilkul pehle jaisa hai.
- Agent window ka LAN card ab saaf batata hai ke device par kya hoga: address kholein → page code maangega → wohi code daal dein. Address aur code dono bara kar ke dikhaye jate hain.

## v1.9.1 (2026-08-19)
**Setup-form Save hardening — unchanged re-save never re-activates silent printing**

- The setup form now remembers which printer was already saved when it opened. Clicking **Save without changing the dropdown** posts `explicit=false` — so a shop whose owner deliberately turned silent printing OFF can never be flipped back ON by a routine config re-save. Only a genuinely NEW/changed real-printer pick activates printing.
- Server side enforces the same rule independently (defense in depth for v1.9.0 agents already in the field): an explicit save that posts the exact printer the device already has saved, while the shop is silent-OFF, is treated as a no-op.
- **Self-update CWD-lock fix**: the updater script used to relaunch the new agent from *inside* its temp update folder, so the running agent locked that folder and every LATER update failed with EPERM until the PC rebooted (this is why some shops silently stayed on old versions for weeks). Fixed three ways: unique per-attempt work folder (never needs to delete a locked one), the updater script now `cd`s to the install dir before relaunching, and the agent moves itself to its install dir on startup. Already-stuck old agents heal on their next PC/agent restart.
- No other changes — v1.9.0 features (per-counter routing, PC Name, printer picker) unchanged.

## v1.9.0 (2026-08-18)
**Per-counter printer routing + PC Name + setup-form printer picker — har cashier ka apna printer (Task 1166 + 1182 + 1187)**

- **Persistent device identity**: every install now generates a one-time random device UID (stored with the config) and reports it + the PC hostname on heartbeat, printer reports, print-job polling and job results. Multi-counter shops (same company key on several PCs) appear as separate named "Counters" on the Printer Settings page.
- **Own-counter claiming**: a device-aware agent claims ONLY jobs stamped for its own counter plus unstamped company-wide jobs — two agents no longer race for each other's bills. Old agents/servers keep exactly the old behavior (UID simply ignored).
- **New: PC Name field** — the agent setup form now has an optional "PC Name" field (e.g. "Counter 1", "Manager PC"). The shopkeeper fills it in once during setup; the Printer Settings page then shows each counter's card under that friendly name instead of the cryptic Windows hostname. The admin can also rename any device directly from the Printer Settings page (useful for shops whose agents predate this field).
- **New: Receipt Printer picker in setup form** — below the PC Name field, the setup form now lists all printers installed on this PC (populated on load + manual ↻ refresh). Virtual/software printers (PDF, XPS, OneNote, Fax) are separated and clearly labelled so they are never accidentally picked. Choosing a real thermal printer and saving activates silent receipt printing immediately — no visit to the panel Printer Settings page required. The choice is stored on this device's card so the admin/owner sees "Counter 1 → XP-80C" on the Printer Settings page without doing anything extra. Precedence is preserved: blank/unchanged dropdown = no-op (never wipes a printer the admin already set); an admin panel edit survives agent restarts; a shop that deliberately turned silent printing OFF is only re-enabled by a fresh explicit printer pick, never by an unchanged re-save.
- Purely additive: single-PC shops and old agents see zero change and need zero reconfiguration. Leaving PC Name and the printer dropdown blank keeps today's behavior.

## v1.6.2 (2026-08-08)
**Instant silent printing (long-poll)**

- Print-job polling switched from a fixed 2s interval to a **long-poll loop**: the server holds each poll open (up to 8s) and answers the moment a receipt/KOT job is enqueued, so printing starts about a quarter-second after the cashier hits Print (ZFC request — "thora instant karwa dein").
- Fully backward/forward compatible: old agents on the new server behave exactly as before; the new agent on an old server falls back to a 1.5s poll (never tight-loops).


## v1.6.0 (2026-07-29)
**FBR POS window + print-bridge hardening (GA prep)**

- **New: "Open FBR POS Screen" in the tray** — FBR POS shops get their own desktop window for the /fbr-pos/ panel, with its own saved login (separate from the PRA POS window), keep-alive hide-on-close and the same offline fallback page. Purely additive — PRA POS window and agent untouched.
- **Print-window mutex**: the silent-print queue and the in-app print bridge share one hidden window; concurrent calls are now serialized so two jobs can never race and print the wrong content.
- Server-side: agent key auto-generation made race-safe (two simultaneous first-logins can no longer generate conflicting keys).


## v1.5.3 (2026-07-26)
**Offline Mode telemetry — admins can monitor it remotely**

- **Heartbeat now reports Offline Mode status**: every 30s beat tells the server whether NestPOS Desktop Offline Mode is ON and when the sale-screen snapshot was last captured. The /pos/agent page and the SaaS admin panel show it — a shop running on a stale snapshot is now visible without visiting the PC.
- Purely additive telemetry: old servers ignore the extra fields, and a telemetry failure can never break the heartbeat itself.
- Internal hardening: POS window force-close flag now resets in the `closed` handler (future-proofing, no behavior change).

## v1.5.2 (2026-07-26)
**New: NestPOS window stays loaded — instant open, no repeated loading**

- **Closing the POS window now HIDES it instead of killing it**: the sale screen stays fully loaded in the background (login, screen, data sab qaim). The next "Open POS" / NestPOS icon click brings it back INSTANTLY — no reload, no waiting, works like a real offline desktop app.
- **Auto-refresh on updates**: every time the window comes back on screen it silently verifies freshness with the server — if we deployed an update (new features, product/price changes) while it was hidden, the screen reloads ONCE and picks everything up. It NEVER refreshes in the middle of a sale (existing busy-guard).
- Background timers are no longer throttled while hidden — incoming waiter orders + the offline bill queue keep syncing at full speed.
- A one-time notification explains that NestPOS is still ready in the background. Quitting the agent from the tray still closes everything for real.

## v1.5.1 (2026-07-25)
**Fix: blank silent prints on some Windows PCs**

- Hardware acceleration is now OFF for the hidden print window — on PCs where the GPU/driver produced BLANK receipts/KOTs from silent printing, prints now render correctly.

## v1.5.0 / build 20260725-1 (2026-07-25) — BETA 4
**New: agent follows the POS login (auto company switch)**

- **The agent now follows whoever logs into the POS window**: when a DIFFERENT company logs in, the agent automatically fetches that company's Server URL + API key and reconfigures itself — no manual copy-paste, ever. Logging back in as the previous company switches it back the same way.
- Same company logging in again = no change (zero writes). If the company's API key was regenerated on the server, the agent now self-heals to the new key on the next login.
- **Windows notification on switch**: when the agent moves to a different company, a desktop notification announces it ("Agent ab ... ke liye chal raha hai") so staff on fiscal-device shops notice that PRA sync + printing ownership changed.
- Implementation: seeing the POS login page re-arms the auto-config check (race-safe via a generation counter); the config fetch is a read-only GET with the session cookie (server pins PRA routing exactly as before).

## v1.5.0 / build 20260724-4 (2026-07-24) — BETA 3
**New: NestPOS installs as its OWN app (Desktop icon + own taskbar identity)**

- **First "Open POS" click installs NestPOS as a separate app**: a **NestPOS** icon is added to the Desktop and the Start Menu automatically (one-time; also re-creatable anytime via tray menu → "Add NestPOS Icon to Desktop"). Double-clicking that icon opens the POS screen directly — the agent stays quietly in the tray.
- **Own taskbar identity**: the POS window now shows at the bottom (taskbar) as **NestPOS** with its own icon — grouped separately from the agent, and it can be pinned to the taskbar; the pin relaunches straight into the POS.
- **Single-instance guard**: launching the NestPOS icon (or the agent again) while the agent is already running no longer starts a second copy — it opens/focuses the POS window in the running app (prevents double heartbeats / double prints).
- New NestPOS icon (`nestpos.ico`, from the NestPOS PWA logo) shipped next to the app for shortcuts + window icon.
- Exe name/path unchanged — self-update keeps the new shortcuts valid.

## v1.5.0 / build 20260724-3 (2026-07-24) — BETA 2
**New: zero-setup agent + smarter offline sync**

- **Agent auto-config**: the POS window now opens even on a fresh, unconfigured install (default server) — and right after the cashier logs in, the agent automatically fetches this company's Server URL + API key from the server and configures itself. Silent printing + sync start working with ZERO manual setup. Existing configured agents are never overwritten.
- **Remember me pre-ticked**: the POS login page detects NestPOS Desktop (user-agent tag) and pre-ticks "Remember me" so the login survives restarts by default.
- **Offline bills keep their real date & cashier**: bills queued offline now carry the original sale time and the cashier who rang them up; the server books them under that time (clamped to the last 3 days) and credits the right cashier after sync.
- **Poison-bill cap**: an offline bill rejected by the server 50 times stops auto-retrying (stays safely on the device for support) so it can never block or spam the queue.
- **Product images offline**: the snapshot now also saves product images (from the embedded catalog), so the sale screen shows pictures while offline (size caps still apply).

## v1.5.0 / build 20260724-2 (2026-07-24) — BETA
**New: Offline Mode (Beta) — billing without internet (NestPOS Desktop)**

- New **Offline Mode (Beta)** toggle on the NestPOS Desktop card (default OFF). When ON:
  - Every successful online sale-screen load saves a local snapshot of the screen (with the logged-in cashier's full product catalog, prices and settings) plus its static assets to this PC.
  - If the internet goes away — even across a PC restart — the POS screen still opens from the snapshot and billing keeps working; bills are stored in the existing in-page offline queue and sync automatically (duplicate-proof) as soon as the internet returns.
  - An amber "Offline mode" pill shows on the screen with the snapshot's last-update time and a retry button; the window auto-reloads when connectivity returns.
- Implementation: passthrough-first HTTPS interception on the POS window's session (network first, snapshot ONLY on network failure, same-origin always) — with the toggle OFF, behavior is completely unchanged.
- Limits: first login needs internet; PRA fiscal numbers attach after sync (offline receipts show the local number); prices/settings changed while offline appear after reconnection; restaurant kitchen/waiter multi-device flows are not offline yet.
- Sync agent + silent printing untouched.

## v1.4.0 / build 20260724-1 (2026-07-24)
**New: NestPOS Desktop — full POS screen inside the agent ("Rasta B")**

- New **Open POS Screen** button (agent window + tray menu): opens the live TaxNest POS sale screen in its own desktop window — billing, printing and PRA sync on one PC, no browser needed. Login persists across restarts (persistent session; tick "Remember me" on the login page).
- **Kiosk mode** (optional, off by default): full-screen POS for shop counters. Toggle from the agent window, the tray menu, or **Ctrl+Alt+K** inside the POS window.
- **Open on startup** (optional): the POS screen opens automatically when the shop PC boots; the agent settings window stays in the tray.
- Offline fallback page (Roman Urdu) with auto-retry every 15s when the server is unreachable on load; once the sale screen is open, the existing in-page offline bill queue keeps billing through outages.
- Same-origin popups open in-app (same session); external links (e.g. WhatsApp) open in the system browser.
- New `window.nestposDesktop` bridge in the POS window (desktop detection + silent `printHtml` hook) — groundwork for dialog-free receipt printing from the web app in a future server-side deploy.
- The sync agent + silent printer routing are completely untouched — the POS shell is additive and opt-in; existing shops upgrade in place via self-update with zero behavior change until they use the new buttons.

## v1.3.0 / build 20260723-2 (2026-07-23)
**New: zip-based self-update**

- Agents update themselves automatically from GitHub Releases via the server heartbeat (`agent_update`) — download, verify size, extract, robocopy swap, relaunch. One attempt per version per run.

## v1.2.0 / build 20260717-1 (2026-07-17)
**New: FBR IMS one-stop setup (Fiscal Device mode)**

- New "FBR IMS Fiscal Service" card on the agent window: live badge shows whether FBR's IMS service is running on this PC (checks `localhost:8524` every 60s, plus a manual Re-check button).
- One-click **Install FBR IMS**: the agent downloads `FBRIMS.zip` from FBR's official server (`download.fbr.gov.pk`), extracts it, and launches the FBR installer automatically — no separate manual download needed.
- On-screen activation guide (POS Registration No + IRIS Access Code + Production) shown whenever the service is missing.
- Note: FBRIMS remains FBR's own software running as a separate Windows service — the agent installs and monitors it, it does not replace it.

## v20260418-5 (2026-04-18)
**Fix: Offline status issue + reliable callback retry + self-healing sync**

- Eliminates false "Offline" badges for invoices when the desktop agent is enabled
- New persistent callback queue at `~/.taxnest-pra-agent/pending-callbacks.json` — failed `submit-result` POSTs are saved to disk and replayed on every heartbeat (50-retry cap, dedup by transaction_id). No PRA result is ever lost, even if your server is briefly unreachable.
- Self-healing sync: heartbeat now reads `stuck_transaction_ids` from the server and triggers an immediate sync cycle if anything is stuck.
- Update feed switched to GitHub Releases `latest` so future builds are picked up automatically.

## v20260418-4
- Initial public release of the desktop sync agent.
