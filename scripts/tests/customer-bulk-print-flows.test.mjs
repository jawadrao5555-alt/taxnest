import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
const source = fs.readFileSync(new URL('../../resources/views/pos/universal.blade.php', import.meta.url), 'utf8');
function method(name) {
  const start = source.search(new RegExp('^ {8}(?:async )?' + name + '\\(', 'm'));
  assert.ok(start >= 0);
  return source.slice(start, source.indexOf('\n        },', start) + 11);
}
test('Reprint row and both Enter handlers only open preview, which has explicit Print', () => {
  const section = source.slice(source.indexOf('x-show="showReprint"'), source.indexOf('{{-- REPRINT PREVIEW'));
  assert.ok(section.includes('@click="openReprintPreview(bill)"'));
  assert.ok(!section.includes('reprintBill('));
  assert.ok(!source.includes('this.reprintBill(rlist[this.activeReprintIndex])'));
  assert.ok(source.includes('@click="reprintBill(reprintPreviewBill); reprintPreviewBill = null"'));
  const ui = vm.runInNewContext('({' + method('openReprintPreview') + method('receiptViewUrl') + '})');
  let focused = 0;
  Object.assign(ui, {$nextTick: fn=>fn(), $refs:{reprintPreviewDialog:{focus:()=>focused++}}});
  for (const restaurant of [false, true]) {
    ui.isRestaurantMode = restaurant;
    ui.openReprintPreview({id: 91});
    assert.equal(ui.reprintPreviewBill.id, 91);
    assert.ok(!ui.receiptViewUrl(ui.reprintPreviewBill).includes('auto_print'));
  }
  assert.equal(focused,2);
});
test('preview owns checkout shortcuts without blocking native activation of its explicit Print button', () => {
  const ui=vm.runInNewContext('({'+method('reprintPreviewOwnsKey')+'})');
  ui.reprintPreviewBill={id:91};
  for(const listOpen of [false,true]) {
    ui.showReprint=listOpen;
    let prevented=0;
    const event={key:'Enter',target:{closest:()=>null},preventDefault:()=>prevented++,stopPropagation:()=>{}};
    assert.equal(ui.reprintPreviewOwnsKey(event),true);
    assert.equal(prevented,1);
    event.target.closest=()=>({tagName:'BUTTON'});
    assert.equal(ui.reprintPreviewOwnsKey(event),true);
    assert.equal(prevented,1,'focused preview Print keeps native Enter');
    event.key='F1';assert.equal(ui.reprintPreviewOwnsKey(event),true);
  }
  let stopped=false;
  ui.reprintPreviewOwnsKey({key:'Escape',preventDefault:()=>{},stopPropagation:()=>stopped=true});
  assert.equal(stopped,true);assert.equal(ui.reprintPreviewBill,null);
  assert.equal(ui.reprintPreviewOwnsKey({key:'Enter'}),false);
});
for (const methodName of ['boardProofBill', 'panelProofBill']) {
  test(`${methodName} carries fresh cash/card choice through silent and browser printing`, async () => {
    for (const silent of [false, true]) for (const payment of ['cash', 'card', 'cash']) {
      const queued = [], framed = [];
      const ui = vm.runInNewContext('({' + method(methodName) + '})', {encodeURIComponent, window:{TXT:{proof_bill_sent_to_printer:'Queued'}}});
      Object.assign(ui, {boardMenuTable:{order:{id:51}}, panelOrderId:()=>51, silentBillPrint:silent,
        trySilentPrint:async p=>{queued.push(p);return true;}, _printViaIframe:(_id,url)=>framed.push(url), showToast:()=>{}});
      ui[methodName](payment);
      await Promise.resolve();
      if (silent) { assert.equal(queued[0].proof_payment_method, payment); assert.equal(framed.length,0); }
      else { assert.ok(framed[0].endsWith('payment_method='+payment)); assert.equal(queued.length,0); }
    }
  });
}
test('receipt closes after accepted printing only when the receipt/KOT chain has drained', () => {
  const timers = [];
  const ui = vm.runInNewContext('({' + method('closeReceiptAfterAcceptedPrint') + '})', {setTimeout:fn=>timers.push(fn),Date});
  let busy = true, closes = 0;
  Object.assign(ui,{showReceipt:true,lastTransactionId:4,printChainBusy:()=>busy,cancelReceiptAutoClose:()=>{},closeReceiptPopup:()=>closes++});
  ui.closeReceiptAfterAcceptedPrint(4);
  timers.shift()();
  assert.equal(closes,0);
  busy=false;timers.shift()();assert.equal(closes,1);
  ui.closeReceiptAfterAcceptedPrint(4);ui.lastTransactionId=5;timers.shift()();assert.equal(closes,1);
});
test('iframe timeout is not print acceptance and messages must come from the receipt frame', () => {
  const methodSource = method('_printViaIframe');
  const timers = [], listeners = {};
  const frames = [];
  const ui = vm.runInNewContext('({' + methodSource + '})', {
    Date,Math,encodeURIComponent,clearTimeout:()=>{},
    document:{
      createElement:()=>({contentWindow:{},style:{},remove() { this.removed = true; }}),
      body:{appendChild:frame=>frames.push(frame)},activeElement:null
    },
    window:{location:{origin:'http://localhost'},focus:()=>{},addEventListener:(n,fn)=>listeners[n]=fn,removeEventListener:()=>{}}
  });
  const results=[];
  Object.assign(ui,{printMessageHandlers:[],pendingPrintTimers:[],queuePrintTimer:fn=>{timers.push(fn);return timers.length;}});
  ui._printViaIframe('receipt','/receipt?auto_print=1','',r=>results.push(r));
  timers.shift()();assert.equal(results[0].accepted,false);
  ui._printViaIframe('receipt','/receipt?auto_print=1','',r=>results.push(r));
  assert.equal(frames[0].removed,true);
  const frame = frames[1];
  const signal=new URL('http://localhost'+frame.src).searchParams.get('_signal');
  listeners.message({data:{type:'pos_print_done',signal,reason:'afterprint'},source:{},origin:'http://localhost'});
  assert.equal(timers.length,1);
  listeners.message({data:{type:'pos_print_done',signal,reason:'afterprint'},source:frame.contentWindow,origin:'http://localhost'});
  timers.pop()();assert.equal(results[1].accepted,true);
  assert.equal(frame.removed,true);
});

function printChain(silentKotPrint) {
  const timers = [];
  const requests = [];
  const fiscalRequests = [];
  const names = ['runAutoPrintChain', 'receiptPrintTarget', 'printReceipt', '_printReceiptInner', 'waitForFbrPosReceipt', 'printKitchenTicket'];
  const ui = vm.runInNewContext('({' + names.map(method).join('') + '})', {
    window:{TXT:{}}, Date, setTimeout:fn=>timers.push(fn),
  });
  Object.assign(ui, {
    lastTransactionId:41, lastKotPending:true, showReceipt:true, isRestaurantMode:true,
    autoPrintEnabled:true, autoKotEnabled:true, silentBillPrint:true, silentKotPrint,
    printWorkInFlight:0, kitchenSettings:{}, kdsHandlesKot:()=>false, $nextTick:fn=>fn(),
    queuePrintTimer:fn=>timers.push(fn), showToast(){}, printBeacon(){},
    _newPrintAttemptUuid:()=> 'print-attempt', praPrintGrace:async()=>{},
    closeReceiptAfterAcceptedPrint(){},
    _fetchPraStatus:async id=>new Promise(resolve=>fiscalRequests.push({id, resolve})),
    refreshReceiptIframe:()=>assert.fail('A stale receipt must not refresh the open preview'),
    trySilentPrint:async ({type,transaction_id,restaurant_order_id})=>{
      requests.push([type,transaction_id ?? restaurant_order_id]);
      return true;
    },
    _printViaIframe:(_id,url)=>requests.push(['browser',url]),
  });
  return {ui,timers,requests,fiscalRequests};
}
const flush = () => new Promise(resolve=>setImmediate(resolve));

test('two silent prints retain the paid sale after closing and starting a newer sale during fiscal wait', async () => {
  const {ui,timers,requests,fiscalRequests} = printChain(true);
  ui.runAutoPrintChain(52,'delivery');
  timers.shift()();
  assert.deepEqual(requests,[['kot',52]]);
  ui.showReceipt = false;
  ui.lastTransactionId = 42;
  ui.lastKotPending = true;
  fiscalRequests.shift().resolve({fbr_pos_pending:true});
  await flush();
  timers.shift()();
  await flush();
  assert.equal(fiscalRequests[0].id,41);
  fiscalRequests.shift().resolve({fbr_pos_ready:true});
  await flush();
  assert.deepEqual(requests,[['kot',52],['bill',41]]);
  assert.equal(ui.lastKotPending,true);
  assert.equal(ui.printWorkInFlight,0);
});

test('closing the preview during mixed printing leaves the delayed kitchen ticket scheduled', async () => {
  const {ui,timers,requests,fiscalRequests} = printChain(false);
  ui.runAutoPrintChain(52,'takeaway');
  timers.shift()();
  fiscalRequests.shift().resolve({});
  await flush();
  assert.deepEqual(requests,[['bill',41]]);
  const preview = source.match(/x-show="showReceipt"[^\n]*x-effect="([^"]+)"/);
  assert.ok(preview);
  ui.showReceipt = false;
  ui.cancelReceiptAutoClose = () => {};
  ui.stopPraPoll = () => {};
  vm.runInNewContext(preview[1],ui);
  timers.shift()();
  assert.deepEqual(requests,[['bill',41],['browser','/pos/restaurant/orders/52/kitchen-ticket?auto_print=1&delta=1']]);
});

test('receipt confirmation retains the original sale and No still permits its KOT', async () => {
  for (const yes of [true, false]) {
    const {ui,timers,requests,fiscalRequests} = printChain(true);
    let actions;
    ui.printConfirmAsk = true;
    ui.openPrintConfirm = (...callbacks) => { actions = callbacks; };
    ui.runAutoPrintChain(52,'delivery');
    ui.lastTransactionId = 42;
    ui.lastKotPending = true;
    actions[yes ? 0 : 1]();
    timers.shift()();
    if (yes) {
      fiscalRequests.shift().resolve({});
      await flush();
    }
    assert.deepEqual(requests,yes ? [['kot',52],['bill',41]] : [['kot',52]]);
    assert.equal(ui.lastKotPending,true);
  }
});

test('only a fresh single-service Delivery with missing contact asks before checkout', () => {
  let prompts = 0;
  let proceed = false;
  const code = method('confirmDeliveryWithoutContact').replace(/@json\(.+\)/, '"Missing delivery contact")');
  const ui = vm.runInNewContext('({' + code + '})', {
    window:{confirm:()=>{ prompts++; return proceed; }},
  });
  Object.assign(ui,{isRestaurantMode:true,cart:[{}],orderType:'delivery',selectedDeliveryAddress:'',hasMixedService:()=>false});
  assert.equal(ui.confirmDeliveryWithoutContact(),false);
  proceed = true;
  assert.equal(ui.confirmDeliveryWithoutContact(),true);
  ui.orderCustomerPhone = '03000000000';
  ui.selectedDeliveryAddress = 'Test address';
  assert.equal(ui.confirmDeliveryWithoutContact(),true);
  ui.selectedDeliveryAddress = '';
  for (const orderType of ['takeaway','dine_in']) {
    ui.orderType = orderType;
    assert.equal(ui.confirmDeliveryWithoutContact(),true);
  }
  ui.orderType = 'delivery';
  ui.payingHeldOrderId = 52;
  assert.equal(ui.confirmDeliveryWithoutContact(),true);
  assert.equal(prompts,2);
});

test('a pending PRA preview refresh does not block queueing the exact accepted bill', async () => {
  const {ui,requests,fiscalRequests} = printChain(true);
  ui.praPrintGrace = () => new Promise(() => {});
  const printing = ui.printReceipt();
  fiscalRequests.shift().resolve({});
  await printing;
  assert.deepEqual(requests,[['bill',41]]);
});
