// Run with node scripts/cloud-local-order-contact-smoke.mjs after npm ci.
// Loopback component smoke. Real shared HTML, Alpine actions and JS, synthetic API responses.
import { readFileSync } from 'node:fs';
import { strict as assert } from 'node:assert';
import { assertLocalOnlyBaseUrl, attachDiagnostics, launchLocalBrowser, saveEvidenceScreenshot } from './lib/local-browser.mjs';

const read = path => readFileSync(new URL('../' + path, import.meta.url), 'utf8');
const base = assertLocalOnlyBaseUrl('http://127.0.0.1:8187');
const start = { id: 1, name: 'Demo Guest', phone: '03000000059', address: 'Lane A' };
const match = { id: 2, name: start.name, phone: '03000000058', address: 'Lane B', total_orders: 4 };
const other = { ...match, id: 3, name: 'Demo Two', address: 'Lane C' };
const { browser } = await launchLocalBrowser();

async function run(panel, width, locale) {
    const page = await browser.newPage({ viewport: { width, height: width === 390 ? 760 : 820 } });
    page.setDefaultTimeout(4000);
    const logs = attachDiagnostics(page);
    const writes = [];
    let allow = true, manager = true, changed = false;
    page.on('dialog', async event => allow ? event.accept() : event.dismiss());
    const prefix = '/' + panel + '/api/customers/';
    const strings = Object.fromEntries([...read('lang/' + locale + '/pos-contact.php').matchAll(/'([^']+)' => '([^']*)'/g)].map(m => [m[1], m[2]]));
    const dialog = read('resources/views/pos/partials/order-customer-contact.blade.php')
        .replace(/\{\{--[\s\S]*?--\}\}/g, '')
        .replace('{{ $customerApi }}', prefix).replace('{{ csrf_token() }}', 'synthetic')
        .replace(/\{\{ json_encode\(.*?\) \}\}/, JSON.stringify(strings).replaceAll('"', '&quot;'))
        .replace(/\{\{ __\('pos-contact\.(\w+)'\) \}\}/g, (_, key) => strings[key]);
    assert.ok(!dialog.includes('{{'));
    const source = read('resources/views/' + panel + '/universal.blade.php');
    const edit = source.match(/<button type="button" data-edit-customer-contact[\s\S]*?<\/button>/)[0]
        .replace(/\{\{.*?\}\}/g, 'Edit');
    const index = source.search(/^        (?:async )?editCustomerContact\(/m);
    const method = source.slice(index, source.indexOf('\n        },', index) + 11).replace(/\{\{.*?\}\}/g, 'fixture');
    const html = `<!doctype html><html lang="${locale}" dir="${locale === 'ur' ? 'rtl' : 'ltr'}">
    <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>
    * {box-sizing:border-box} body{font:16px system-ui;background:#eef2f7}button,input{font:inherit;border:0}</style>
    <script src="/phone.js"></script><script src="/editor.js"></script>
    <script>window.TXT={}; function restaurantPos(){return {
      selectedCustomer:${JSON.stringify(start)}, cart:[{quantity:2}], discountValue:7, customerNtn:'OLD',
      customerStats:{total_orders:9}, selectedDeliveryAddress:'Gate A', allCustomers:[${JSON.stringify(start)}],
      editingCustomerId:null, orderType:'delivery', hasDeliveryPortion(){return true}, loadCustomerAddresses(){},
      showToast(msg){this.message=msg}, ${method}
    }}</script><script src="/alpine.js" defer></script>
    <body><div x-data="restaurantPos()" id="sale">${edit}${dialog}</div></body></html>`;
    const assets = {'/phone.js': read('public/js/pos-phone-identity.js'), '/editor.js': read('public/js/pos-order-contact.js'),
        '/alpine.js': read('node_modules/alpinejs/dist/cdn.min.js')};
    await page.route('**/*', async route => {
        const req = route.request(), url = new URL(req.url());
        assert.equal(url.origin, base);
        const path = url.pathname;
        if (path === '/') return route.fulfill({ contentType: 'text/html', body: html });
        if (assets[path]) return route.fulfill({ contentType: 'text/javascript', body: assets[path] });
        if (path.endsWith('customer-lookup')) return route.fulfill({ json: {found:false} });
        assert.ok(path.startsWith(prefix));
        const data = req.postDataJSON();
        if (path === prefix + 'resolve') {
            const suffix = data.phone.slice(-2);
            if (suffix === '52') await new Promise(resolve => setTimeout(resolve, 420));
            const rows = suffix === '58' ? [changed ? {...match, name:'Concurrent edit'} : match] : suffix === '57' ? [match,other].map(item=>({...item,phone:data.phone})) : [];
            const status = suffix === '56' ? 'inactive' : rows.length === 2 ? 'ambiguous' : rows.length ? 'matched' : 'available';
            return route.fulfill({ json: { status, matches:rows, can_edit_phone:manager, manage_url:manager && status === 'inactive' ? '/'+panel+'/customers?q=demo' : null } });
        }
        writes.push({path, data});
        const customer = path.endsWith('/create') ? {id:4, ...data} : {...start, name:data.name, phone:data.phone || start.phone};
        return route.fulfill({json:{success:true, customer}});
    });
    const button = key => page.locator('[data-action="' + key + '"]');
    const input = key => page.locator('dialog [name="' + key + '"]');
    const state = () => page.evaluate(() => JSON.parse(JSON.stringify(Alpine.$data(document.querySelector('#sale')).selectedCustomer)));
    const open = async (saved = false) => {
        await page.goto(base + '/');
        await page.waitForFunction(() => document.getElementById('sale')._x_dataStack);
        if (saved) await page.evaluate(panel => {
            const ui = Alpine.$data(document.getElementById('sale'));
            ui._savedOrderContact = { ...ui.selectedCustomer };
            ui[panel === 'pos' ? 'recalledOrderId' : 'activeDraftId'] = 45;
        }, panel);
        await page.locator('[data-edit-customer-contact]').click();
        await page.locator('dialog[open]').waitFor();
    };
    const closed = async id => {
        await page.locator('dialog').waitFor({state:'hidden'});
        assert.equal((await state()).id,id);
        const order = await page.evaluate(() => {
            const data = Alpine.$data(document.getElementById('sale'));
            return [data.cart[0].quantity, data.discountValue, data.selectedDeliveryAddress, data.customerNtn];
        });
        assert.deepEqual(order.slice(0,2), [2,7]);
        if (id !== 1 && panel === 'fbr-pos') assert.equal(order[3],'');
        return order[2];
    };
    const enter = suffix => input('phone').fill('030000000' + suffix);
    await open();
    const keyChecks = await input('phone').evaluate(node => ['F5', 's', 'c', 'Tab'].map(key =>
        node.dispatchEvent(new KeyboardEvent('keydown', {key, ctrlKey:key.length === 1, bubbles:true, cancelable:true}))));
    assert.deepEqual(keyChecks,[false,false,true,true]);
    await enter('58');
    await button('use').waitFor();
    assert.ok(await button('create').isHidden() && await button('update').isHidden());
    assert.equal(await input('address').inputValue(),'');
    assert.ok(await page.locator('dialog').evaluate(d => d.scrollWidth <= d.clientWidth + 1));
    await saveEvidenceScreenshot(page,'contact-'+panel+'-'+width);
    allow = false;
    await button('use').click();
    assert.deepEqual(await state(),start);
    allow = true;
    await button('use').click();
    assert.equal(await closed(2),'Lane B');
    await open();
    await enter('58');
    await button('use').waitFor();
    changed = true;
    await button('use').click();
    await button('retry').waitFor();
    assert.deepEqual(await state(),start);
    changed = false;
    // A response for the previous number cannot populate a newer search.
    await enter('52');
    await page.waitForTimeout(255);
    await enter('57');
    await button('use').last().waitFor();
    assert.equal(await button('use').count(),2);
    await button('use').nth(1).click();
    assert.equal(await closed(3),'Lane C');
    await open();
    await enter('56');
    await page.locator('[data-field=manage]').waitFor();
    assert.equal(await button('use').count(),0);
    await enter('58');
    await button('use').waitFor();
    await input('phone').fill('0300');
    assert.equal(await button('use').count(),0);
    assert.ok(await button('create').isHidden() && await button('once').isHidden());
    await page.keyboard.press('Escape');
    await closed(1);
    await open();
    await enter('55');
    await input('address').fill('Gate D');
    await button('once').click();
    assert.equal(await closed(null),'Gate D');
    // A held order / parked draft must not display a corrected master contact
    // while the saved bill will still use the phone captured when it was parked.
    await open(true);
    assert.ok(await button('update').isHidden());
    await enter('53');
    await button('create').waitFor();
    assert.ok(await button('update').isHidden());
    await enter('59');
    await input('name').fill('New recipient');
    await button('once').click();
    assert.equal(await closed(null),'Gate A');
    await page.locator('[data-edit-customer-contact]').click();
    await input('name').fill('Another recipient');
    await button('once').click();
    assert.equal(await closed(null),'Gate A');
    assert.equal(writes.length,0);
    await open();
    await enter('55');
    await button('create').waitFor();
    await input('address').fill('New home');
    await button('create').click();
    assert.equal(await closed(4),'New home');
    assert.equal(writes[0].path,prefix+'create');
    assert.equal(writes[0].data.name,start.name);
    await open();
    await enter('54');
    await button('update').click();
    assert.equal(await closed(1),'Gate A');
    assert.equal(writes[1].path,prefix+'1/contact');
    assert.equal(writes[1].data.expected_phone,start.phone);
    assert.equal(writes[1].data.expected_name,start.name);
    await open();
    await input('name').fill('Corrected name');
    await button('update').click();
    await closed(1);
    assert.equal(writes[2].path,prefix+'1/name');
    assert.equal(writes[2].data.phone,undefined);
    if (panel === 'fbr-pos') {
        manager = false;
        await open();
        await enter('53');
        await button('create').waitFor();
        assert.ok(await button('update').isHidden());
        await button('cancel').click();
    }
    assert.equal(writes.length,3);
    assert.deepEqual([...logs.consoleErrors,...logs.pageErrors,...logs.failedRequests,...logs.httpErrors],[]);
    console.log(panel,width,locale,'PASS',logs.summary());
    await page.close();
}
try {
    for (const panel of ['pos','fbr-pos']) {
        await run(panel,390,'ur');
        await run(panel,1366,'en');
        await run(panel,375,'rur');
    }
} finally { await browser.close(); }
