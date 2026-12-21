export async function b03DesignsWorkflow(page,t,v,{baseUrl,waitForOperationalSurface,dismiss,saveEvidenceScreenshot,pass}) {
  const option=(stream,key)=>page.locator('[name="receipt_options_'+stream+'['+key+']"]:checked');
  const kitchen=page.locator('[name="rp_kot_paper"]');
  const savedKitchen=await kitchen.inputValue();
  const savedPaper=await page.locator('[name="rp_printer_size"]').inputValue();
  const writes=[];
  const attempted=[];
  const watch=req=>{
    if(req.method()!=='POST')return;
    const path=new URL(req.url()).pathname;
    attempted.push(path);
    if(path==='/pos/receipt-settings')writes.push(req.postData());
  };
  const ready=async key=>{
    const selector='[data-paper-view] iframe[data-ready="true"][data-selection="'+key+'"]';
    await page.locator(selector).waitFor();
    const frame=page.frameLocator(selector);
    await frame.getByText('DESIGN PREVIEW — NOT A SALE / TAX INVOICE',{exact:true}).waitFor();
    return frame;
  };
  const pick=async(stream,kind)=>{
    await page.locator('[data-kind="'+kind+'"]').click();
    await page.locator('[data-receipt-tab="'+stream+'"]').click();
    return page.locator('[data-gallery="'+stream+'-'+kind+'"]');
  };
  const save=async()=>{
    await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),page.locator('#rcptSettingsForm button[type="submit"]').click()]);
    await waitForOperationalSurface(page);await dismiss(page);
  };
  page.on('request',watch);
  try {
    for(const stream of ['local','pra']) for(const kind of ['receipt','kot']) {
      const gallery=await pick(stream,kind);
      const values=await gallery.locator('input').evaluateAll(nodes=>nodes.map(node=>node.value));
      if(values.length!==9||values[0]!=='inherit')throw Error('Nine opt-in styles including Existing required');
      for(const paper of ['80mm','58mm']) {
        await page.locator('[data-width="'+paper+'"]').click();
        let original;
        for(const design of values) {
          const radio=gallery.locator('[value="'+design+'"]');
          await radio.focus();await radio.press('Space');
          const preview=await ready([stream,kind,paper,design].join('/'));
          const html=await preview.locator('html').innerHTML();
          if(design!=='inherit'&&!html.includes('b03-'+kind+'-design:'+design))throw Error('Wrong renderer '+design);
          const body=await preview.locator('body').innerText();
          if(!body.includes('Sample'))throw Error('Preview lost full item name');
          const quantity=preview.locator(kind==='receipt'?'.items-table td.col-qty':'.items-table tr:not(.items-head) td.qty').first();
          if(!/^2(?:\.0+)?$/.test((await quantity.innerText()).trim()))throw Error('Design lost the exact item quantity');
          if(kind==='receipt'&&!body.includes('580.00'))throw Error('Design changed payable amount');
          if(kind==='kot'&&body.includes('580.00'))throw Error('KOT exposed money');
          if(await preview.locator('script').count())throw Error('Read-only preview contains executable scripts');
          const frame=page.locator('[data-paper-view] iframe');
          if(await frame.getAttribute('sandbox')!=='')throw Error('Sample sandbox missing');
          if(await preview.locator('body').evaluate(el=>el.scrollWidth)>await frame.evaluate(el=>el.clientWidth)+2)throw Error('Preview overflow '+kind+'/'+paper+'/'+design);
          if(kind==='kot'){
            const width=await preview.locator('body').evaluate(el=>parseFloat(getComputedStyle(el).width));
            const available=await frame.evaluate(el=>el.clientWidth);
            if(Math.abs(width-Math.min(available,parseInt(paper)*96/25.4))>2)throw Error('Incorrect KOT sample width '+width);
            if(design==='table_first'&&!body.includes('T-07'))throw Error('Missing dine-in table');
            await page.emulateMedia({media:'print'});
            try {
              const fit=await preview.locator('body').evaluate(el=>{
                const rect=el.getBoundingClientRect();
                return {width:rect.width,overflow:el.scrollWidth-el.clientWidth,
                  bars:[...el.querySelectorAll('svg[data-sample-barcode]')].every(svg=>{
                    const box=svg.getBoundingClientRect();
                    return box.width>90&&box.height>=32&&box.right<=rect.right+1&&box.left>=rect.left-1;
                  })};
              });
              if(fit.overflow>2||!fit.bars||Math.abs(fit.width-(paper==='58mm'?48:72)*96/25.4)>2)throw Error('Kitchen print bounds '+paper+' '+design+' '+JSON.stringify(fit));
            } finally { await page.emulateMedia({media:'screen'}); }
          } else {
            const total=await preview.locator('.grand-total td').first().evaluate(el=>{
              const css=getComputedStyle(el);return {size:parseFloat(css.fontSize),line:css.borderTopStyle,border:parseFloat(css.borderTopWidth)};
            });
            if(design==='inherit')original=total;
            if(['large_text','bold_total'].includes(design)&&total.size<=original.size)throw Error('Total font overridden '+design);
            if(design==='classic'&&total.line!=='double')throw Error('Classic divider overridden');
            if(design==='bold_total'&&(total.line!=='double'||total.border<=original.border))throw Error('Bold Total border overridden');
          }
          if(design==='bold_total'||design==='table_first')await saveEvidenceScreenshot(page,'b03-'+stream+'-'+kind+'-'+paper+'-'+v.width+'.png');
        }
      }
    }
    if(attempted.length)throw Error('Preview created a POST: '+attempted.join(','));
    await Promise.all([page.waitForNavigation(),page.locator('[data-discard]').click()]);
    await waitForOperationalSurface(page);await dismiss(page);
    for(const stream of ['local','pra'])for(const key of ['design','kot_design'])if(await option(stream,key).inputValue()!=='inherit')throw Error('Preview/cancel changed saved design');
    if(await page.locator('[name="rp_printer_size"]').inputValue()!==savedPaper)throw Error('Preview changed the saved paper width');
    if(await kitchen.inputValue()!==savedKitchen)throw Error('Discard changed kitchen width');
    for(const width of [savedKitchen==='58mm'?'80mm':'58mm',savedKitchen]){
      await pick('local','kot');
      await page.locator('[data-width="'+width+'"]').click();
      await save();
      const keys=[...new URLSearchParams(writes.at(-1)).keys()].filter(k=>!['_token','print_section'].includes(k));
      if(keys.join()!=='rp_kot_paper'||await kitchen.inputValue()!==width||await page.locator('[name="rp_printer_size"]').inputValue()!==savedPaper)throw Error('Kitchen roll did not save independently');
    }
    for(const value of ['compact','inherit']){
      const gallery=await pick('local','receipt');
      await gallery.locator('[value="'+value+'"]').check();
      await save();
      const changed=[...new URLSearchParams(writes.at(-1)).keys()].filter(k=>!['_token','print_section'].includes(k));
      if(changed.join()!=='receipt_options_local[design]')throw Error('Scoped Save included '+changed.join());
      if(await option('local','design').inputValue()!==value||await option('pra','design').inputValue()!=='inherit'||await option('local','kot_design').inputValue()!=='inherit')throw Error('Scoped design save failed');
    }
    const chosen={local:{design:'compact',kot_design:'quantity_first'},pra:{design:'boxed',kot_design:'order_first'}};
    for(const restore of [false,true]){
      for(const stream of ['local','pra'])for(const [key,value] of Object.entries(chosen[stream])){
        const grid=await pick(stream,key==='design'?'receipt':'kot');
        await grid.locator('[value="'+(restore?'inherit':value)+'"]').check();
      }
      await save();
      for(const stream of ['local','pra'])for(const [key,value] of Object.entries(chosen[stream])){
        if(await option(stream,key).inputValue()!==(restore?'inherit':value))throw Error('Stream save or restore failed');
      }
      if(await page.locator('[name="rp_printer_size"]').inputValue()!==savedPaper)throw Error('KOT width changed printer');
    }
    pass(t.name+'/'+v.width+': 72 inline Local/PRA receipt and KOT samples, two widths, scoped save, discard and restore');
  } finally {page.off('request',watch);}
}

export async function b03DeliveryNavigationWorkflow(originalPage,t,v,{baseUrl,waitForOperationalSurface,dismiss,saveEvidenceScreenshot,pass,loopback,login}) {
  // Route faults must reach the frame: a controlling service worker owns its
  // network fetches and bypasses Playwright page.route. Other PWA journeys keep
  // their service workers enabled and run unchanged in the original context.
  const context=await originalPage.context().browser().newContext({viewport:v,serviceWorkers:'block'});
  await context.route('**/*',route=>loopback(new URL(route.request().url()).hostname)?route.continue():route.abort('blockedbyclient'));
  const page=await context.newPage();
  try {
  await login(page,t);
  await page.goto(baseUrl+'/pos/invoice/create',{waitUntil:'domcontentloaded'});await waitForOperationalSurface(page);await dismiss(page);
  const root=page.locator('[data-tn-sale-root]');
  const financial=[];
  const watch=req=>{const path=new URL(req.url()).pathname;if(req.method()==='POST'&&(/\/pos\/invoice(?:\/|$)/.test(path)||/\/pos\/restaurant\/(?:hold|orders)/.test(path)||path==='/pos/api/print-jobs'))financial.push(path);};
  page.on('request',watch);
  try {
    await root.evaluate(el=>{const d=Alpine.$data(el);d.cart=[{cart_uid:'b03-navigation-draft',item_id:null,item_type:'manual',item_name:'Synthetic B03 draft',quantity:1,unit_price:100,special_notes:'',is_tax_exempt:true}];});
    let injected=false;
    const failure=route=>{injected=true;return route.fulfill({status:200,contentType:'text/html',body:'<html><body>Synthetic unavailable frame</body></html>'});};
    await page.route('**/pos/deliveries',failure);
    await page.locator('button[onclick="tnOpenDeliveryBoard()"]:visible').first().click();
    const board=page.locator('#tn-delivery-board');
    if(!await board.evaluate(el=>el.parentElement===document.body))throw Error('Delivery overlay did not escape the sale stacking context');
    await board.locator('#tn-delivery-board-error').waitFor({state:'visible'});
    if(!injected)throw Error('Embedded document fault was not injected');
    if(await root.evaluate(el=>Alpine.$data(el).cart[0]?.cart_uid)!=='b03-navigation-draft')throw Error('Failed frame changed parent draft');
    await page.unroute('**/pos/deliveries',failure);
    await board.locator('button[onclick="tnRetryDeliveryBoard()"]:visible').click();
    await board.frameLocator('iframe').locator('[data-tn-delivery-page]').waitFor();
    await board.locator('#tn-delivery-board-error').waitFor({state:'hidden'});
    page.once('dialog',dialog=>dialog.dismiss());
    await board.locator('[data-b03-delivery-new-sale]').click();
    if(!await board.isVisible()||await root.evaluate(el=>Alpine.$data(el).cart[0]?.cart_uid)!=='b03-navigation-draft')throw Error('Cancelled New Sale lost draft or overlay');
    page.once('dialog',dialog=>dialog.accept());
    await board.locator('[data-b03-delivery-new-sale]').click();
    await board.waitFor({state:'hidden'});
    if(await root.evaluate(el=>Alpine.$data(el).cart.length)!==0)throw Error('Confirmed New Sale did not clear draft');
    if(financial.length)throw Error('Navigation sent a financial/print write: '+financial.join(','));
    await root.locator('[x-ref="searchInput"]').waitFor({state:'visible'});
    await page.waitForFunction(()=>document.activeElement===document.querySelector('[data-tn-sale-root] [x-ref="searchInput"]'));
    await saveEvidenceScreenshot(page,'b03-delivery-new-sale-'+v.width+'.png');
    pass(t.name+'/'+v.width+': unexpected embedded document stays locally recoverable; Retry succeeds; cancel preserves draft, confirmed New Sale dismisses frame and restores focus; no sale/KOT/print POST');
  } finally {page.off('request',watch);}
  } finally {await context.close();}
}

export async function b03AutoKotWorkflow(page,t,v,{baseUrl,waitForOperationalSurface,dismiss,saveEvidenceScreenshot,pass}) {
  await page.goto(baseUrl+'/pos/invoice/create',{waitUntil:'domcontentloaded'});await waitForOperationalSurface(page);await dismiss(page);
  const root=page.locator('[data-tn-sale-root]');
  if(!await root.evaluate(el=>Alpine.$data(el).kitchenSettings.dine_in_auto_kot))throw Error('Persisted auto-KOT fixture is not ON');
  const posts=[];const watch=req=>{if(req.method()==='POST')posts.push(new URL(req.url()).pathname);};page.on('request',watch);
  const reserve='/pos/restaurant/tables/'+t.b03AutoKot.tableId+'/reserve';
  const delay=async route=>{await new Promise(resolve=>setTimeout(resolve,500));await route.continue();};
  const menu=async()=>{
    if(v.width<768&&await root.evaluate(el=>Alpine.$data(el).mobileView)==='cart'){
      await root.locator('[data-cart-menu-back]:visible').click();
      await page.waitForFunction(()=>Alpine.$data(document.querySelector('[data-tn-sale-root]')).mobileView==='menu');
    }
  };
  try {
    await root.locator('[x-ref="searchInput"]:visible').fill(t.b03AutoKot.product);
    const tile=root.locator('.prod-card').filter({has:page.getByText(t.b03AutoKot.product,{exact:true}).and(page.locator('p[x-text="item.name"]'))});
    await tile.waitFor({state:'visible'});await tile.click();
    await menu();
    await page.locator('[data-video="counter-dine-in"]:visible').click();
    await page.route('**'+reserve,delay);
    const target=page.locator('button[data-video="counter-table"]').filter({hasText:t.b03AutoKot.tableNumber});
    page.once('dialog',dialog=>dialog.dismiss());
    await target.dblclick();
    await page.waitForFunction(id=>{const d=Alpine.$data(document.querySelector('[data-tn-sale-root]'));return Number(d.selectedTable?.id)===Number(id)&&!d._tableSelectionBusy;},t.b03AutoKot.tableId);
    const state=await root.evaluate(el=>{const d=Alpine.$data(el);return{cart:d.cart.map(i=>[i.item_name,i.quantity]),recall:d.recalledOrderId,incoming:d.incomingOrderId};});
    if(state.cart.length!==1||state.cart[0][0]!==t.b03AutoKot.product||state.recall||state.incoming)throw Error('Cancelled auto-KOT lost or committed the draft');
    if(posts.filter(p=>p===reserve).length!==1||posts.some(p=>/\/restaurant\/(?:hold|orders)|\/api\/print-jobs|\/invoice(?:\/|$)/.test(p)))throw Error('Table double-click duplicated reserve or posted an order/KOT');
    await saveEvidenceScreenshot(page,'b03-table-explicit-commit-'+v.width+'.png');
    await menu();
    page.once('dialog',dialog=>dialog.accept());
    await Promise.all([page.waitForResponse(response=>new URL(response.url()).pathname==='/pos/restaurant/tables/'+t.b03AutoKot.tableId+'/release'&&response.request().method()==='POST'),page.locator('[data-nav-new-sale="action"]:visible').first().click()]);
    pass(t.name+'/'+v.width+': persisted auto-KOT ON, actual table double-click reserves once; Cancel keeps draft and posts no order/print; explicit New Sale releases reservation');
  } finally {page.off('request',watch);await page.unroute('**'+reserve,delay);}
}
