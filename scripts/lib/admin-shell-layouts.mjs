import assert from 'node:assert/strict';

// Exercise the native picker on the actual Admin form. A reload would lose
// its unsaved field, and rebuilding the sidebar could drop guarded links.
export async function verifyAdminShellLayouts(page, width) {
    const mobile = width < 1024;
    const field = page.getByRole('textbox', {name: 'Company search', exact: true});
    const initialValue = await field.inputValue();
    const originalTheme = await page.evaluate(() => getAdminTheme());
    const navigation = page.locator('#admin-navigation');
    const opener = page.getByRole('button', {name: 'Open navigation'});
    const picker = page.getByLabel('Theme and layout');
    const linkTargets = () => navigation.locator('nav a').evaluateAll(links => links.map(link => link.href));
    const targets = await linkTargets();
    assert.ok(targets.length, 'The fixture needs authorized navigation links');
    const layouts = new Set();
    const sample = 'Unsaved fixture search';
    try {
        await field.fill(sample);
        if (mobile) {
            await opener.click();
            await page.waitForFunction(() => document.activeElement?.id === 'admin-navigation');
            await page.keyboard.press('Shift+Tab');
            assert.equal(await page.evaluate(() => document.activeElement?.getAttribute('aria-label')), 'Log out');
            await page.keyboard.press('Tab');
            assert.equal(await page.evaluate(() => document.activeElement?.getAttribute('aria-label')), 'Close navigation');
        }
        for (const choice of ['indigo', 'emerald', 'cyan', 'rose', 'amber', 'purple']) {
            await picker.selectOption(choice);
            await page.waitForFunction(name => document.documentElement.dataset.adminTheme === name, choice);
            await navigation.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
            const layout = await navigation.evaluate(el => {
                const box = el.getBoundingClientRect();
                return {
                    geometry: [box.left, box.top, box.width, box.height].map(Math.round),
                    overflows: document.documentElement.scrollWidth > innerWidth + 1,
                    columns: getComputedStyle(el.querySelector('nav')).gridTemplateColumns,
                    current: localStorage.getItem('admin_theme'),
                };
            });
            assert.equal(layout.current, choice);
            assert.equal(layout.overflows, false, 'Document overflow for ' + choice);
            if (choice === 'emerald') assert.equal(layout.columns.split(' ').length, 2, 'Directory columns');
            layouts.add(layout.geometry.join(','));
            assert.deepEqual(await linkTargets(), targets, 'Authorized links for ' + choice);
            assert.equal(await field.inputValue(), sample, 'Unsaved value for ' + choice);
        }
        assert.equal(layouts.size, 6, 'Each preset needs distinct navigation geometry at ' + width);
        if (mobile) {
            await picker.focus();
            await page.keyboard.press('Escape');
            await navigation.waitFor({state: 'hidden'});
            await page.waitForFunction(() => document.activeElement?.getAttribute('aria-label') === 'Open navigation');
        }
    } finally {
        await page.evaluate(theme => applyAdminTheme(theme), originalTheme);
        if (mobile && await navigation.isVisible()) await navigation.getByRole('button', {name: 'Close navigation'}).click();
        await field.fill(initialValue);
    }
}
