# TaxNest PRA Sync Agent

A standalone Windows desktop application that auto-syncs your NestPOS invoices to **PRA (Punjab Revenue Authority)** from your local Pakistani PC — no relay, no proxy, no SSH required.

## How It Works

```
┌──────────────────┐    HTTPS     ┌──────────────────┐    HTTPS    ┌─────────────┐
│  TaxNest Server  │  ◄────────►  │  Your PC (PK IP) │  ────────►  │   PRA API   │
│ taxnest.pk   │   poll/30s   │  TaxNest Agent   │  submit     │  pra.gop.pk │
└──────────────────┘              └──────────────────┘             └─────────────┘
```

1. Agent polls TaxNest server every **30 seconds** for pending PRA invoices
2. Submits them directly to PRA from your local Pakistani IP
3. Reports success/fail back to TaxNest server
4. Sends heartbeat every **30 seconds** (`setInterval(heartbeat, 30000)` in `src/agent.js`) so the panel shows ONLINE status

---

## Build the `.exe` Installer (on a Windows PC)

### Pre-requisites
- Windows 10 / 11 (64-bit)
- [Node.js 20+ LTS](https://nodejs.org/en/download/) installed
- Internet connection (to download Electron binaries — ~150 MB)

### Steps

```powershell
# 1. Clone or download the pra-agent folder to your Windows PC
git clone https://github.com/jawadrao5555-alt/taxnest.git
cd taxnest\pra-agent

# 2. Install dependencies (downloads Electron — first time only)
npm install

# 3. Build the Windows .exe installer
npm run build:win
```

After ~3 minutes you'll find the installer at:

```
pra-agent\dist\TaxNest-Agent-Setup-1.0.0.exe
```

### Distributing to Companies

Upload the `.exe` to your TaxNest server:

```bash
# On the cPanel terminal:
mkdir -p ~/public_html/taxnest/public/downloads
# Then upload TaxNest-Agent-Setup-1.0.0.exe via cPanel File Manager into:
#   public_html/taxnest/public/downloads/TaxNest-Agent-Setup.exe
```

Companies download it from the **POS → PRA Sync Agent** page.

---

## Installation (End User on Pakistani PC)

1. Download `TaxNest-Agent-Setup.exe` from the POS panel
2. Double-click to install (accepts standard NSIS installer)
3. Launch **TaxNest PRA Agent** from Start Menu / Desktop
4. Paste the **3 credentials** shown on the POS panel:
   - **Server URL:** `https://taxnest.pk/api/agent`
   - **Company ID:** (your numeric ID, e.g. `13`)
   - **API Key:** (the `tnk_…` key you generated)
5. Click **Test Connection** → should show ✅
6. Click **Save & Connect** → agent starts syncing
7. Close the window — agent runs silently in the **system tray**

The agent **auto-starts on Windows boot**. To quit, right-click the tray icon → **Quit Agent**.

---

## Files

```
pra-agent/
├── main.js          # Electron main process (window, tray, IPC)
├── preload.js       # Secure context-bridge for renderer
├── index.html       # Renderer UI (config + status)
├── src/agent.js     # Sync engine (poll, submit, heartbeat)
├── package.json     # Build config (electron-builder NSIS)
└── assets/          # Icons (icon.ico for Windows)
```

## Server-side API (already deployed)

| Endpoint                          | Method | Description                          |
|-----------------------------------|--------|--------------------------------------|
| `/api/agent/heartbeat`            | POST   | Agent → server (every 30s)           |
| `/api/agent/pending-invoices`     | GET    | Server → agent (returns queue)       |
| `/api/agent/submit-result`        | POST   | Agent → server (PRA result)          |

All endpoints require `Authorization: Bearer <agent_api_key>`.

---

**This agent is exclusively for the NestPOS PRA module.** It has no relationship with the Digital Invoice (DI) or FBR submission flows — those use server-side FBR API directly and are not IP-restricted.

### Connect Local API in an isolated sandbox

A reviewed Lab owner can open **Lab sandbox device setup** on the Health Lab page. The selected branch must already have a matched native Agent device, IMS POS identity and independent sandbox review. Keep reporting OFF. On the same PC, start the Agent with `TAXNEST_CONNECT_LAB_SETUP_AGENT_URL` set to the numeric-loopback QA Agent URL (`http://127.0.0.1:<port>/api/agent`). Compare the device setup ID shown in both windows, confirm within five minutes, then enter the one-hour setup key in the Agent setup panel. It sends one reporting-OFF heartbeat. The key is never stored by the Agent. Revoke the setup before issuing a replacement.

For a separately authorized sandbox fiscal test, retain the existing scoped local API token, sandbox intake token and paired local QA Agent configuration. Enable `TAXNEST_CONNECT_LOCAL_SANDBOX_IMS_ENABLED=1` at Agent startup. The Local API adds `POST /connect/local/v1/invoices/ims` for the reviewed `connect-ims-v1` schema. It checks current Cloud authorization and sends the paired device and company for server-side matching. Recovery uses `GET /connect/local/v1/invoices/ims/recovery` with `X-Connect-External-Invoice-Id`. After a timeout, recover using the original ID without repeating the POST. To retain recovery while disabling new fiscal submissions, turn off the IMS submission switch and set `TAXNEST_CONNECT_LOCAL_SANDBOX_IMS_RECOVERY_ENABLED=1`.

For an accepted test invoice, the Agent's **Sandbox IMS acknowledgement** panel recovers the saved result, asks for confirmation, and sends one copy with the saved number and QR to the configured receipt printer. Check paper output separately. A local IMS acknowledgement alone does not establish central reporting. Installation, pairing, and setup never enable fiscal submission.

A third-party application on the paired QA PC can also request one attended copy when the operator explicitly starts the Agent with `TAXNEST_CONNECT_LOCAL_SANDBOX_PRINT_ENABLED=1` and scoped IMS recovery enabled. The authenticated capabilities response then includes `sandbox_ims_print_supported`. Use a bodyless `POST /connect/local/v1/invoices/ims/print` with the Local API bearer and original `X-Connect-External-Invoice-Id` header. Every original or reprint requires a fresh confirmation in the Agent. The Agent reads the saved result again before handing the job to the configured printer. The response contains only `print_status`. `sent_to_printer` means the queue accepted the copy. If the connection is lost or `print_outcome_unknown` is returned, check the paper before requesting another copy. This operation never posts an invoice.

**Private staging setup for a reviewed Lab.** This optional connection is exclusively for the reporting-OFF device heartbeat. The owner provisions an isolated staging application and database with HTTPS directly on a private network. Use the exact private service name (a corporate DNS name is supported) or an RFC1918 IPv4 address with a valid certificate trusted on the QA PC. TaxNest production domains and their subdomains are never eligible. The application needs `APP_ENV=staging`, debug OFF, an exact HTTPS `APP_URL`, both existing Connect sandbox/enrollment switches and a separate `TAXNEST_CONNECT_LAB_STAGING_SETUP=true`. Set `TAXNEST_CONNECT_LAB_STAGING_ORIGIN` to that same exact origin (no trailing slash), `TAXNEST_CONNECT_LAB_STAGING_IPV4` to the private address actually serving HTTPS, and `TAXNEST_CONNECT_LAB_STAGING_SCOPE` to a JSON object containing integer `company_id`, `branch_id` and `proof_id` from the independent sandbox review. Keep reporting and the IMS pilot OFF. Direct private requests are required. Public peers, platform hosts, a mismatched server address and forwarded headers are rejected.

On the QA PC, set `TAXNEST_CONNECT_LAB_STAGING_SETUP=1`, the same `TAXNEST_CONNECT_LAB_STAGING_ORIGIN`, `TAXNEST_CONNECT_LAB_STAGING_IPV4` to its independently reviewed private address, and `TAXNEST_CONNECT_LAB_SETUP_AGENT_URL` to that exact origin followed by `/api/agent`. Compare the origin and device ID on the two screens before entering the private, single-use setup key. It expires in five minutes. If a response is lost, the signed-in owner can review when the heartbeat was recorded. Do not issue or repeat any invoice. This setup does not configure the native Agent or permit remote Local API fiscal delivery.
