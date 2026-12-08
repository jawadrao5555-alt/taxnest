import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {launchLocalBrowser} from '../lib/local-browser.mjs';

const source = readFileSync(new URL('../../resources/views/saas-admin/live-ops/daily-history.blade.php', import.meta.url), 'utf8');
const controls = source.slice(source.indexOf('<section'), source.indexOf('<h3'));
const script = source.slice(source.indexOf('<script>'), source.indexOf('</script>') + 9);

for (const width of [390, 1280]) {
    test('Daily history searches retained events locally at ' + width, async t => {
        const {browser} = await launchLocalBrowser();
        t.after(() => browser.close());
        const page = await browser.newPage({viewport:{width,height:800}});
        await page.route('**/*', route => route.abort());
        await page.setContent(controls + `
            <details data-history-group><summary>2026-12-05</summary>
                <p>Earlier changes omitted</p>
                <p data-history-entry>14:30 Worker stale</p><p data-history-entry>15:00 Recovered</p>
            </details>
            <details data-history-group open><summary>2026-12-06</summary><p data-history-entry>14:30 Worker stale</p></details>
            <details data-history-group><summary>Release · Unavailable</summary></details>
            <details id="product"><summary>Other product checks</summary></details>
            </section>` + script);
        const input = page.getByRole('searchbox');
        assert.equal(await input.count(), 1);
        await input.fill('2026-12-05   WORKER 14:30');
        const groups = page.locator('[data-history-group]:visible');
        assert.equal(await groups.count(), 1);
        assert.match(await groups.innerText(), /Earlier changes omitted/);
        assert.deepEqual(await groups.locator('[data-history-entry]:visible').allTextContents(), ['14:30 Worker stale']);
        await input.fill('unavailable');
        assert.match(await groups.innerText(), /Release/);
        await input.fill('<no match>');
        assert.equal(await groups.count(), 0);
        assert.match(await page.getByRole('status').innerText(), /0 of 3/);
        assert.equal(await page.locator('#product').isVisible(), true);
        await page.getByRole('button', {name:'Clear search'}).click();
        assert.equal(await groups.count(), 3);
        assert.deepEqual(await groups.evaluateAll(nodes => nodes.map(node => node.open)), [false,true,false]);
        assert.equal(await page.locator('[data-history-entry][hidden]').count(), 0);
    });
}
