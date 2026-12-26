// Offline browser regression. Run from the repository root with
// existing Playwright and Chromium. All requests and actual submits are blocked.
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');

test('Save reveals hidden margins in validation order without losing edits', async () => {
  const script = readFileSync('public/js/pos-print-design-preview.js', 'utf8');
  const { launchLocalBrowser } = await import('../../scripts/lib/local-browser.mjs');
  const { browser } = await launchLocalBrowser();
  try {
    const page = await browser.newPage({ serviceWorkers: 'block' });
    await page.route('**/*', route => route.abort());
    // Reduced nested disclosure structure from the PRA receipt designer.
    await page.setContent(`<!doctype html><base href="https://fixture.invalid/">
      <form id="rcptSettingsForm" method="post">
        <button type="button" data-kind="receipt">Receipt</button>
        <button type="button" data-kind="kot">KOT</button>
        <button type="button" data-receipt-tab="local">Local</button>
        <input type="hidden" name="rp_printer_size" value="80mm">
        <input type="hidden" name="rp_kot_paper" value="58mm">
        <div data-gallery="local-receipt"></div><div data-gallery="local-kot"></div>
        <span data-dirty></span><button type="button" data-discard>Discard</button>
        <span data-scope-note></span><span data-progress></span>
        <span data-preview-label></span><div data-paper-view></div>
        <details data-receipt-advanced open><summary>Advanced</summary>
          <details data-for-kind="receipt" open><summary>Receipt margin</summary>
            <input type="number" name="rp_left_margin_mm" min="0" max="30" step="1" value="0">
          </details>
          <details data-for-kind="kot" open hidden><summary>KOT margin</summary>
            <input type="number" name="rp_kot_left_margin_mm" min="0" max="30" step="1" value="0">
          </details>
        </details>
        <button class="rd-save" type="submit" disabled>Save</button>
      </form>
      <script>
        window.submits = [];
        document.querySelector('form').addEventListener('submit', e => {
          e.preventDefault();
          window.submits.push(Object.fromEntries(new FormData(e.target)));
        });
        ${script}
      </script>`);
    const receipt = page.locator('[name=rp_left_margin_mm]');
    const kot = page.locator('[name=rp_kot_left_margin_mm]');
    const save = page.locator('.rd-save');
    const submit = async (kind, field, value) => {
      await page.locator('details').evaluateAll(nodes => nodes.forEach(n => n.open = false));
      await save.focus();
      await save.press('Enter');
      assert.equal(await field.isVisible(), true);
      assert.equal(await field.evaluate(el => el === document.activeElement && !el.validity.valid), true);
      assert.equal(await field.inputValue(), value);
      assert.equal(await page.locator('[data-kind="' + kind + '"]').getAttribute('aria-pressed'), 'true');
      assert.equal(await page.locator('[data-receipt-tab]').getAttribute('aria-pressed'), 'true');
      assert.equal(await page.evaluate(() => window.submits.length), 0);
    };
    await page.locator('[data-receipt-tab]').click();
    await receipt.fill('31');
    await page.locator('[data-kind="kot"]').click();
    await kot.fill('1.5');
    await submit('receipt', receipt, '31');
    await receipt.fill('30');
    await submit('kot', kot, '1.5');
    await kot.fill('1');
    await save.click();
    assert.deepEqual(await page.evaluate(() => window.submits), [
      { rp_left_margin_mm: '30', rp_kot_left_margin_mm: '1' },
    ]);
  } finally {
    await browser.close();
  }
});
