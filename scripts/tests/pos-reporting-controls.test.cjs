// Native form contract only. PHP feature tests exercise real persistence and checkout.
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { chromium } = require('playwright');

const view = path => readFileSync('resources/views/' + path + '.blade.php', 'utf8');
const reporting = view('pos/partials/reporting-preference').match(/<form[\s\S]*?<\/form>/)[0];
const [stop, activate] = view('pos/ims/fee-preference').match(/<form[\s\S]*?<\/form>/g);
for (const width of [390, 1366]) {
    test('Manage Company and POS native forms at ' + width, async t => {
        const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined });
        t.after(() => browser.close());
        const page = await browser.newPage({ viewport: { width, height: 800 } });
        const saved = { pra: true, ims: true, fee: true };
        // Substitute synthetic server values into the checked-in form fragments.
        await page.route('**/*', async route => {
            const screen = new URL(route.request().url()).pathname.slice(1);
            const html = Object.entries(saved).map(([channel, on]) => {
                const source = channel === 'fee' ? (on ? activate : stop) : reporting;
                return source.replace(/action="{{.*?}}"/, 'action="/' + screen + '/' + channel + '"')
                    .replace(/@if.*?@endif/g, screen === 'admin' ? '<input type="hidden" name="from_details" value="1">' : '')
                    .replaceAll('{{ $channel }}', channel)
                    .replaceAll('{{ $company->id }}', '17')
                    .replaceAll("{{ $report['enabled'] ? 0 : 1 }}", on ? '0' : '1')
                    .replaceAll("{{ $report['enabled'] ? 'Off' : 'On' }}", on ? 'Off' : 'On')
                    .replaceAll(/{{.*?}}/g, '54321').replace('@csrf', '');
            }).join('');
            await route.fulfill({ contentType: 'text/html', body: '<!doctype html>' + html });
        });
        await page.addInitScript(() => document.addEventListener('submit', event => {
            event.preventDefault();
            window.submitted = Object.fromEntries(new FormData(event.target, event.submitter));
        }));
        for (const channel of Object.keys(saved)) {
            for (const screen of ['admin', 'company']) {
                await page.goto('https://controls.invalid/' + screen);
                await page.reload();
                const form = page.locator('form[action="/' + screen + '/' + channel + '"]');
                const button = form.locator('button');
                assert.match(await button.innerText(), saved[channel] ? /Off/ : /On/);
                await button.click();
                assert.equal(await page.evaluate(() => window.submitted), undefined);
                for (const input of await form.locator('input[required]').all()) await input.check();
                await button.click();
                const data = await page.evaluate(() => window.submitted);
                assert.equal(data.company_id, '17');
                if (channel === 'fee') {
                    assert.equal(data.confirm_outlet, 'on');
                    assert.equal(data.production_pos_id, '54321');
                    assert.equal(data.action, saved.fee ? 'activate' : 'stop');
                    saved.fee = data.action === 'stop';
                } else {
                    assert.equal(data.confirm_reporting, 'on');
                    assert.equal(data.enabled, saved[channel] ? '0' : '1');
                    saved[channel] = data.enabled === '1';
                }
            }
            await page.goto('https://controls.invalid/admin');
            assert.match(await page.locator('form[action="/admin/' + channel + '"] button').innerText(), /Off/);
        }
    });
}
