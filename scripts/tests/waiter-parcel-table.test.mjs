import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {launchLocalBrowser} from '../lib/local-browser.mjs';

const source = readFileSync(new URL('../../resources/views/pos/waiter.blade.php', import.meta.url), 'utf8');
function method(name) {
    const start = source.indexOf('\n        '+name+'(');
    const end = source.indexOf('\n        },', start);
    assert.ok(start >= 0 && end > start, name);
    return source.slice(start,end+11);
}
function binding(name) {
    assert.ok(source.includes('@click="'+name+'"'),name);
    return Function('m','t','with(m){'+name+'}');
}
test('Parcel then Back then available table keeps the correct order and append targets', () => {
    const start = source.indexOf('const items = this.cart.map(l => ({');
    const stop = source.indexOf('\n                };',source.indexOf('this.pendingSend = {',start));
    assert.ok(start >= 0 && stop > start);
    const preview = source.slice(start,stop+19)
        .replace(/\{\{ \(\$taxInclusive .*? \}\}/,'false')
        .replace(/\{\{ isset\(\$taxMenuRate\).*? \}\}/,'null');
    assert.ok(!preview.includes('{{') && !preview.includes('fetch('));
    const methods = ['pickTable','selectButtonTable','parcelOrders','selectButtonParcel','startNewParcel'].map(method).join('\n');
    const m = Function('return ({'+methods+'\npreview(){'+preview+'\nreturn this.pendingSend;}})')();
    const parcel = binding('selectButtonParcel()'), back = binding('buttonsView = true'), choose = binding('selectButtonTable(t)');
    Object.assign(m,{buttonsView:true,canTakeaway:true,orderType:'dine_in',selectedTable:null,
        myOrders:[],cart:[],appendOrderId:null,holdAttemptUuid:'fixture',_sendState:()=>''});
    parcel(m);
    assert.equal(m.orderType,'takeaway');
    assert.equal(m.buttonsView,false);
    back(m);
    assert.equal(m.buttonsView,true);
    choose(m,{id:7,table_number:'07',status:'available'});
    m.cart.push({item_id:42,name:'Sample',quantity:2,special_notes:'sample',unit_price:1});
    const p = m.preview();
    assert.deepEqual([p.tableLabel,p.body.order_type,p.body.table_id],['07','dine_in',7]);
    const before = JSON.stringify(p);
    back(m); parcel(m);
    assert.deepEqual([m.orderType,m.selectedTable],['takeaway',null]);
    back(m); choose(m,{id:8,status:'occupied'});
    assert.deepEqual([m.tableActionFor.id,m.orderType,m.selectedTable],[8,'takeaway',null]);
    back(m); m.canTakeaway=false; m.orderType='dine_in'; parcel(m);
    assert.ok(m.buttonsView && m.orderType==='dine_in');
    choose(m,{id:9,status:'available'});
    assert.deepEqual([m.selectedTable.id,m.cart[0].quantity,m.cart[0].special_notes],[9,2,'sample']);
    assert.equal(m.pendingSend,p);
    assert.equal(JSON.stringify(p),before);
    m.pendingSend=null; m.appendOrderId=99; m.appendAttemptUuid='fixture-append';
    const ap=m.preview();
    assert.equal(ap.url,'/pos/waiter/orders/99/items');
    assert.ok(!('table_id' in ap.body));
});

// Use the view's handlers including the complete send method. Only the transport is stubbed.
function waiterMethods() {
    let code = ['pickTable','selectButtonTable','parcelOrders','selectButtonParcel','startNewParcel','_sendState','async send'].map(method).join('\n');
    code = code.replace(/\{\{.*?\}\}/g, '0');
    while (code.includes('@js(')) {
        const start = code.indexOf('@js(');
        let i = start + 4, depth = 1;
        while (depth && i < code.length) {
            if (code[i] === '(') depth++;
            if (code[i] === ')') depth--;
            i++;
        }
        assert.equal(depth, 0);
        code = code.slice(0,start) + '""' + code.slice(i);
    }
    return code;
}

test('browser clicks send dine-in with the selected table after Parcel and Back', async () => {
    const code = waiterMethods();
    const {browser} = await launchLocalBrowser();
    try {
        for (const width of [1366, 390]) {
            const page = await browser.newPage({viewport:{width,height:844}});
            await page.setContent('<button>Parcel</button><button>Back</button><button>Table 07</button><button>Send</button>');
            await page.evaluate(methods => {
                const model = Function('return ({'+methods+'})')();
                window.requests = [];
                Object.assign(model, {
                    orderType: 'dine_in', buttonsView: true, canTakeaway: true,
                    myOrders: [], cart: [], holdAttemptUuid: 'fixture', cashierId: 12,
                    showToast() {}, _afterOrderSent() {},
                    async _fetchWithTimeout(url, options) {
                        window.requests.push({url, body: JSON.parse(options.body)});
                        return {ok:true, json:async () => ({success:true})};
                    },
                });
                const buttons = document.querySelectorAll('button');
                buttons[0].onclick = () => model.selectButtonParcel();
                buttons[1].onclick = () => { model.buttonsView = true; };
                buttons[2].onclick = () => model.selectButtonTable({id:7, table_number:'07', status:'available'});
                buttons[3].onclick = () => {
                    model.cart.push({item_id:42, name:'Fixture', quantity:2, unit_price:1});
                    return model.send();
                };
                window.current = model;
            }, code);
            const click = name => page.getByRole('button', {name, exact:true}).click();
            await click('Parcel');
            assert.equal(await page.evaluate(() => window.current.orderType), 'takeaway');
            await click('Back');
            assert.equal(await page.evaluate(() => window.current.buttonsView), true);
            await click('Table 07');
            await click('Send');
            const calls = await page.evaluate(() => window.requests);
            assert.equal(calls.length, 1);
            const [{url,body}] = calls;
            assert.deepEqual([url,body.order_type,body.table_id,body.cashier_id,body.items[0].quantity],
                ['/pos/waiter/orders','dine_in',7,12,2]);
            await page.close();
        }
    } finally { await browser.close(); }
});
