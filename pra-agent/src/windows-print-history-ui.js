'use strict';

const printHistoryLabels = {
  submitting: 'Preparing print', accepted: 'Accepted by Windows', queued: 'In Windows queue',
  cancelled: 'Cancelled in Windows', printing: 'Printing through Windows', paused: 'Paused in Windows', paper_out: 'Paper out', offline: 'Printer offline',
  printer_error: 'Windows printer error', unknown: 'Windows result unknown', completed: 'Windows reports completed',
  pre_spool_failed: 'Failed before Windows accepted the job', no_document: 'No document to print',
};

function physicalEvidenceNote(job) {
  if (!job || job.paperConfirmed === true) return '';
  const attempted = ['accepted', 'queued', 'printing', 'unknown', 'completed', 'cancelled'].includes(job.state);
  if (!attempted) return '';
  if (['unknown', 'completed', 'cancelled'].includes(job.state)) {
    return 'Physical paper not confirmed. Check the printer tray before reprinting.';
  }
  return 'Physical paper not confirmed.';
}

if (typeof module !== 'undefined' && module.exports) {
  module.exports = { physicalEvidenceNote, printHistoryLabels };
}

if (typeof document !== 'undefined') (() => {
  const byId = id => document.getElementById(id);
  const section = byId('printHistory');
  const status = byId('printHistoryStatus');
  const list = byId('printHistoryList');
  const pendingButton = byId('printPending');
  const completedButton = byId('printCompleted');
  const cancelledButton = byId('printCancelled');
  const windowsButton = byId('openWindowsPrintQueues');
  const search = byId('printHistorySearch');
  const printers = byId('printMonitorPrinters');
  const labels = printHistoryLabels;
  const healthLabels = {
    waiting: 'Waiting for Windows print jobs.',
    inactive: 'Start the paired Agent to monitor its Windows print jobs.',
    unsupported: 'Windows print monitoring is available on Windows PCs.',
    online: 'Windows PrintService history is available. It does not confirm that paper left the printer.',
    event_log_unavailable: 'Windows PrintService history is disabled or unavailable. Live queue monitoring continues, without physical paper confirmation.',
    queue_unavailable: 'The Windows queue could not be read. Last known job statuses are shown.',
    storage_error: 'Print history could not be saved on this PC.',
  };
  let snapshot = null;
  let selectedTab = 'pending';
  let loading = false;
  let previous = '';
  let previousPrinters = '';

  function render() {
    if (!snapshot) return;
    const text = healthLabels[snapshot.health] || '';
    status.textContent = text;
    const printerKey = JSON.stringify(snapshot.printers);
    if (printerKey !== previousPrinters) {
      previousPrinters = printerKey;
      printers.replaceChildren();
      for (const printer of snapshot.printers) {
        const line = document.createElement('p');
        line.className = 'last-sync';
        line.textContent = [printer.name, printer.driver, printer.port,
          printer.isDefault && 'Windows default', printer.workOffline && 'Use Printer Offline'].filter(Boolean).join(' · ');
        printers.append(line);
      }
      if (!snapshot.printers.length) printers.textContent = 'No printer details available.';
    }
    windowsButton.hidden = snapshot.health === 'unsupported';
    const query = search.value.trim().toLowerCase();
    const tabs = {
      pending: { button: pendingButton, label: 'Pending', jobs: [] },
      completed: { button: completedButton, label: 'Windows finished', jobs: [] },
      cancelled: { button: cancelledButton, label: 'Cancelled', jobs: [] },
    };
    for (const job of snapshot.jobs) {
      const tab = job.state === 'no_document' ? 'completed' : job.state;
      (tabs[tab] || tabs.pending).jobs.push(job);
    }
    for (const [name, tab] of Object.entries(tabs)) {
      tab.button.textContent = tab.label + ' (' + tab.jobs.length + ')';
      tab.button.setAttribute('aria-pressed', String(selectedTab === name));
    }
    const matches = tabs[selectedTab].jobs.filter(job => [
      job.jobId, job.transactionId, job.orderId, job.printer, job.kind, labels[job.state],
    ].some(value => String(value ?? '').toLowerCase().includes(query)));
    const visible = matches.slice(0, 100);
    const key = JSON.stringify([visible, matches.length, selectedTab]);
    if (key === previous) return;
    previous = key;
    list.replaceChildren();
    if (!visible.length) {
      list.textContent = 'No ' + selectedTab + ' jobs match.';
      return;
    }
    if (matches.length > visible.length) {
      const note = document.createElement('p');
      note.className = 'last-sync';
      note.textContent = 'Showing latest ' + visible.length + ' of ' + matches.length + '. Search to narrow the results.';
      list.append(note);
    }
    for (const job of visible) {
      const row = document.createElement('div');
      row.style.padding = '8px 0';
      const item = document.createElement('strong');
      item.textContent = [
        String(job.kind || 'print').toUpperCase(), 'job #' + job.jobId,
        job.transactionId && 'transaction #' + job.transactionId, job.orderId && 'order #' + job.orderId,
      ].filter(Boolean).join(' · ');
      const detail = document.createElement('p');
      detail.className = 'last-sync';
      detail.textContent = [
        job.printer || 'No assigned printer', labels[job.state] || job.state,
        physicalEvidenceNote(job),
        job.stage === 'content_fetch' && 'Document download',
        new Date(job.updatedAt || job.startedAt).toLocaleString(),
      ].filter(Boolean).join(' · ');
      row.append(item, detail);
      list.append(row);
    }
  }

  async function refresh() {
    if (!section.open || document.hidden || loading) return;
    loading = true;
    try {
      snapshot = await window.agentAPI.getWindowsPrintHistory();
      render();
    } catch (_) {
      status.textContent = 'Print history is temporarily unavailable.';
    } finally { loading = false; }
  }
  section.addEventListener('toggle', refresh);
  for (const [name, button] of [['pending', pendingButton], ['completed', completedButton], ['cancelled', cancelledButton]]) {
    button.addEventListener('click', () => { selectedTab = name; render(); });
  }
  windowsButton.addEventListener('click', async () => {
    try { await window.agentAPI.openWindowsPrinterSettings(); }
    catch (_) { status.textContent = 'Open Printers & scanners from Windows Settings.'; }
  });
  search.addEventListener('input', render);
  document.addEventListener('visibilitychange', refresh);
  setInterval(refresh, 5000);
})();
