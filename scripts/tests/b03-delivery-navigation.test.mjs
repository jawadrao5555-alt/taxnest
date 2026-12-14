import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
const source=fs.readFileSync(new URL('../../resources/views/pos/universal.blade.php',import.meta.url),'utf8');
const start=source.indexOf('        newSale() {');
const method=source.slice(start,source.indexOf('\n        },',start)+11);
const a=source.indexOf('function tnDeliverySaleState()'),b=source.indexOf('</script>',a);
const boardCode=source.slice(a,b).replace(/{{\s*route\('pos.deliveries'[\s\S]*?}}/g,'/pos/deliveries').replace(/{{\s*route\('pos.invoice.create'[\s\S]*?}}/g,'http://127.0.0.1/pos/invoice/create');
function fixture(){let answer=false,focused=0,clears=0,refreshes=0,committed=false;const callbacks={},attributes={},timers=new Map(),root={},wrap={style:{display:'none'}},hint={hidden:true},doc={querySelector:selector=>selector==='[data-tn-delivery-updated]'?(committed?{}:null):{},addEventListener:(type,fn)=>callbacks['child-'+type]=fn};const frame={getAttribute:key=>attributes[key]||null,setAttribute:(key,value)=>attributes[key]=value,removeAttribute:key=>delete attributes[key],addEventListener:(type,fn)=>callbacks[type]=fn,contentDocument:doc};const elements={'tn-delivery-board':wrap,'tn-delivery-board-frame':frame,'tn-delivery-board-error':hint};const body={appendChild:el=>{el.parentElement=body;}};const context=vm.createContext({URL,confirm:()=>answer,setTimeout:fn=>{const id=timers.size+1;timers.set(id,fn);return id;},clearTimeout:id=>timers.delete(id),document:{body,querySelector:()=>root,getElementById:id=>elements[id],addEventListener:()=>{}},window:{location:{origin:'http://127.0.0.1'},TXT:{current_order_has:'Current cart ',new_sale_started:'New sale',order_action_in_progress:'Wait'}}});const ui=vm.runInContext('({'+method+'})',context);Object.assign(ui,{cart:[{id:1}],submitting:false,_tableSelectionBusy:false,$nextTick:fn=>fn(),$refs:{searchInput:{focus:()=>focused++}},showToast:()=>{},loadLocalBills:()=>refreshes++,clearCart:()=>{clears++;ui.cart=[];}});context.window.Alpine={$data:()=>ui};vm.runInContext(boardCode,context);return{context,ui,wrap,frame,hint,callbacks,timers,attributes,answer:value=>answer=value,focused:()=>focused,clears:()=>clears,refreshes:()=>refreshes,committed:value=>committed=value,doc};}
test('embedded New Sale cancellation preserves cart and overlay; confirmation dismisses and restores focus',()=>{const f=fixture();f.context.tnOpenDeliveryBoard();assert.equal(f.wrap.parentElement,f.context.document.body);const cart=f.ui.cart;f.context.tnDeliveryNewSale();assert.equal(f.ui.cart,cart);assert.equal(f.wrap.style.display,'block');assert.equal(f.clears(),0);f.answer(true);f.context.tnDeliveryNewSale();assert.equal(f.ui.cart.length,0);assert.equal(f.wrap.style.display,'none');assert.equal(f.attributes.src,undefined);assert.ok(f.focused()>=1);});
test('active payment/table reservation blocks New Sale without clearing a draft',()=>{for(const key of ['submitting','_tableSelectionBusy']){const f=fixture();f.context.tnOpenDeliveryBoard();f.answer(true);f.ui[key]=true;f.context.tnDeliveryNewSale();assert.equal(f.clears(),0);assert.equal(f.wrap.style.display,'block');}});
test('frame errors are local and Retry does not clear the counter cart',()=>{const f=fixture();f.context.tnOpenDeliveryBoard();f.callbacks.error();assert.equal(f.hint.hidden,false);f.context.tnRetryDeliveryBoard();assert.equal(f.hint.hidden,true);assert.equal(f.clears(),0);f.doc.querySelector=()=>null;f.callbacks.load();assert.equal(f.hint.hidden,false);assert.equal(f.ui.cart.length,1);f.context.tnCloseDeliveryBoard();assert.equal(f.ui.cart.length,1);});
test('same-origin exact New Sale link is intercepted; foreign origins and edit links are not',()=>{const f=fixture();f.context.tnOpenDeliveryBoard();f.callbacks.load();for(const href of ['https://foreign.invalid/pos/invoice/create','http://127.0.0.1/pos/invoice/create?edit_bill=1']){let stopped=0;f.callbacks['child-click']({target:{closest:()=>({href,target:'',hasAttribute:()=>false})},preventDefault:()=>stopped++,stopImmediatePropagation:()=>stopped++});assert.equal(stopped,0);}let stopped=0;f.callbacks['child-click']({target:{closest:()=>({href:'http://127.0.0.1/pos/invoice/create',target:'',hasAttribute:()=>false})},preventDefault:()=>stopped++,stopImmediatePropagation:()=>stopped++});assert.equal(stopped,2);assert.equal(f.clears(),0);});

test('New Sale leaves provisional editing through its existing no-write exit only after confirmation',()=>{const f=fixture();let exits=0;f.ui.editingBillId=17;f.ui.cancelEditMode=()=>exits++;f.context.tnOpenDeliveryBoard();const cart=f.ui.cart;f.context.tnDeliveryNewSale();assert.equal(exits,0);assert.equal(f.ui.cart,cart);f.answer(true);f.context.tnDeliveryNewSale();assert.equal(exits,1);assert.equal(f.clears(),0);assert.equal(f.wrap.style.display,'none');});

test('successful embedded settlement refreshes the pending badge without leaving the sale', () => {
    const f = fixture();
    const cart = f.ui.cart;
    f.context.tnOpenDeliveryBoard();
    f.callbacks.load();
    assert.equal(f.refreshes(), 0, 'ordinary navigation and failed writes do not trigger a refresh');
    f.committed(true);
    f.callbacks.load();
    assert.equal(f.refreshes(), 1, 'the successful POST redirect refreshes the sale list');
    assert.equal(f.ui.cart, cart);
    assert.equal(f.wrap.style.display, 'block');
});

test('confirmed inline delivery changes refresh only from the active board document', () => {
    const f = fixture();
    f.context.tnOpenDeliveryBoard();
    f.callbacks.load();
    f.callbacks['child-tn-delivery-updated']({ currentTarget: f.doc });
    assert.equal(f.refreshes(), 1);
    f.context.tnCloseDeliveryBoard();
    f.callbacks['child-tn-delivery-updated']({ currentTarget: f.doc });
    assert.equal(f.refreshes(), 1);
});

test('a confirmed settlement replaces stale rows with only the server’s outstanding cash', async () => {
    const f = fixture();
    const start = source.indexOf('        async loadLocalBills() {');
    const loader = source.slice(start, source.indexOf('\n        },', start) + 11)
        .replace(/{{[\s\S]*?}}/g, 'fixture');
    Object.assign(f.ui, vm.runInContext('({' + loader + '})', f.context));

    const selected = { id: 31, rider_open_amount: 120 };
    const unpaid = { id: 32, rider_open_amount: 75 };
    const requests = [];
    Object.assign(f.ui, {
        finalDeliveryBills: [selected, unpaid],
        localBillsRequestId: 0,
        activeLocalIndex: 0,
        filteredLocalBills: () => [],
        fetchWithTimeout(_, options) {
            assert.equal(options.cache, 'no-store');
            return new Promise(resolve => requests.push(finalDeliveries => {
                resolve({ ok: true, json: async () => ({ success: true, final_deliveries: finalDeliveries }) });
            }));
        },
    });

    const olderRefresh = f.ui.loadLocalBills();
    f.context.tnOpenDeliveryBoard();
    f.committed(true);
    f.callbacks.load();
    assert.equal(requests.length, 2);

    requests[1]([unpaid]);
    await new Promise(resolve => setImmediate(resolve));
    requests[0]([selected, unpaid]);
    await olderRefresh;

    assert.equal(f.ui.finalDeliveryBills.length, 1);
    assert.equal(f.ui.finalDeliveryBills[0], unpaid);
    assert.equal(f.ui.localBillsLoading, false);
});

test('confirmed board change resumes polling after failed read without losing outstanding cash', async () => {
    const f = fixture();
    const start = source.indexOf('        async loadLocalBills() {');
    const loader = source.slice(start, source.indexOf('\n        },', start) + 11)
        .replace(/{{[\s\S]*?}}/g, 'fixture');
    Object.assign(f.ui, vm.runInContext('({' + loader + '})', f.context), {
        finalDeliveryBills: [{ id: 9, rider_open_amount: 75 }],
        deliveryReview: true, bulkDeliveryIds: [9], localBillsRequestId: 0,
        activeLocalIndex: 0, filteredLocalBills: () => [],
        fetchWithTimeout: async () => ({ ok: false }),
    });
    f.context.tnOpenDeliveryBoard();
    f.committed(true);
    f.callbacks.load();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(f.ui.deliveryReview, false);
    assert.equal(f.ui.bulkDeliveryIds.length, 0);
    assert.equal(f.ui.deliveryRefreshFailed, true);
    assert.equal(f.ui.finalDeliveryBills[0].rider_open_amount, 75);
    f.ui.fetchWithTimeout = async () => ({ ok: true, json: async () => ({ success: true, bills: [], final_deliveries: [] }) });
    await f.ui.loadLocalBills();
    assert.equal(f.ui.deliveryRefreshFailed, false);
    assert.equal(f.ui.finalDeliveryBills.length, 0);
});
