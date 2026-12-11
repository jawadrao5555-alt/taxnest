import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {launchLocalBrowser} from '../lib/local-browser.mjs';

// Exercise the actual controls and script with synthetic translations. PHP
// report contents and redaction are covered separately by AdminDailyEvidenceTest.
const source = readFileSync(new URL('../../resources/views/saas-admin/live-ops/plain-daily.blade.php', import.meta.url), 'utf8');
const reports = Object.fromEntries(['en', 'ur', 'roman'].map(lang =>
    [lang, {header:lang, items:['first', 'second']}]));
const markup = source.slice(source.indexOf('<section'), source.indexOf('@endisset'))
    .replace('@json($plain)', JSON.stringify(reports));

for (const width of [390, 1280]) {
    test('Daily Ops clipboard feedback follows the selected preview at ' + width, async t => {
        const {browser} = await launchLocalBrowser();
        t.after(() => browser.close());
        const page = await browser.newPage({viewport:{width, height:800}});
        await page.setContent(markup);
        await page.evaluate(() => Object.defineProperty(navigator, 'clipboard', {value:{
            writeText(text) {
                window.sent = text;
                return new Promise((resolve, reject) => { window.finish = ok => ok ? resolve() : reject(); });
            }
        }}));
        const copy = page.locator('[data-copy]');
        const status = page.locator('[role=status]');
        const preview = page.locator('[data-preview]');
        await copy.click();
        await page.selectOption('[data-language]', 'ur');
        await page.evaluate(() => window.finish(true));
        assert.equal(await page.evaluate(() => window.sent), 'en\n\nfirst\n\nsecond');
        assert.match(await status.innerText(), /دوبارہ/);
        assert.equal(await page.locator('#plain-daily').getAttribute('dir'), 'rtl');

        await copy.click();
        await page.selectOption('[data-item]', '1');
        await page.evaluate(() => window.finish(false));
        assert.match(await status.innerText(), /دوبارہ/);
        assert.equal(await preview.evaluate(el => el === document.activeElement), false);

        await page.selectOption('[data-language]', 'roman');
        await copy.click();
        assert.equal(await copy.isDisabled(), true);
        await page.evaluate(() => window.finish(true));
        assert.equal(await page.evaluate(() => window.sent), 'roman\n\nsecond');
        assert.equal(await status.innerText(), 'Copy ho gaya');

        await copy.click();
        await page.evaluate(() => window.finish(false));
        assert.equal(await preview.evaluate(el => el.value.slice(el.selectionStart, el.selectionEnd)), 'roman\n\nsecond');
        assert.match(await status.innerText(), /Khud copy/);
    });
}
