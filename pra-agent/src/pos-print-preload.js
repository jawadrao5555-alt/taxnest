// The secondary POS session can print without taking over the paired Agent.
const { contextBridge, ipcRenderer } = require('electron');

contextBridge.exposeInMainWorld('nestposDesktop', {
  desktop: true,
  printHtml: (html, printer) => ipcRenderer.invoke('pos-print-html', html, printer || null),
  acceptImmediateSale: (sale) => ipcRenderer.invoke('local-core-accept-immediate-sale', sale),
  localCore: Object.freeze({
    version: 1, counterOnly: true,
    admission: request => ipcRenderer.invoke('local-core-admission-v1', request),
    command: input => ['order.hold', 'order.settle'].includes(input?.type)
      ? ipcRenderer.invoke('local-core-command-v1', input)
      : Promise.resolve({ ok:false,success:false,error:'command_not_supported' }),
    query: input => ['catalog', 'tables', 'orders', 'revisions'].includes(input?.projection)
      ? ipcRenderer.invoke('local-core-query-v1', input)
      : Promise.resolve({ ok:false,success:false,error:'query_not_supported' }),
  }),
  getVersion: () => ipcRenderer.invoke('get-version'),
});
