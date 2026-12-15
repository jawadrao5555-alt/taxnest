import assert from 'node:assert/strict';
import {assertControlContrast} from './ui-control-contrast.mjs';

const palettes = ['indigo', 'emerald', 'cyan', 'rose', 'amber', 'purple'];

export async function verifyAdminControlContrast(page, baseUrl, proofCompanyId) {
  const saved = await page.evaluate(() => ({theme: getAdminTheme(), dark: document.documentElement.classList.contains('dark')}));
  const apply = ({theme, dark}) => {
    applyAdminTheme(theme);
    document.documentElement.classList.toggle('dark', dark);
  };
  const check = async (controls, hoverControl = null) => {
    for (const theme of palettes) {
      for (const dark of [false, true]) {
        await page.evaluate(apply, {theme, dark});
        for (const [control, label] of controls) {
          await assertControlContrast(control, `${theme}/${dark ? 'dark' : 'light'} ${label}`);
        }
        if (hoverControl) {
          await hoverControl.hover();
          await assertControlContrast(hoverControl, `${theme}/${dark ? 'dark' : 'light'} hover`);
          await page.mouse.move(1, 1);
        }
      }
    }
  };

  let verificationError;
  try {
    assert.equal((await page.goto(baseUrl + '/admin/dashboard')).status(), 200);
    const finance = page.getByRole('region', {name: 'ERP invoicing and collections'});
    await check([
      [finance.getByRole('heading', {name: 'ERP invoicing and collections'}), 'ERP collections heading'],
      [finance.getByRole('heading', {name: 'Healthcare company billing'}), 'Healthcare billing heading'],
      [finance.locator('.tn-dashboard-detail-filters label').first(), 'ERP date label'],
      [finance.getByRole('link', {name: 'View ERP company reports'}), 'ERP company reports link'],
    ]);

    assert.equal((await page.goto(baseUrl + '/admin/plans')).status(), 200);
    const tabs = page.locator('.tn-admin-plan-tabs button');
    await tabs.first().waitFor({state: 'visible'});
    assert.equal(await tabs.count(), 4, 'expected four product plan tabs');
    const tabControls = await Promise.all((await tabs.all()).map(async tab => [tab, await tab.innerText()]));
    const edit = page.getByRole('button', {name: 'Edit', exact: true}).first();
    await check([...tabControls, [edit, 'Edit plan']], edit);
    await edit.press('Tab');
    await page.keyboard.press('Shift+Tab');
    await assertControlContrast(edit, 'Edit plan focus', {minimum: 3, focus: true});
    await page.keyboard.press('Enter');
    const cancel = page.getByRole('button', {name: 'Cancel', exact: true}).first();
    await cancel.waitFor({state: 'visible'});
    assert.equal(await cancel.getAttribute('aria-expanded'), 'true');
    await page.keyboard.press('Enter');
    await edit.waitFor({state: 'visible'});
    assert.equal(await edit.getAttribute('aria-expanded'), 'false');

    for (const tab of await tabs.all()) {
      await tab.click();
      assert.equal(await tab.getAttribute('aria-pressed'), 'true');
      await assertControlContrast(tab, 'selected plan tab');
    }

    assert.equal((await page.goto(baseUrl + '/admin/settings')).status(), 200);
    const settingsActions = ['Save Settings', 'Save Email Settings', 'Save WhatsApp Settings', 'Send Test Email']
      .map(label => [page.getByRole('button', {name: label, exact: true}), label]);
    const smtpLabel = page.locator('label').filter({has: page.locator('input[name="smtp_enabled"]')});
    await check([...settingsActions, [smtpLabel, 'SMTP settings label']], settingsActions.at(-1)[0]);

    assert.equal((await page.goto(baseUrl + '/admin/package-requests')).status(), 200);
    await check([[page.getByRole('heading', {name: 'Signup package requests'}), 'Signup package requests heading']]);

    assert.equal((await page.goto(baseUrl + '/admin/subscriptions')).status(), 200);
    const subscriptionFilters = page.locator('form[action$="/admin/subscriptions"]');
    await check([
      [subscriptionFilters.locator('label').first(), 'Subscription product filter label'],
      [subscriptionFilters.getByRole('button', {name: 'Apply filters'}), 'Apply subscription filters'],
    ]);

    assert.equal((await page.goto(baseUrl + '/admin/payment-proofs?status=pending&company_id=' + proofCompanyId)).status(), 200);
    await page.getByRole('button', {name: 'Approve', exact: true}).click();
    const approve = page.getByRole('button', {name: 'Approve & Unlock', exact: true});
    await check([[approve, 'Approve & Unlock']], approve);
    await page.getByRole('button', {name: 'Reject', exact: true}).click();
    const reject = page.getByRole('button', {name: 'Confirm Reject', exact: true});
    await check([[reject, 'Confirm Reject']], reject);

    // Fixed empty interval permits checks independent of the seeded sale count.
    for (const [slug, title, empty] of [
      ['daily', /Daily Sales Report/, 'No data in selected range.'],
      ['products', /Product Performance Report/, 'No items sold in selected range.'],
      ['fbr', /FBR Compliance Report/, 'No data in selected range.'],
    ]) {
      const url = '/admin/reports/' + slug + '?date_from=2000-01-01&date_to=2000-01-01';
      assert.equal((await page.goto(baseUrl + url)).status(), 200);
      const root = page.locator('.tn-admin-report');
      const company = root.getByRole('spinbutton', {name: 'Company', exact: true});
      const branch = root.getByRole('spinbutton', {name: 'Branch', exact: true});
      const applyFilters = root.getByRole('button', {name: 'Apply Filters', exact: true});
      const controls = [
        [page.getByRole('heading', {name: title}), slug + ' heading'],
        [root.getByLabel('Period', {exact: true}), slug + ' period'],
        [root.getByLabel('Custom from'), slug + ' start date'],
        [company, slug + ' company value'],
        [branch, slug + ' branch placeholder', {placeholder: true}],
        [branch, slug + ' branch boundary', {minimum: 3, boundary: true}],
        [applyFilters, slug + ' apply filters'],
        [root.getByRole('link', {name: /PDF/}), slug + ' PDF'],
        [root.getByRole('link', {name: /Excel/}), slug + ' Excel'],
        [root.getByRole('link', {name: /JSON/}), slug + ' JSON'],
        [root.getByText(empty, {exact: true}), slug + ' empty state'],
      ];
      await company.fill('12345');
      for (const theme of palettes) {
        for (const dark of [false, true]) {
          await page.evaluate(apply, {theme, dark});
          const mode = `${theme}/${dark ? 'dark' : 'light'}`;
          assert.equal(await company.inputValue(), '12345', 'theme switching must preserve an unsaved filter');
          for (const [control, label, options] of controls) {
            await assertControlContrast(control, `${mode} ${label}`, options);
          }
          await branch.press('Tab');
          await page.keyboard.press('Shift+Tab');
          await assertControlContrast(branch, `${mode} ${slug} branch focus`, {minimum: 3, focus: true});
          await applyFilters.hover();
          await assertControlContrast(applyFilters, `${mode} ${slug} apply hover`);
          await page.mouse.move(1, 1);
        }
      }
    }

    // These routes are separate from the generic admin shell smoke check.
    // Navigate only: never submit changes, sync the catalogue, or send mail.
    const reviewRoutes = [
      ['/admin/dashboard', 'dashboard', 'Admin Dashboard', root => [
        [root.locator('.tn-metric-ledger > div').filter({hasText: 'Total Companies'}).locator('p').nth(0), 'Company metric label'],
        [root.locator('.tn-metric-ledger > div').filter({hasText: 'Total Companies'}).locator('p').nth(1), 'Company metric value'],
        [root.locator('.tn-channel-ledger > div').filter({hasText: 'DI Invoices'}).locator('p').last(), 'DI revenue note'],
        [root.locator('#erp-financials').getByRole('heading', {name: 'Healthcare company billing'}), 'ERP finance section heading'],
        [root.locator('.tn-information-grid').getByText('Total Users', {exact: true}), 'Platform statistics label'],
        [root.locator('.tn-audit-panel :is(.text-gray-300, .text-gray-500)').first(), 'Recent audit activity text'],
        [root.locator('[data-company-panel="di"]').getByText(/^approved$/i).first(), 'DI company status badge'],
      ]],
      ['/admin/groups', 'groups', 'Business Groups', root => [
        [root.locator('input[name="q"]'), 'Business group search placeholder', {placeholder: true}],
        [root.getByRole('button', {name: 'Search', exact: true}), 'Search groups'],
      ]],
      ['/admin/package-requests', 'package-requests', 'Signup package requests', root => [
        [root.getByRole('link', {name: 'Pending', exact: true}), 'Pending package-request filter'],
        [root.getByRole('columnheader', {name: 'Status', exact: true}), 'Package request status heading'],
      ]],
      ['/admin/payment-proofs?status=pending&company_id=' + proofCompanyId, 'payment-proofs', 'Payment Proofs', root => [
        [root.getByLabel('Company ID or account code'), 'Payment proof filter input'],
        [root.getByRole('link', {name: 'Verified', exact: true}), 'Verified payment proofs filter'],
      ]],
      ['/admin/medicine-catalogue', 'medicine-catalogue', 'Medicine Catalogue', root => [
        [root.getByPlaceholder('Brand name *', {exact: true}), 'Medicine name placeholder', {placeholder: true}],
        [root.getByText('Supplementary import (Excel / CSV)', {exact: true}), 'Supplementary import heading'],
      ]],
      ['/admin/madadgar-chats', 'madadgar-chats', 'Madadgar Chats (POS AI Bot)', root => [
        [root.getByText('Bot Enabled', {exact: true}), 'Bot Enabled label'],
        [root.getByText('AI Settings', {exact: true}), 'AI settings heading'],
        [root.locator('[data-madadgar-status]').filter({hasText: /^(LIVE|OFF)$/}), 'Rendered Madadgar status badge'],
      ]],
      ['/admin/system-control', 'system-control', 'System Control Panel', root => [
        [root.getByText('Background Jobs (Scheduler Heartbeat)', {exact: true}), 'Scheduler heartbeat status'],
        [root.getByText('MySQL Connections', {exact: true}), 'MySQL health status'],
      ]],
      ['/admin/support-inbox', 'support-inbox', 'Support Inbox', root => [
        [root.getByRole('link', {name: 'Support Cases', exact: true}), 'Support Cases link'],
        [root.getByRole('button', {name: 'Compose Email', exact: true}), 'Compose Email button'],
        [root.getByText('Mailbox load nahi ho saki.', {exact: true}), 'Unconfigured mailbox status'],
      ]],
    ];
    for (const [url, key, heading, controls] of reviewRoutes) {
      const response = await page.goto(baseUrl + url, {waitUntil: 'domcontentloaded'});
      assert.equal(response?.status(), 200, `contrast review requires authenticated ${url}`);
      await page.getByRole('heading', {name: heading, exact: true}).waitFor({state: 'visible'});
      const root = page.locator('main');
      for (const theme of palettes) {
        for (const dark of [false, true]) {
          await page.evaluate(apply, {theme, dark});
          const label = `${url} ${theme}/${dark ? 'dark' : 'light'}`;
          for (const [item, name, options] of controls(root)) {
            await assertControlContrast(item, label + ' ' + name, options);
          }
          if (key === 'groups') {
            const search = root.locator('input[name="q"]');
            await search.press('Tab');
            await page.keyboard.press('Shift+Tab');
            assert(await search.evaluate(el => el === document.activeElement), label + ': search must be keyboard reachable');
            await assertControlContrast(search, label + ' search focus', {minimum: 3, focus: true});
          }
        }
      }
    }

  } catch (error) {
    // A navigation failure can leave the page without the admin theme helper.
    // Report the original assertion instead of hiding it behind cleanup.
    verificationError = error;
    throw error;
  } finally {
    try {
      await page.evaluate(apply, saved);
    } catch (cleanupError) {
      if (!verificationError) throw cleanupError;
      console.warn('Admin theme restore also failed:', cleanupError);
    }
  }
}
