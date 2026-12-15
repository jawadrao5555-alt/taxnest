import assert from 'node:assert/strict';
import {assertControlContrast} from './ui-control-contrast.mjs';

// Navigate and open the read-only help disclosure; never approve or revoke grants.
export async function verifyStandaloneAdminReporting(page, baseUrl) {
  const url = baseUrl + '/admin/reporting/connections';
  const colorScheme = await page.evaluate(() => matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
  try {
    assert.equal((await page.goto(url)).status(), 200);
    const heading = page.getByRole('heading', {name: 'Read-only reporting connections', exact: true});
    const summary = page.getByText('Trusted OAuth callbacks', {exact: true});
    const back = page.getByRole('link', {name: 'Back to administration', exact: true});
    for (const colorScheme of ['light', 'dark']) {
      await page.emulateMedia({colorScheme});
      const bg = await page.locator('main').evaluate(el => getComputedStyle(el).backgroundColor);
      assert.equal(bg, colorScheme === 'dark' ? 'rgb(30, 41, 59)' : 'rgb(255, 255, 255)');
      for (const item of [heading, summary, back]) {
        await assertControlContrast(item, 'Read-only Reports ' + colorScheme);
      }
      await summary.press('Tab');
      await page.keyboard.press('Shift+Tab');
      await assertControlContrast(summary, 'Read-only Reports disclosure focus ' + colorScheme, {minimum: 3, focus: true});
      await page.keyboard.press('Enter');
      assert(await summary.evaluate(el => el.closest('details').open), 'disclosure opens with keyboard');
      await page.keyboard.press('Enter');
      assert(!(await summary.evaluate(el => el.closest('details').open)), 'disclosure closes with keyboard');
      assert(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), 'read-only report should not overflow its viewport');
    }
  } finally {
    await page.emulateMedia({colorScheme});
  }
}
