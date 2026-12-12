import assert from 'node:assert/strict';

// Exercise the native picker on the actual Admin form. A reload would lose
// its unsaved field, and rebuilding the sidebar could drop guarded links.
export async function verifyAdminShellLayouts(page, width, field = page.getByRole('textbox', {name: 'Company search', exact: true})) {
    const mobile = width < 1024;
    const initialValue = await field.inputValue();
    const original = await page.evaluate(() => ({ theme: getAdminTheme(), dark: document.documentElement.classList.contains('dark') }));
    const navigation = page.locator('#admin-navigation');
    const opener = page.getByRole('button', {name: 'Open navigation'});
    const picker = page.getByLabel('Theme and layout');
    const linkTargets = () => navigation.locator('nav a').evaluateAll(links => links.map(link => link.href));
    const targets = await linkTargets();
    assert.ok(targets.length, 'The fixture needs authorized navigation links');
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
        for (const dark of [false, true]) {
            await page.evaluate(value => document.documentElement.classList.toggle('dark', value), dark);
            const layouts = new Set();
            for (const choice of ['indigo', 'emerald', 'cyan', 'rose', 'amber', 'purple']) {
                await picker.selectOption(choice);
                await page.waitForFunction(name => document.documentElement.dataset.adminTheme === name, choice);
                // Measure the settled drawer, not intermediate pixels of its opening transition.
                await navigation.evaluate(async el => {
                    await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
                    await Promise.all(el.getAnimations().map(animation => animation.finished));
                });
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
        }
        if (mobile) {
            await picker.focus();
            await page.keyboard.press('Escape');
            await navigation.waitFor({state: 'hidden'});
            await page.waitForFunction(() => document.activeElement?.getAttribute('aria-label') === 'Open navigation');
        }
    } finally {
        await page.evaluate(({theme, dark}) => {
            applyAdminTheme(theme);
            document.documentElement.classList.toggle('dark', dark);
        }, original);
        if (mobile && await navigation.isVisible()) await navigation.getByRole('button', {name: 'Close navigation'}).click();
        await field.fill(initialValue);
    }
}


// The directory and release history use search fields. The company form is a
// real write-capable screen, so edit only its unsaved name and never submit.
export async function verifyAdminShellWorkflowPages(page, width, baseUrl) {
    const pages = [
        ['/admin/companies', 'main input[name="search"]'],
        ['/admin/app-updates', 'main input[name="q"]'],
        ['/admin/companies/create', 'main input[name="name"]'],
    ];
    for (const [path, selector] of pages) {
        const response = await page.goto(baseUrl + path, {waitUntil: 'domcontentloaded'});
        assert.equal(response?.status(), 200, path + ' should render for the authenticated fixture');
        if (path === '/admin/app-updates') {
            assert.ok(await page.getByRole('button', {name: 'New Update', exact: true}).isVisible(),
                'Release managers must be able to reach the update toolbar on mobile and desktop');
        }
        await verifyAdminShellLayouts(page, width, page.locator(selector).first());
    }
}
