import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {launchLocalBrowser} from '../lib/local-browser.mjs';
const source=readFileSync(new URL('../../resources/views/pos/restaurant/table-management.blade.php',import.meta.url),'utf8');
const css=source.match(/<style>([\s\S]*?)<\/style>/)[1];
const labels=[...source.matchAll(/<label class="tn-table-setting-control">([\s\S]*?)<\/label>/g)].map(x=>x[0].replace(/{{[\s\S]*?}}/g,'').replace(/@csrf/g,'').replace(/onchange="[^"]*"/g,''));
test('actual table-setting component remains visible and operable, 1366/390 light/dark',async()=>{
 const {browser:b}=await launchLocalBrowser();
 try{for(const width of [1366,390])for(const dark of [false,true]){
  const p=await b.newPage({viewport:{width,height:844}});await p.setContent(`<html class="${dark?'dark':''}"><style>${css}</style>${labels.join('')}</html>`);
  for(const c of await p.locator('input[type=checkbox]').all()){
   assert.equal(await c.isVisible(),true);const r=await c.boundingBox();assert.ok(r.width>=20&&r.height>=20);
   await c.check();assert.equal(await c.isChecked(),true);await c.uncheck();assert.equal(await c.isChecked(),false);
   await c.focus();assert.equal(await c.evaluate(e=>document.activeElement===e),true);
  }await p.close();
 }}finally{await b.close();}
});

test('Dine-in Final makes live change prominent and keeps exact cash quiet', async () => {
    const root = new URL('../../', import.meta.url);
    const read = path => readFileSync(new URL(path, root), 'utf8');
    const view = read('resources/views/pos/universal.blade.php');
    const manifest = JSON.parse(read('public/build/manifest.json'));
    const asset = key => read('public/build/' + manifest[key].file);
    const change = view.match(/<p\b[^>]*x-text="boardCashDifferenceText\(\)"[^>]*><\/p>/)[0];
    const input = view.match(/<input id="board-cash-received"[^>]*>/)[0];
    const methods = ['r2', 'boardCashDue', 'boardCashTender', 'boardCashDifference', 'boardCashDifferenceText']
        .map(name => view.match(new RegExp('^        ' + name + '\\([^)]*\\) \\{[\\s\\S]*?\\},', 'm'))[0]);
    const {browser} = await launchLocalBrowser();
    try {
        for (const width of [1366, 390]) {
            const page = await browser.newPage({ viewport: { width, height: 768 }, locale: 'en-US' });
            await page.setContent(`<!doctype html><html class="${width === 390 ? 'dark' : ''}">
                <style>${read('public/css/mobile.css')}${asset('resources/css/app.css')}${read('public/css/taxnest-ui.css')}</style>
                <div class="max-w-sm px-4" x-data="finalCash()">${input}${change}</div>
                <script>
                    window.TXT = { change_rs_prefix: 'Change: Rs ', short_by_rs: 'Short by: Rs ', more_needed_sfx: ' more needed' };
                    function finalCash() {
                        return {
                            cashReceivedEnabled: true, boardBusy: false,
                            boardConfirm: { cashReceived: '', cashQuote: { counterDue: 3840 } },
                            ${methods.join('\n')}
                        };
                    }
                </script></html>`);
            await page.addScriptTag({content: asset('resources/js/app.js')});
            const received = page.locator('#board-cash-received');
            const line = page.locator('[aria-live="polite"]');
            await received.fill('5000');
            assert.equal(await line.textContent(), 'Change: Rs 1,160');
            const style = await line.evaluate(el => {
                const s = getComputedStyle(el);
                return { size: parseFloat(s.fontSize), weight: s.fontWeight, color: s.color, fits: el.scrollWidth <= el.clientWidth };
            });
            assert.ok(style.size >= 18 && style.weight === '900' && style.fits);
            await received.fill('3800');
            assert.equal(await line.textContent(), 'Short by: Rs 40 more needed');
            assert.notEqual(await line.evaluate(el => getComputedStyle(el).color), style.color);
            await received.fill('3840');
            assert.equal(await line.textContent(), '');
            await page.close();
        }
    } finally {
        await browser.close();
    }
});
