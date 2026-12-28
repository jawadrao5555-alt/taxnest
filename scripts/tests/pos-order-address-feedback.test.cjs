const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const read = path => fs.readFileSync(path, 'utf8');
const run = (panel, lang, opts={}) => {
    const strings = read('lang/' + lang + '/pos-contact.php');
    const labels = Object.fromEntries([...strings.matchAll(/'([A-Za-z]+)' => '([^']*)'/g)].map(m => [m[1], m[2]]));
    const nodes = {}, requests = [], toasts = [];
    const node = key => nodes[key] ||= { dataset: {}, replaceChildren(){this.child=null;}, append(button){this.child=button;}, focus(){}, select(){} };
    const dialog = {dataset: {api: '/' + panel + '/api/customers/', labels: JSON.stringify(labels)},
        querySelector: k => k === 'fieldset' ? {querySelector: node} : node(k),
        querySelectorAll: () => [], showModal(){this.open=true;}, close(){this.open=false;}};
    const window = {addEventListener(){}, removeEventListener(){}, confirm:()=>opts.confirm!==false};
    const saved = {id:1, name:'Fixture', phone:'03000000058', address:'Original'};
    let release; const loads=[];
    const ctx = vm.createContext({window, document:{getElementById:()=>dialog,createElement:()=>({dataset:{}})}, AbortController,
        setTimeout,clearTimeout,fetch:async (url, options)=>{
            const body = JSON.parse(options.body);
            requests.push([url, options.method, body]);
            if (url.endsWith('/resolve')) return {ok:true,status:200,json:async()=>({
                can_update_default_address:true,status:'matched',matches:[{...saved}],...opts.resolve})};
            return new Promise((done,reject) => {release = (status=200,data) => {
                if(!status) return reject(new Error('lost reply'));
                done({ok:status===200,status,json:async()=>data || (url.endsWith('/addresses/0')
                    ? {success:true,customer_id:1,address:{id:0,address:body.address}}
                    : {success:true,customer:{...saved,name:body.name}})});
            };});
        }});
    for(const file of ['pos-phone-identity','pos-order-contact'])
        vm.runInContext(read('public/js/'+file+'.js'),ctx);
    const ui={selectedCustomer:{...saved},allCustomers:[{...saved}], orderType:'delivery',
        cart:[], hasDeliveryPortion:()=>true,selectedDeliveryAddress:opts.destination || 'Original', ...opts.ui,
        loadCustomerAddresses(x){loads.push(x);},showToast:t=>toasts.push(t)};
    window.TNOrderContact.open(ui,ui.selectedCustomer);
    const address=node('[name=address]');
    address.value='Order gate';address.oninput();
    return {ui, labels, requests, toasts, node, loads, dialog, release:(...args)=>release(...args),
        button:()=>node('[data-field="matches"]').child, notice:()=>node('[data-field="notice"]').textContent,
        click:key=>node('[data-action="'+key+'"]').onclick()};
};
for(const panel of ['pos','fbr-pos']) for(const lang of ['en','rur','ur']){
    test(panel+' '+lang+' address edit does not imply profile save',async()=>{
        const f=run(panel,lang);
        assert.match(f.node('[data-field="notice"]').textContent,/on this order|sirf is order|صرف اس آرڈر/);
        const promise=f.click('update');f.release();await promise;
        assert.deepEqual(f.requests,[['/'+panel+'/api/customers/1/name','PATCH',
            {name:'Fixture',expected_name:'Fixture',expected_phone:'03000000058'}]]);
        assert.equal(f.ui.selectedDeliveryAddress,'Order gate');
        assert.equal(f.ui.selectedCustomer.address,'Original');
        assert.equal(f.toasts[0],f.labels.address+' · 03000000058');
    });
    test(panel+' '+lang+' name and destination describe both scopes',async()=>{
        const f=run(panel,lang);f.node('[name=name]').value='Renamed';
        const p=f.click('update');f.release();await p;
        assert.equal(f.ui.selectedCustomer.name,'Renamed');
        assert.equal(f.ui.selectedCustomer.address,'Original');
        assert.equal(f.toasts[0],f.labels.saved+' · '+f.labels.address+' · 03000000058');
    });
    test(panel+' '+lang+' order-only no write and stale response ignored',async()=>{
        const f=run(panel,lang);await f.click('once');
        assert.equal(f.requests.length,0);assert.equal(f.ui.selectedCustomer.id,null);
        assert.equal(f.ui.selectedDeliveryAddress,'Order gate');
        const other=run(panel,lang);const p=other.click('update');
        other.ui.selectedCustomer={id:2,name:'Fixture',phone:'03000000059'};
        other.ui.selectedDeliveryAddress='Other';other.release();await p;
        assert.equal(other.ui.selectedDeliveryAddress,'Other');assert.equal(other.toasts.length,0);
    });
}

const tick=()=>new Promise(resolve=>setImmediate(resolve));
for(const lang of ['en','rur','ur']) {
    test(lang+' explicit default requires one confirmation, keeps identity and selects only on acknowledgment',async()=>{
        const f=run('pos',lang,{destination:'Side gate'});
        const choice=f.button();assert.equal(choice.textContent,f.labels.updateDefault);
        const p=choice.onclick();await choice.onclick();await tick();
        assert.equal(f.ui.selectedDeliveryAddress,'Side gate');
        assert.deepEqual(f.requests,[
            ['/pos/api/customers/resolve','POST',{phone:'03000000058',check_default_address:true}],
            ['/pos/customers/1/addresses/0','PATCH',{address:'Order gate',expected_address:'Original',
                expected_label:null,checkout_identity:{id:1,name:'Fixture',phone:'03000000058'}}]
        ]);
        f.release();await p;
        assert.equal(f.ui.selectedCustomer.address,'Order gate');assert.equal(f.ui.selectedCustomer.id,1);
        assert.equal(f.ui.allCustomers[0].address,'Order gate');
        assert.equal(f.ui.selectedDeliveryAddress,'Order gate');assert.deepEqual(f.loads,['Order gate']);
        assert.deepEqual(f.toasts,[f.labels.defaultSaved]);
    });
    test(lang+' secondary back to default is still an order-only selection',async()=>{
        const f=run('pos',lang,{destination:'Side gate'});
        f.node('[name=address]').value='Original';
        const p=f.click('update');f.release();await p;
        assert.equal(f.toasts[0],f.labels.address+' · 03000000058');
    });
}
test('no cross-panel or saved-order action, pending or changed identity',async()=>{
    assert.ok(!run('fbr-pos','en').button());
    for(const ui of [{editingBillId:2},{incomingOrderId:2},{recalledOrderId:2},{activeDraftId:2},{hasDeliveryPortion:()=>false}])
        assert.ok(!run('pos','en',{ui}).button());
    for(const mutate of [f=>f.ui.holdAttemptUuid='pending',f=>f.ui.cart=[],f=>f.ui.selectedCustomer.id=2,
        f=>f.ui.selectedCustomer.address='Already changed',f=>f.node('[name=phone]').value='03000000059',
        f=>f.node('[name=name]').value='Other']){
        const f=run('pos','en');const button=f.button();mutate(f);await button.onclick();assert.equal(f.requests.length,0);
    }
});
test('permission, identity, inactive/shared, stale default or declined confirmation keep the order-only action',async()=>{
    for(const opts of [{confirm:false},{resolve:{can_update_default_address:false}},
        {resolve:{can_update_default_address:null}},{resolve:{status:'inactive'}},{resolve:{status:'ambiguous'}},
        {resolve:{matches:[{id:1,phone:'03000000058',name:'Fixture',address:'Changed'}]}}]){
        const f=run('pos','en',opts);await f.button().onclick();
        assert.equal(f.requests.length,1);assert.equal(f.ui.selectedDeliveryAddress,'Original');
        if(opts.resolve?.can_update_default_address===false)assert.equal(f.notice(),f.labels.defaultDenied);
        assert.equal(f.node('[data-action="once"]').hidden,false);
        assert.equal(f.toasts.length,0);assert.equal(f.dialog.open,true);
    }
});
test('uncertain result rechecks before any retry and never repeats automatically',async()=>{
    const opts={};const f=run('pos','en',opts);
    const p=f.button().onclick();await tick();f.release(0);await p;
    assert.equal(f.requests.length,2);assert.equal(f.notice(),f.labels.failed);
    opts.resolve={matches:[{id:1,phone:'03000000058',name:'Fixture',address:'Order gate'}]};
    await f.button().onclick();assert.equal(f.requests.length,3);
    assert.equal(f.requests.filter(r=>r[1]==='PATCH').length,1);assert.equal(f.notice(),f.labels.changed);
});
test('denied, stale, duplicate, malformed ACK and changed cart stay open without applying',async()=>{
    for(const [status,data,move] of [[403],[409],[422,{message:'Duplicate'}],[503],
        [200,{success:true,customer_id:2,address:{id:0,address:'Order gate'}}],
        [200,{success:true,customer_id:1,address:{id:8,address:'Order gate'}}],[200,null,true]]){
        const f=run('pos','en');const p=f.button().onclick();await tick();
        if(move)f.ui.cart=[];f.release(status,data);await p;
        assert.equal(f.ui.selectedDeliveryAddress,'Original');assert.equal(f.ui.selectedCustomer.address,'Original');
        assert.equal(f.dialog.open,true);assert.equal(f.toasts.length,0);
        if(status===422)assert.equal(f.notice(),'Duplicate');
    }
});

test('explicit retry after transport failure performs a new check and confirmation',async()=>{
    const f=run('pos','en');
    const first=f.button().onclick();await tick();f.release(0);await first;
    const again=f.button().onclick();await tick();f.release();await again;
    assert.deepEqual(f.requests.map(r=>r[1]),['POST','PATCH','POST','PATCH']);
    assert.equal(f.ui.selectedDeliveryAddress,'Order gate');
});
test('blank or unchanged address cannot submit the default and stale cart blocks preflight reply',async()=>{
    for(const value of ['   ','Original','X'.repeat(501)]){
        const f=run('pos','en');f.node('[name=address]').value=value;
        await f.button().onclick();assert.equal(f.requests.length,0);
    }
    const f=run('pos','en');const p=f.button().onclick();f.ui.cart=[];await p;
    assert.equal(f.requests.length,1);assert.equal(f.ui.selectedDeliveryAddress,'Original');
});

test('switch same-name profile while explicit default is pending',async()=>{
 const f=run('pos','en');const p=f.button().onclick();await tick();
 assert.equal(f.requests.length,2);f.ui.selectedCustomer={id:2,name:'Fixture',phone:'03000000059',address:'Other'};
 f.ui.selectedDeliveryAddress='Other';f.release();await p;
 assert.equal(f.ui.selectedCustomer.phone,'03000000059');assert.equal(f.ui.selectedCustomer.address,'Other');
 assert.equal(f.ui.selectedDeliveryAddress,'Other');assert.deepEqual(f.toasts,[]);assert.deepEqual(f.loads,[]);
});
test('competitor changes default, 409 must not advertise success or change selected extra',async()=>{
 const f=run('pos','en',{destination:'Side'});const p=f.button().onclick();await tick();
 f.release(409,{message:'Changed'});await p;
 assert.equal(f.ui.selectedDeliveryAddress,'Side');assert.equal(f.ui.selectedCustomer.address,'Original');
 assert.deepEqual(f.toasts,[]);assert.deepEqual(f.loads,[]);assert.equal(f.notice(),f.labels.changed);
});
