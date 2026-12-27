import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {launchLocalBrowser} from '../lib/local-browser.mjs';

const source = readFileSync(new URL('../../resources/views/pos/business-profile.blade.php', import.meta.url), 'utf8');
function component(start, end) {
    const from = source.indexOf(start);
    const to = source.indexOf(end, from);
    assert.ok(from >= 0 && to > from);
    return source.slice(from, to);
}
const logo = component('<div data-saved-logo=', '\n        </div>\n\n        <div');
const link = component('<div class="min-w-0 flex-1 text-center sm:text-left" x-data=', '\n            </div>\n            @elseif');
const pixel = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAX+XDSwAAAABJRU5ErkJggg==';
const fixtureUrl = 'https://example.invalid/fixture?a=1&b=2';
function markup(saved) {
    const preview = logo.replace(/data-saved-logo="[^"]*"/, 'data-saved-logo="' + saved + '"');
    const copy = link.replaceAll('{{ $ppUrl }}', fixtureUrl.replace('&', '&amp;'));
    return (preview + copy).replace(/{{ __\('pos\.(\w+)'\) }}/g, '$1');
}

test('business profile controls recover from denied copy and cleared replacement', async () => {
    const {browser} = await launchLocalBrowser();
    try {
        for (const saved of ['', 'data:image/png;base64,' + pixel]) {
            const page = await browser.newPage();
            await page.route('**/*', route => route.abort());
            await page.setContent(markup(saved));
            await page.evaluate(() => {
                window.attempts = [];
                Object.defineProperty(navigator, 'clipboard', {value: {
                    async writeText(url) {
                        window.attempts.push(url);
                        if (window.attempts.length === 1) throw new Error('fixture denied');
                    }
                }});
            });
            await page.addScriptTag({path: 'node_modules/alpinejs/dist/cdn.min.js'});
            const button = page.locator('button[data-url]');
            const alert = page.locator('[role=alert]');
            await page.waitForFunction(() => window.Alpine && document.querySelector('[role=alert]').style.display === 'none');
            await button.click();
            await alert.waitFor({state: 'visible'});
            await button.click();
            await alert.waitFor({state: 'hidden'});
            await button.getByText('copied_excl', {exact: true}).waitFor({state: 'visible'});
            assert.deepEqual(await page.evaluate(() => window.attempts), [fixtureUrl, fixtureUrl]);

            const file = page.locator('input[name=logo]');
            const remove = page.locator('input[name=remove_logo]');
            const image = page.locator('[data-saved-logo] img');
            if (saved) await remove.check();
            else assert.equal(await remove.count(), 0);
            for (const name of ['one.png', 'two.png']) {
                await file.setInputFiles({name, mimeType: 'image/png', buffer: Buffer.from(pixel, 'base64')});
                await remove.waitFor({state: 'detached'});
                await page.waitForFunction(() => document.querySelector('[data-saved-logo] img')?.src.startsWith('blob:'));
            }
            await file.setInputFiles([]);
            if (saved) {
                await remove.waitFor({state: 'visible'});
                assert.equal(await remove.isChecked(), false);
                assert.equal(await image.getAttribute('src'), saved);
            } else {
                await image.waitFor({state: 'detached'});
                assert.equal(await remove.count(), 0);
            }
            await page.close();
        }
    } finally {
        await browser.close();
    }
});
