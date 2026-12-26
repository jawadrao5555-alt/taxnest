'use strict';

const {isDeepStrictEqual: same} = require('node:util');
const {offerBlocks, tradingWindowOpen} = require('./counter-admission');

function check(ok) {
    if (!ok) throw Object.assign(new Error('Check the original counter, allocated offer and kitchen tickets.'), {code:'held_offer_conflict'});
}

// Both entry points spend the same grant. The durable original plus edits
// survives a snapshot replacing the working order with its cloud projection.
function reservations(events) {
    const byOrder = new Map();
    for (const event of events) {
        const data = event.payload.data;
        const line = data?.order_snapshot?.lines?.[0];
        const key = event.aggregate_id;
        if (event.type === 'order.held' && line?.held_offer) {
            byOrder.set(key, data.order_snapshot.lines.map(row=>({
                id:row.line_id, lot:row.held_offer.lot, units:row.quantity, release:0
            })));
        }
        const entries = byOrder.get(key);
        if (!entries || event.payload.command_type !== 'order.line.correct') continue;
        if (data.kitchen_received === true) {
            for (const row of entries) row.units -= row.release;
            continue;
        }
        const source = entries.find(row=>row.id===data.repeat_line_id);
        check(source);
        if (data.replacement_line) {
            source.release = source.units;
            entries.push({lot:data.replacement_line.held_offer.lot, units:data.replacement_line.quantity, release:0});
        } else source.release = data.reduce_by;
    }
    const used = {};
    for (const entries of byOrder.values()) for (const row of entries) if (row.units) used[row.lot] = (used[row.lot] || 0) + row.units;
    return used;
}

// A paired cashier holds and settles only. The primary remains the sole
// printer, including evidence recovery after an uncertain transport.
function authorized(domain,s,scope,day,order,action,doc) {
    const lines=order?.lines || doc?.lines || [];
    const delegated=lines.some(l=>l.held_offer?.delegate);
    const primary=domain.authority?.scope;
    if (!delegated) {
        check(scope.user_id===primary?.user_id);
        return primaryAuthority(domain,s,scope,day,order);
    }
    check(primary && ['hold','settle','print'].includes(action));
    primaryAuthority(domain,s,primary,day);
    const printing=action==='print';
    const operator=printing ? order.held_by_user_id : scope.user_id;
    const actor=s.actors[primary.device_id+':'+operator];
    const primaryLease=domain._lease(primary);
    check(primaryLease.expires_at_ms>domain.now() && operator!==primary.user_id &&
        actor?.role==='pos_cashier' && !!actor.clientUid && actor.clientUid!==primary.device_id && typeof actor.clientDrawer==='string' &&
        scope.device_id===primary.device_id && (!printing || scope.user_id===primary.user_id) &&
        (!order || (order.status==='open' && !order.claimed_by && !order.reconciliation_required &&
            order.held_by_user_id===operator && order.held_by_device_id===primary.device_id &&
            String(order.terminal_id??'')===actor.clientDrawer && !domain.holdRejected(order.id))));
    if (!printing) {
        const authority=domain._lease(scope);
        const drawers=s.settings.counter_fence.open_terminals;
        check(authority.expires_at_ms>domain.now() && authority.lease_id===actor.chain.lease_id &&
            authority.clientUid===actor.clientUid && authority.clientDrawer===actor.clientDrawer &&
            (scope.branch_id!=='0' || authority.head_office===true) &&
            (drawers===null ? actor.clientDrawer==='' : drawers?.includes(actor.clientDrawer)) &&
            String(doc?.terminal_id??'')===actor.clientDrawer &&
            (action!=='settle' || String(doc.payment?.terminal_id??'')===actor.clientDrawer));
        for (const type of ['order.hold','order.settle']) domain._authorize({scope,type});
    }
    for (const line of lines) {
        const q=line.held_offer, d=q?.delegate;
        check(d?.client===actor.clientUid && d.drawer===actor.clientDrawer &&
            d.user_id===operator && d.primary_user===primary.user_id &&
            d.lease_id===String(actor.chain.lease_id) && q.cash_lease===String(primaryLease.lease_id) &&
            q.journal===s.counter_journal && q.day===day && (q.head_office===true)===(scope.branch_id==='0'));
    }
}

function primaryAuthority(domain,s,scope,day,order) {
    const f = s.settings.counter_fence;
    const office=scope.branch_id==='0' && domain._lease(scope).head_office===true;
    check((office || /^[1-9]\d*$/.test(scope.branch_id)) && f?.restaurant && f.journal === s.counter_journal &&
        day === f.day && !f.closed && !f.requests[day] && tradingWindowOpen(f,domain.now()) &&
        ['pos_admin','company_admin','pos_manager'].includes(s.settings.session_identity?.role) &&
        s.settings.session_identity.user_id === scope.user_id && domain.authority?.scope?.device_id === scope.device_id &&
        (!order || (order.status==='open' && !order.claimed_by && !order.reconciliation_required &&
            order.held_by_user_id===scope.user_id && order.held_by_device_id===scope.device_id &&
            order.lines?.length && order.lines.every(l=>l.held_offer?.cash_lease===String(domain._lease(scope).lease_id)) && !domain.holdRejected(order.id))));
    for (const type of ['order.hold','order.line.correct','order.settle','print.complete']) {
        check(s.settings.allowed_actions?.includes(type));
        domain._authorize({scope,type});
    }
}

function totals(q,qty,mixed=false) {
    const regular=mixed && q.id===0 && q.version==='regular-v1' && q.percent===0;
    const price = Math.round(Number(q.unit_price)*100);
    const gross = price*qty;
    const pct = Math.round(Number(q.percent)*100);
    const basis = q.cash_tax?.basis ?? 0;
    const inclusive = q.stock_mode !== 'exclusive';
    check(Number.isSafeInteger(qty) && qty>=1 && qty<=200 && price>0 && (regular || (pct>0 && (!mixed || Number.isSafeInteger(q.id) && q.id>0))) && pct<10000 &&
        Number.isSafeInteger(gross*10000) && Number.isSafeInteger(basis) && basis>=0 &&
        Number.isSafeInteger(gross*basis) && ['exclusive','inclusive','inclusive_card_save'].includes(q.stock_mode));
    const discount = Math.round(gross*pct/10000);
    const net = gross-discount;
    check(net>0 && net%100===0 && (regular || discount>0));
    const tax = inclusive ? Math.round(net*basis/(10000+basis)) : 100*Math.round(net*basis/1000000);
    return {subtotal_cents:gross,discount_cents:discount,tax_cents:tax,tax_inclusive:inclusive,total_cents:net+(inclusive?0:tax)};
}

// Like the immediate-sale path, round tax once on taxable net only.
function basketTotals(lines) {
    check(lines.length>0 && lines.length<=200);
    const mixed=lines.length>1;
    // Keep room for the complete immutable cash command under the 12 KiB
    // protocol cap. consumed is local projection state, never a sale field.
    if (mixed) check(Buffer.byteLength(JSON.stringify(lines.map(({consumed,...line})=>line)))<=6144);
    const products=new Set(), lots=new Set();
    const mode=lines[0].held_offer?.stock_mode;
    const inclusive=mode!=='exclusive';
    let gross=0, discount=0, taxable=0, basis;
    for (const line of lines) {
        const q=line.held_offer;
        check(q);
        const amount=totals(q,line.quantity,mixed);
        const product=String(q.product_id);
        check(!products.has(product) && !lots.has(q.lot) && q.stock_mode===mode);
        products.add(product);
        lots.add(q.lot);
        gross+=amount.subtotal_cents;
        discount+=amount.discount_cents;
        if (q.cash_tax) {
            basis ??= q.cash_tax.basis;
            check(q.cash_tax.basis===basis && basis>0 && basis<=10000 && q.cash_tax.mode===mode);
            taxable+=amount.subtotal_cents-amount.discount_cents;
        }
    }
    check(discount>0 && Number.isSafeInteger(gross) && Number.isSafeInteger(taxable*(basis??0)));
    const tax=!taxable ? 0 : inclusive ? Math.round(taxable*basis/(10000+basis)) : 100*Math.round(taxable*basis/1000000);
    const total=gross-discount+(inclusive?0:tax);
    check(Number.isSafeInteger(total));
    return {subtotal_cents:gross,discount_cents:discount,tax_cents:tax,tax_inclusive:inclusive,total_cents:total};
}

function eligible(domain,s,scope,q,qty,existing=false,mixed=false) {
    const now=domain.now();
    const delegated=!!q?.delegate;
    const owner=domain.authority.scope;
    const offers=delegated?s.catalog.delegated_offers:s.catalog.counter_offers;
    check(delegated===(scope.user_id!==owner.user_id));
    check(q && (scope.branch_id==='0')===(q.head_office===true) && q.partial_allowed===true &&
        (mixed ? q.basket_rule==='allocated-mix-v1' && /^[a-f0-9]{64}$/.test(q.basket_proof)
            : q.held_rule==='allocated-v1' && /^[a-f0-9]{64}$/.test(q.held_proof)) &&
        Number.isSafeInteger(q.lot) && q.lot>0 && Number.isSafeInteger(q.units) && q.units>=qty &&
        /^[a-f0-9]{64}$/.test(q.cash_proof) &&
        q.cash_lease===String(domain._lease(owner).lease_id) && q.journal===s.counter_journal &&
        q.day===s.settings.counter_fence.day && Number.isSafeInteger(q.valid_from_ms) && q.valid_from_ms<=now &&
        Number.isSafeInteger(q.valid_before_ms) && now<q.valid_before_ms && q.product_name &&
        offers?.some(row=>same(row,q)) &&
        !offerBlocks(s.catalog.offer_starts,now).includes(String(q.product_id)));
    const product=Object.values(s.catalog.products).find(row=>String(row.id)===String(q.product_id));
    check(product && !product.deleted_at && ![0,'0',false].includes(product.is_active) &&
        ![0,'0',false].includes(product.active) && Number(product.price)===Number(q.unit_price));
    let used = reservations(s.events)[q.lot] || 0;
    for (const event of domain.eventStore.events.values()) {
        const sale=event.payload.sale;
        if (Array.isArray(sale?.counter_offer)) sale.counter_offer.forEach((row,i)=>{
            if (row.lot===q.lot) used+=sale.items[i].quantity;
        });
    }
    check(Number.isSafeInteger(used) && used+(existing?0:qty)<=q.units);
    return totals(q,qty,mixed);
}

function validate(domain,s,scope,line,mixed,existing=false) {
    const q=line.held_offer;
    const t=eligible(domain,s,scope,q,line.quantity,existing,mixed);
    const tax=line.tax_snapshot;
    check(line.item_type==='product' && String(line.product_id)===String(q.product_id) &&
        Number.isSafeInteger(line.unit_price_cents) && line.unit_price_cents*line.quantity===t.subtotal_cents &&
        !tax?.third_schedule && line.has_recipe===!!q.recipe?.length && String(line.item_id)===String(q.product_id) && line.name===q.product_name &&
        (!line.item_name || line.item_name===line.name) && !line.skip_kitchen && !line.item_discount?.amount_cents &&
        !line.item_discount?.value && !line.item_discount_value && same(line.deal_snapshot,[]) &&
        same(line.direct_consumption_snapshot,[]) && same(line.recipe_snapshot,q.recipe || []) &&
        tax?.exempt===!q.cash_tax && tax.inclusive===t.tax_inclusive &&
        tax.rate_basis_points===(q.cash_tax?.basis ?? 0) &&
        (tax.menu_rate_basis_points??null)===(q.stock_mode==='inclusive_card_save'?q.cash_tax?.basis??null:null) &&
        (line.line_subtotal_cents==null || line.line_subtotal_cents===t.subtotal_cents) &&
        (line.net_line_cents==null || line.net_line_cents===t.subtotal_cents-t.discount_cents));
    return t;
}

function validateBasket(domain,s,scope,lines,existing=false) {
    for (const line of lines) validate(domain,s,scope,line,lines.length>1,existing);
    return basketTotals(lines);
}

function settlement(s,o,sale) {
    const t=o.totals;
    check(sale?.payment?.method==='cash' && sale.payment_method==='cash' &&
        sale.order_type==='takeaway' && sale.counter_reporting===!!s.settings.pra_reporting_enabled &&
        !sale.online_payment_confirmed && !sale.table_id && !sale.provisional && !sale.customer_credit &&
        !sale.staff_discount && !sale.staff_discount_request_id && !sale.incoming_order_id && !sale.recalled_order_id &&
        sale.discount_type==='amount' && sale.discount_value===t.discount_cents/100 &&
        Number.isFinite(sale.cash_received) && sale.cash_received>=t.total_cents/100 &&
        sale.payment.cash_received_cents===Math.round(sale.cash_received*100) &&
        sale.totals?.subtotal===t.subtotal_cents/100 && sale.totals.discount_amount===t.discount_cents/100 &&
        sale.totals.tax_amount===t.tax_cents/100 && sale.totals.total_amount===t.total_cents/100 &&
        Array.isArray(sale.items) && sale.items.length===o.lines.length);
    for (const [i,original] of o.lines.entries()) {
        const line=sale.items[i], q=original.held_offer;
        check(same(line?.held_offer,q) && line.type==='product' && line.item_type==='product' &&
        !line._manual && !line.item_discount_value && line.has_recipe===!!q.recipe?.length &&
        line.is_tax_exempt===!q.cash_tax && String(line.item_id)===String(q.product_id) &&
        line.name===q.product_name && line.unit_price===Number(q.unit_price) && line.line_total===original.unit_price_cents*original.quantity/100);
    }
}

function edit(domain,s,c,o,confirmedKot,hash) {
    const p=c.payload;
    const prior=s.print_queue[o.kot_job_id];
    authorized(domain,s,c.scope,p.business_date,o);
    check(confirmedKot(o.kot_job_id));
    if (p.kitchen_received===true) {
        check(c.expected_revision===2 && o.stop_ticket && o.stop_ticket===p.stop_ticket &&
            p.replacement_ticket===o.replacement_ticket && !o.offer_received &&
            Object.keys(p).every(k=>['business_date','kitchen_received','stop_ticket','replacement_ticket'].includes(k)) &&
            confirmedKot(o.correction_job_id) && (!o.replacement_ticket || confirmedKot('kot:'+o.replacement_ticket)));
        o.offer_received=true;
        return o;
    }
    const index=o.lines.findIndex(l=>l.line_id===p.repeat_line_id);
    check(index>=0);
    const line=o.lines[index];
    const mixed=o.lines.length>1;
    const replacing=!!p.replacement_line;
    check(c.expected_revision===1 && !o.stop_ticket && p.repeat_line_id===line.line_id &&
        p.confirmed_unprepared===true && Object.keys(p).every(k=>['business_date','confirmed_unprepared',
            'repeat_line_id', replacing?'replacement_line':'reduce_by'].includes(k)));
    validateBasket(domain,s,c.scope,o.lines,true);
    const next=replacing?structuredClone(p.replacement_line):structuredClone(line);
    const stop='extra-'+hash;
    const swap='swap-'+hash;
    const note=row=>row.special_notes || row.notes || '';
    const qty=replacing?line.quantity:p.reduce_by;
    if (replacing) {
        check(next.quantity===line.quantity && String(next.product_id)!==String(line.product_id) &&
            next.held_offer?.lot!==line.held_offer.lot && note(next)===note(line));
        check(!o.lines.some(l=>l.line_id===swap || l.line_id===stop));
        validate(domain,s,c.scope,next,mixed);
        next.line_id=next.line_uid=swap;
        o.replacement_ticket=swap;
    } else {
        check(Number.isSafeInteger(qty) && qty>0 && qty<line.quantity);
        next.quantity-=qty;
    }
    const t=totals(next.held_offer,next.quantity,mixed);
    o.lines[index]=next;
    if ('line_subtotal_cents' in next) next.line_subtotal_cents=t.subtotal_cents;
    if ('net_line_cents' in next) next.net_line_cents=t.subtotal_cents-t.discount_cents;
    Object.assign(o.totals,basketTotals(o.lines));
    if ('gross_subtotal_cents' in o.totals) o.totals.gross_subtotal_cents=o.totals.subtotal_cents;
    next.consumed=true;
    o.stop_ticket=stop;
    o.correction_job_id='kot:'+stop;
    const enqueue=(ticket,label,item,count)=>{
        check(!s.print_queue['kot:'+ticket]);
        const document={...structuredClone(prior.document),order_id:ticket,
            order_label:label+' / '+(prior.document.order_label || o.id),
            lines:[{line_id:ticket,name:item.name,quantity:count,special_notes:note(item)}]};
        s.print_queue['kot:'+ticket]={status:'queued',kind:'kot',local_only:true,order_id:ticket,
            parent_order_id:o.id,parent_revision:2,correction:true,kot_paper:prior.kot_paper,
            document,attempts:0,queued_at_ms:c.at_ms,last_error:null,next_attempt_at_ms:0};
    };
    enqueue(stop,'STOP - CANCEL '+qty+' OF '+line.quantity,line,qty);
    if (replacing) enqueue(swap,'REPLACEMENT - MAKE '+qty,next,qty);
    return o;
}

module.exports={basketTotals,validateBasket,settlement,totals,check,authorized,eligible,validate,edit,reservations};
