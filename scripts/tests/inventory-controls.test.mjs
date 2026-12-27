import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {launchLocalBrowser} from '../lib/local-browser.mjs';

const read = name => readFileSync(new URL('../../resources/views/pos/inventory/' + name + '.blade.php', import.meta.url), 'utf8');
const stockIn = read('stock-in/show');
const stock = read('stock');

test('Restock carries the same product and optional branch in both lists', () => {
    const links = read('low-stock').match(/href="[^"]*product_id=[^"]*"/g);
    assert.equal(links.length, 2);
    for (const link of links) {
        assert.ok(link.includes("route('pos.inventory.adjust')"));
        assert.ok(link.endsWith("?product_id={{ $item->product_id }}{{ $item->branch_id ? '&branch_id=' . $item->branch_id : '' }}\""));
    }
    const adjust = read('adjust-stock');
    assert.ok(adjust.includes("old('branch_id', request('branch_id', $activeBranchId ?? 0))"));
    assert.ok(adjust.includes("old('product_id', request('product_id'))"));
});

test('Stock In counts only enabled external lines, restores selections and honors Cancel confirmation', async () => {
    const {browser} = await launchLocalBrowser();
    try {
        const page = await browser.newPage();
        await page.route('**/*', route => route.abort());
        const row = stockIn.match(/<input type="checkbox" form="stock-in-post".*?>\s*$/m)[0].trim();
        const form = stockIn.match(/<form id="stock-in-post"[\s\S]*?<\/form>/)[0]
            .replaceAll(/{{.*?}}/g, '').replaceAll(/@checked\([^)]*\)/g, 'checked');
        const cancel = stockIn.split('\n').find(l => l.includes("route('pos.inventory.stock-in.cancel'"))
            .replace("{{ __('pos.stock_in_cancel_confirm') }}", 'Cancel &quot;A&quot; &amp; B?');
        const rows = [1, 2, 3].map(id => row.replace('{{ $line->id }}', id)
            .replace('@checked($line->selected)', id === 3 ? 'checked disabled' : 'checked')).join('');
        await page.setContent(form + rows + cancel + '</form>' + stockIn.match(/<script>[\s\S]*?<\/script>/)[0]);
        const lines = page.locator('input[form="stock-in-post"]');
        async function count(n) {
            assert.equal(await page.locator('[data-stock-in-count]').textContent(), String(n));
            assert.equal(await page.locator('#stock-in-post button').isDisabled(), n === 0);
        }
        await count(2);
        await lines.nth(0).uncheck();
        await count(1);
        await lines.nth(1).uncheck();
        await count(0);
        await lines.nth(0).check();
        await count(1);
        await lines.nth(0).evaluate(el => { el.checked = false; window.dispatchEvent(new Event('pageshow')); });
        await count(0);
        for (const accept of [false, true]) {
            let message;
            page.once('dialog', async d => { message = d.message(); await (accept ? d.accept() : d.dismiss()); });
            const allowed = await page.locator('form[data-confirm]').evaluate(el =>
                el.dispatchEvent(new Event('submit', {cancelable: true})));
            assert.equal(message, 'Cancel "A" & B?');
            assert.equal(allowed, accept);
        }
    } finally { await browser.close(); }
});

test('Alpine minimum editor keeps rejected input, reverts on cancel and displays acknowledged zero', async () => {
    const {browser} = await launchLocalBrowser();
    try {
        const page = await browser.newPage();
        await page.route('**/*', route => route.abort());
        const state = stock.match(/<tr x-data="([^"]*editing: false[^"]*)"/)[1]
            .replaceAll('{{ $stock->min_stock_level }}','6').replaceAll('{{ $stock->product_id }}','81')
            .replace(/\{\{ \$stock->branch_id .*? \}\}/g,'7');
        const editor = stock.slice(stock.indexOf('<template x-if="!editing">'), stock.indexOf('</td>',stock.indexOf('<template x-if="!editing">')))
            .replace("@js(__('pos.save_btn'))", "'Save'").replaceAll(/{{.*?}}/g,'fixture');
        const display = stock.match(/<td x-text="saved\.toLocaleString[^>]*>/)[0];
        await page.setContent('<table><tbody><tr x-data="' + state + '">' + display + '6</td><td>' + editor + '</td></tr></tbody></table>');
        await page.evaluate(() => {
            window.requests = [];
            window.fetch = async (url, opts) => {
                window.requests.push([url,JSON.parse(opts.body)]);
                return window.requests.length === 1 ? {ok:false,status:422} :
                    {ok:true,json:async()=>({success:true,min_stock_level:'0.00'})};
            };
        });
        await page.addScriptTag({path:'node_modules/alpinejs/dist/cdn.min.js'});
        page.setDefaultTimeout(4000);
        const buttons = page.locator('button');
        await buttons.first().click();
        const input = page.locator('input');
        await input.fill('9');
        await buttons.first().click();
        await page.locator('[role=alert]').waitFor({state:'visible'});
        assert.equal(await input.inputValue(), '9');
        await buttons.last().click();
        await buttons.first().click();
        assert.equal(await input.inputValue(), '6');
        await input.fill('0');
        await buttons.first().click();
        await page.locator('[role=status]').waitFor({state:'visible'});
        assert.equal(await page.locator('td').first().textContent(), '0');
        assert.deepEqual(await page.evaluate(()=>window.requests), ['9','0'].map(min_stock_level =>
            ['/pos/inventory/min-stock',{product_id:81,branch_id:7,min_stock_level}]));
    } finally { await browser.close(); }
});
