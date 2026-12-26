const { contextBridge, ipcRenderer } = require('electron');

contextBridge.exposeInMainWorld('agentAPI', {
  openInstallationFolder: () => ipcRenderer.invoke('open-installation-folder'),
  openInstalledApps: () => ipcRenderer.invoke('open-installed-apps'),
  connectLabOptions: () => ipcRenderer.invoke('connect-lab-options'),
  connectLabHeartbeat: credential => ipcRenderer.invoke('connect-lab-heartbeat', credential),
  printConnectAcknowledgement: id => ipcRenderer.invoke('connect-ims-print', id),
  getConfig: () => ipcRenderer.invoke('get-config'),
  saveConfig: (config) => ipcRenderer.invoke('save-config', config),
  getStatus: () => ipcRenderer.invoke('get-status'),
  toggleAgent: (enabled) => ipcRenderer.invoke('toggle-agent', enabled),
  testConnection: (config) => ipcRenderer.invoke('test-connection', config),
  onStatusUpdate: (callback) =>
    ipcRenderer.on('status-update', (event, status) => callback(status)),
  onConfigAutofilled: (callback) =>
    ipcRenderer.on('config-autofilled', (event, info) => callback(info)),
  checkUpdate: (interactive = false) => ipcRenderer.invoke('check-update', interactive),
  getAutoUpdate: () => ipcRenderer.invoke('get-auto-update'),
  setAutoUpdate: (enabled) => ipcRenderer.invoke('set-auto-update', enabled),
  openDownload: () => ipcRenderer.invoke('open-download'),
  getVersion: () => ipcRenderer.invoke('get-version'),
  onUpdateAvailable: (callback) =>
    ipcRenderer.on('update-available', (event, info) => callback(info)),
  checkImsService: () => ipcRenderer.invoke('check-ims-service'),
  installFbrIms: () => ipcRenderer.invoke('install-fbr-ims'),
  onImsProgress: (callback) =>
    ipcRenderer.on('ims-progress', (event, p) => callback(p)),
  // LAN Mode (this PC as the shop's local server for tablets / caller phone).
  cashierSettings: (action,value) => ipcRenderer.invoke('cashier-lan-settings',action,value),
  getLanSettings: () => ipcRenderer.invoke('get-lan-settings'),
  saveLanSettings: (s) => ipcRenderer.invoke('save-lan-settings', s),
  getLanStatus: () => ipcRenderer.invoke('get-lan-status'),
  lanForgetDevices: () => ipcRenderer.invoke('lan-forget-devices'),
  lanListDevices: () => ipcRenderer.invoke('lan-list-devices'),
  lanRemoveDevice: (id) => ipcRenderer.invoke('lan-remove-device', id),
  lanCorePairingPayload: () => ipcRenderer.invoke('lan-core-pairing-payload'),
  lanCoreListDevices: () => ipcRenderer.invoke('lan-core-list-devices'),
  lanCoreRevokeDevice: (id) => ipcRenderer.invoke('lan-core-revoke-device', id),
  getPosSettings: () => ipcRenderer.invoke('get-pos-settings'),
  savePosSettings: (s) => ipcRenderer.invoke('save-pos-settings', s),
  openPosWindow: (slotNumber) => ipcRenderer.invoke('open-pos-window', slotNumber),
  openPosInBrowser: () => ipcRenderer.invoke('open-pos-browser'),
  // Task 1187: enumerate this PC's installed printers for the setup-form
  // Receipt Printer dropdown — populated on load + manual refresh.
  getPrinters: () => ipcRenderer.invoke('get-printers'),
  getWindowsPrintHistory: () => ipcRenderer.invoke('get-windows-print-history'),
  openWindowsPrinterSettings: () => ipcRenderer.invoke('open-windows-printer-settings'),
});
