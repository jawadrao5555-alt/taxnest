// One explicit native POST. A new, sandboxed frame replaces each old request immediately.
document.addEventListener('DOMContentLoaded', () => {
  const form = document.querySelector('#rcptSettingsForm');
  if (!form?.querySelector('[data-gallery]')) return;
  const find = q => form.querySelector(q);
  const all = q => [...form.querySelectorAll(q)];
  const roll = find('[name=rp_printer_size]');
  let kind = location.hash === '#kot' ? 'kot' : 'receipt';
  let stream = 'pra';
  const kotPaper = find('[name=rp_kot_paper]');
  let revision = 0;
  let last = '';
  const state = () => {
    const values = new Map();
    for (const field of form.elements) {
      if (!field.name || field.disabled || (['radio','checkbox'].includes(field.type) && !field.checked)) continue;
      values.set(field.name, field.value);
    }
    return values;
  };
  const group = key => {
    if (/^rp_(show_logo|logo_finals_only|show_menu_qr|pdf_paper|pos_style_present)$/.test(key)) return 'style';
    if (/^rp_(typography_present|wide_names)$/.test(key)) return 'wide';
    if (/^[rl]p_(show_|footer_text|present)/.test(key)) return key.slice(0,2);
    return key;
  };
  const initial = state();
  const changes = values => {
    const changed = new Set();
    for (const key of new Set([...initial.keys(), ...values.keys()])) {
      if (initial.get(key) !== values.get(key)) changed.add(group(key));
    }
    return changed;
  };
  const show = () => {
    const values = state();
    const dirty = changes(values).size > 0;
    find('[data-dirty]').textContent = dirty ? 'Unsaved changes' : '';
    find('[data-discard]').disabled = !dirty;
    const kot = kind === 'kot';
    const paper = kot ? kotPaper.value : roll.value;
    const active = stream + '-' + kind;
    for (const grid of all('[data-gallery]')) grid.hidden = grid.dataset.gallery !== active;
    for (const panel of all('[data-for-kind]')) panel.hidden = panel.dataset.forKind !== kind;
    for (const button of all('[data-kind],[data-width],[data-receipt-tab]')) {
      const d = button.dataset;
      button.setAttribute('aria-pressed', String(d.kind === kind || d.width === paper || d.receiptTab === stream));

    }
    find('[data-scope-note]').textContent = kot
      ? 'Both KOT streams. Match the printer roll. Fixed queue settings take priority. Offline Local Core uses its PC settings.'
      : 'Paper width applies to both receipt streams. Settings below apply when you save.';
    const params = new URLSearchParams({kind, stream, paper});
    const prefix = 'receipt_options_' + stream + '[';
    // Never send free text, credentials or unrelated form data in a preview URL.
    for (const [key,value] of values) {
      if (key.startsWith(prefix) && !key.endsWith('[extra_note]') &&
          (value !== 'inherit' || initial.get(key) !== 'inherit' || key.endsWith('[design]') || key.endsWith('[kot_design]'))) params.set(key, value);
      if (/^rp_(font_family|item_text|receipt_theme|kot_theme|kot_show_[a-z_]+|kot_left_margin_mm|left_margin_mm|align_center)$/.test(key) && value !== '') params.set(key, value);
    }
    for (const key of ['wide_names','show_logo','logo_finals_only','show_menu_qr']) {
      params.set('rp_' + key, values.has('rp_' + key) ? '1' : '0');
    }
    const fields = stream === 'pra' ? 'rp_' : 'lp_';
    for (const input of all('input[type=checkbox]')) {
      if (input.name.startsWith(fields + 'show_') && !['rp_show_logo','rp_show_menu_qr'].includes(input.name)) {
        params.set(input.name, input.checked ? '1' : '0');
      }
    }
    const query = params.toString();
    if (last === query) return;
    last = query;
    const current = ++revision;
    const mount = find('[data-paper-view]');
    const progress = find('[data-progress]');
    const selected = find('[data-gallery="'+active+'"] input:checked');
    const label = selected?.nextElementSibling.lastChild.textContent.trim() || 'Existing / current';
    find('[data-preview-label]').textContent = (kot ? 'KOT' : 'Receipt') + ' · ' + (stream === 'pra' ? 'PRA' : 'Local') + ' · ' + paper;
    progress.textContent = 'Loading…';
    const frame = document.createElement('iframe');
    frame.dataset.selection = [stream,kind,paper,selected?.value].join('/');
    frame.title = 'Print sample — ' + label;
    frame.setAttribute('sandbox', '');
    frame.referrerPolicy = 'no-referrer';
    frame.src = '/pos/receipt-design-preview?' + query;
    frame.addEventListener('load', () => {
      if (current !== revision) return;
      progress.textContent = label;
      frame.dataset.ready = 'true';
    });
    mount.replaceChildren(frame);
  };
  // Native constraint validation runs before submit. Reveal only the first
  // invalid margin so a second invalid panel cannot steal its focus.
  form.addEventListener('invalid', event => {
    const field = event.target;
    if (!['rp_left_margin_mm', 'rp_kot_left_margin_mm'].includes(field.name)) return;
    const panel = field.closest('details[data-for-kind]');
    const advanced = panel?.closest('details[data-receipt-advanced]');
    if (!advanced) return;
    if (form.querySelector('input:invalid, select:invalid, textarea:invalid') !== field) {
      event.preventDefault(); // Suppress only the secondary native tooltip.
      return;
    }
    kind = panel.dataset.forKind;
    advanced.open = true;
    panel.open = true;
    show();
    field.focus();
  }, true);
  form.addEventListener('click', event => {
    const button = event.target.closest('button');
    if (!button) return;
    const d = button.dataset;
    if (d.discard !== undefined) { location.reload(); return; }
    if (d.kind) kind = d.kind;
    if (d.receiptTab) stream = d.receiptTab;
    if (d.width) {
      if (kind === 'kot') kotPaper.value = d.width;
      else roll.value = d.width;
    }
    if (button.type !== 'submit') queueMicrotask(show);
  });
  form.addEventListener('change', show);
  form.addEventListener('input', show);
  // Alpine theme cards write hidden fields, which do not fire input events.
  const observer = new MutationObserver(show);
  for (const input of all('[name=rp_receipt_theme],[name=rp_kot_theme]')) observer.observe(input,{attributes:true,attributeFilter:['value']});
  form.addEventListener('formdata', event => {
    const dirty = changes(state());
    for (const key of [...event.formData.keys()]) {
      if (key !== '_token' && key !== 'print_section' && !dirty.has(group(key))) event.formData.delete(key);
    }
  });
  const deepLink = () => {
    if (location.hash === '#kot') kind = 'kot';
    if (location.hash === '#bill-number-style') {
      find('[data-receipt-advanced]').open = true;
      find('[data-numbering]').open = true;
      find('#bill-number-style').scrollIntoView({block:'nearest'});
    }
    show();
  };
  window.addEventListener('hashchange', deepLink);
  deepLink();
  find('.rd-save').disabled = false;
});
