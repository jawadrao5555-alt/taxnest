import assert from 'node:assert/strict';
import {assertLocalOnlyBaseUrl, saveEvidenceScreenshot} from './local-browser.mjs';

export async function checkConnectPublicPortal(browser, requestedBase, viewport) {
  const base = assertLocalOnlyBaseUrl(requestedBase);
  const context = await browser.newContext({viewport, serviceWorkers: 'block'});
  try {
    await context.route('**/*', route => new URL(route.request().url()).origin === new URL(base).origin
      ? route.continue() : route.abort('blockedbyclient'));
    const page = await context.newPage();
    assert.equal((await page.goto(base + '/', {waitUntil: 'domcontentloaded'})).status(), 200);
    if (viewport.width < 1280) await page.getByRole('button', {name: 'Menu'}).click();
    await page.getByRole('link', {name: 'Developers', exact: true}).click();
    await page.getByRole('heading', {name: 'Developer Portal'}).waitFor();
    assert.equal(new URL(page.url()).pathname, '/connect');
    const email = page.getByLabel('Work email');
    await email.focus();
    await page.keyboard.press('Tab');
    await page.keyboard.press('Shift+Tab');
    assert(await email.evaluate(el => el.matches(':focus-visible') && parseFloat(getComputedStyle(el).outlineWidth) >= 2));
    const width = await page.evaluate(() => ({
      viewport: innerWidth, document: document.documentElement.scrollWidth,
    }));
    assert(width.document <= width.viewport, `Connect portal overflows: ${width.document}px at ${width.viewport}px`);
    const apiRoute = page.getByText('GET /api/connect/v1/production/{service}/invoices/recovery', {exact: true});
    assert(await apiRoute.evaluate(el => [...el.getClientRects()].every(rect => rect.left >= 0 && rect.right <= innerWidth)));
    await email.fill('connect-browser-' + viewport.width + '@example.test');
    await page.getByLabel('Integration', {exact: true}).selectOption('fbr_pos');
    await page.getByLabel('I agree to be contacted about this request.').check();
    await page.getByRole('button', {name: 'Send request'}).click();
    await page.getByRole('status').filter({hasText: 'No production access was issued. If this was your first request'}).waitFor();
    await saveEvidenceScreenshot(page, 'connect-public-' + viewport.width);
  } finally {
    await context.close();
  }
}
