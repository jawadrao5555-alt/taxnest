// Disposable Alpine shell using the production component and Blade markup.
// All responses are synthetic. No server, printer or customer session.
const { chromium } = require('playwright-core');
const { readFileSync } = require('node:fs');
const assert = require('node:assert/strict');
const load = file => readFileSync(file, 'utf8');
const partial = load('resources/views/pos/partials/kot-status-banner.blade.php')
    .replace(/<script .*?<\/script>/, '').replace(/x-data="kotAlerts.*?"/, 'x-data="kotAlerts(1,\'/confirm\',\'test\')"')
    .replace("@include('pos.partials.kot-action-required-banner')",
        load('resources/views/pos/partials/kot-action-required-banner.blade.php'));
const shell = `<style>[x-cloak]{display:none}aside{display:flex}</style>
    <main @keydown.enter="sales++" x-data="{kotStatusJobs:[],kotActionRequired:[],kotStatusMeta:{},_kotStatusLoading:false,loadKotAttention(page){if(page) this.kotStatusMeta.page=page},sales:0}">
    ${partial}<button id="sell" @click="sales++" x-text="sales"></button></main>`;
const jobs = Array.from({length:9}, (_,i) => ({
    id:i+1, restaurant_order_id:100+i, state:'action_required', printer:'p1',
    label:i === 0 ? 'Output uncertain. Check the tray.' : 'Storage full', fingerprint:'attempt'+i, can_confirm:true,
})).concat({id:10,restaurant_order_id:100,state:'printed',printer:'92',label:'Accepted',fingerprint:'other'});
(async () => {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined });
    try {
        for (const width of [1366,390]) {
            const page = await browser.newPage({ viewport: { width, height: 800 } });
            const errors = [], posts = [];
            page.on('pageerror', e => errors.push(e.message));
            await page.route('**/*', route => {
                if (route.request().method() === 'POST') {
                    posts.push(route.request().postDataJSON());
                    return route.fulfill({json:{received:true}});
                }
                return route.fulfill({contentType:'text/html',body:shell});
            });
            await page.clock.install();
            const poll = rows => page.evaluate(data => {
                Alpine.$data(document.querySelector('main')).kotStatusJobs = data;
            }, rows);
            const start = async () => {
                await page.goto('http://kot.invalid/');
                await page.addScriptTag({path:'public/js/kot-alerts.js'});
                await page.addScriptTag({path:'node_modules/alpinejs/dist/cdn.min.js'});
                await page.waitForFunction(() => document.querySelector('main')._x_dataStack);
                await poll(jobs);
            };
            await start();
            const dismiss = page.getByRole('button',{name:'Dismiss KOT warning'});
            const badge = page.locator('aside > button').first();
            await dismiss.waitFor({timeout:2000});
            assert.match(await badge.innerText(), /9/);
            await page.locator('#sell').click();
            assert.equal(await page.locator('#sell').innerText(),'1');
            await page.clock.fastForward(3000);
            await poll(jobs);
            assert.equal(await dismiss.isVisible(),true);
            await page.clock.fastForward(2000);
            await dismiss.waitFor({state:'hidden',timeout:1000});
            await poll(jobs);
            assert.equal(await dismiss.isVisible(),false);
            await start();
            await badge.waitFor({timeout:1500});
            assert.equal(await dismiss.isVisible(),false);
            const changed = [{...jobs[0],fingerprint:'retry'}, ...jobs.slice(1)];
            await poll(changed);
            await dismiss.waitFor({timeout:1500});
            await dismiss.press('Enter',{timeout:1500});
            await dismiss.waitFor({state:'hidden',timeout:1000});
            await poll(changed);
            assert.equal(await dismiss.isVisible(),false);
            await page.evaluate(job => {
                const main = Alpine.$data(document.querySelector('main'));
                window.dispatches = [];
                Object.assign(main, {
                    kotActionRequired:[job],
                    trySilentPrint(payload){ window.dispatches.push(payload); return Promise.resolve(false); },
                    _printViaIframe(frame,url){ window.dispatches.push(url); },
                });
            }, changed[0]);
            await badge.press('Enter');
            const dialog = page.getByRole('dialog');
            await dialog.waitFor({timeout:1500});
            assert.equal(await dialog.locator('li').count(),10);
            assert.ok(await dialog.evaluate(el=>el.scrollWidth <= el.clientWidth));
            assert.deepEqual(posts,[]);
            assert.equal(await dialog.locator('[data-kot-action-required]').isVisible(), true);
            assert.equal(await dialog.getByRole('button',{name:/reprint/i}).count(), 0);
            assert.equal(await dialog.getByText(/92.*Order #100/).count(),1);
            await dialog.getByRole('button',{name:/job #1 on p1/}).click();
            await dialog.getByText(/recorded for job/).waitFor({timeout:1500});
            await poll(changed);
            assert.deepEqual(posts,[{job_id:1,fingerprint:'retry',slip_received:true}]);
            await page.keyboard.press('Escape');
            await dialog.waitFor({state:'hidden',timeout:1500});
            assert.match(await badge.innerText(), /8/);
            assert.equal(await page.locator('#sell').innerText(),'0', 'KOT Enter cannot start a sale');
            await page.evaluate(() => {
                Alpine.$data(document.querySelector('main')).kotStatusMeta = { open:2050, page:1, pages:137 };
            });
            assert.match(await badge.innerText(), /2050/);
            await badge.click();
            await dialog.getByRole('button',{name:'Older'}).click();
            await poll([{ ...jobs[0], fingerprint:'old-on-page-2' }]);
            await dialog.getByText(/2 \/ 137/).waitFor({timeout:1500});
            assert.equal(await dismiss.isVisible(), false);
            await dialog.getByRole('button',{name:'Newer'}).click();
            await dialog.getByText(/1 \/ 137/).waitFor({timeout:1500});
            await page.keyboard.press('Escape');
            assert.deepEqual(await page.evaluate(() => window.dispatches), []);
            assert.deepEqual(errors,[]);
            console.log(width,'passed');
            await page.close();
        }
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
