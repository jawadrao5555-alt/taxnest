'use strict';

// Synthetic HTML only. The desktop bridge is replaced by Chromium CDP and no spooler is invoked.
// Run with node --test scripts/tests/offline-rolls.test.cjs after installing Playwright Chromium.
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright-core');
const { renderKotHtml, planKotPrints } = require('../../pra-agent/src/local-kot');
const { receiptPaperWidth, prepareThermalPaper } = require('../../pra-agent/src/thermal-paper');

const pos = fs.readFileSync(path.resolve(__dirname, '../../resources/views/pos/universal.blade.php'), 'utf8');
const source = pos.slice(pos.indexOf('printOfflineReceipt() {'), pos.indexOf('cacheProductData() {', pos.indexOf('printOfflineReceipt() {'))).trim().replace(/,$/, '');
const title = 'Sample restaurant';
const item = 'Chicken with vegetables and extra coriander '.repeat(4);
const note = 'Pack the sauce separately. No green peppers. '.repeat(4);
const mm = n => n * 96 / 25.4;

test('Interim browser receipt and installed Local Core exact queue profiles', async t => {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined });
    t.after(() => browser.close());
    for (const roll of [58, 80]) {
        const page = await browser.newPage({ viewport: { width: Math.ceil(mm(roll)), height: 700 } });
        await page.emulateMedia({ media: 'print' });
        const method = source.replace(/\{!! .*? !!\}/g, "''")
            .replace("@json($company->name ?? 'TaxNest PRA POS')", JSON.stringify(title))
            .replace('@json($company->receipt_printer_size ?? null)', JSON.stringify(roll+'mm'));
        let html;
        let prints = 0;
        const frame = { style:{}, contentWindow:{ focus(){}, print(){prints++;} }, set srcdoc(value){html=value;} };
        const stub = { createElement: () => frame, body:{appendChild(){}} };
        const receipt = Function('window','document','setTimeout','return ({'+method+'})')(
            {TXT:{total_word:'TOTAL',offline_local_pending:'Pending',offline_local_pending_hint:'Sample'}},stub,()=>{});
        receipt.lastOfflineRec = {local_core:true, local_ref:'LOCAL-001',method:'cash',queued_at:10000,total:24680,
            items:[{name:item+'X'.repeat(80),qty:2,price:12340}]};
        receipt.r2 = n => n;
        receipt.printOfflineReceipt();
        frame.onload();
        assert.equal(prints,1);
        await page.setContent(html);
        assert.match(await page.locator('.tot').innerText(),/24,?680/);
        const expected = mm(roll===58?48:72);
        const check = async () => {
            const info = await page.locator('body').evaluate(el => ({
                width: el.getBoundingClientRect().width, overflow: el.scrollWidth-el.clientWidth,
                right: Math.max(...[...el.querySelectorAll('*')].map(x=>x.getBoundingClientRect().right)),
            }));
            assert.ok(Math.abs(info.width-expected)<1 && info.overflow<2 && info.right<=mm(roll)+1,JSON.stringify(info));
            t.diagnostic(roll+' mm '+JSON.stringify(info));
        };
        await check();
        const job = {document:{order_type:'dine_in', table_label:'T-07', order_label:'D-123', requested_at_ms:10000,
            lines:[{quantity:2,name:item,special_notes:note}], kitchen_notes:note}};
        const settings = {silent_print_enabled:true,kot_printer:'Kitchen',kot_printer_device:'pc1'};
        assert.deepEqual(planKotPrints(job,settings,'pc1'),[{printer:'Kitchen',copyLabel:null}]);
        assert.deepEqual(planKotPrints(job,settings,'pc2'),[]);
        await page.setContent(renderKotHtml(job.document,{settings}));
        // A legacy 72mm body is bounded by its available print viewport.
        assert.ok(Math.abs((await page.locator('body').boundingBox()).width-Math.min(mm(72),Math.ceil(mm(roll))))<1);
        const session = await page.context().newCDPSession(page);
        const contents = {
            debugger:{attach(){},sendCommand:(command,params)=>session.send(command,params)},
            executeJavaScript:script=>page.evaluate(script),
            insertCSS:css=>page.addStyleTag({content:css}),
        };
        for (const mode of [null,'driver','receipt']) assert.equal(await receiptPaperWidth(contents,'Kitchen',mode),null);
        const width = await receiptPaperWidth(contents,'Kitchen',roll);
        const media = await prepareThermalPaper(contents,width);
        assert.equal(media.width,roll*1000);
        assert.ok(media.height/1000>=await page.locator('body').evaluate(el=>el.scrollHeight*25.4/96));
        await check();
        const long = {...job.document, lines:[{name:'X'.repeat(100),quantity:1,special_notes:'Y'.repeat(120)}]};
        await page.setContent(renderKotHtml(long,{settings:{...settings,kot_paper:roll+'mm'}}));
        assert.equal(await receiptPaperWidth(contents,'Kitchen','receipt'),roll);
        assert.equal(await receiptPaperWidth(contents,'Kitchen','driver'),null);
        await check();
        await prepareThermalPaper(contents,roll);
        await check();
        assert.ok((await page.locator('body').innerText()).includes('X'.repeat(100)));
        // A conflicting explicit PC profile overrides the saved company roll.
        await page.setContent(renderKotHtml(long,{settings:{...settings,kot_paper:roll===58?'80mm':'58mm'}}));
        assert.equal(await receiptPaperWidth(contents,'Kitchen',roll),roll);
        await prepareThermalPaper(contents,roll);
        await check();
        // Still reject genuinely overwide content before spool.
        await page.addStyleTag({content:'table { min-width: 120mm !important; }'});
        await assert.rejects(prepareThermalPaper(contents,width),/wider than this roll/);
        await page.close();
    }
});
