import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import {readFileSync} from 'node:fs';
const code = readFileSync(new URL('../../public/js/hotel-desk.js', import.meta.url), 'utf8');
function setup(fetch) {
    const context = {window:{}, fetch, URLSearchParams, setTimeout, clearTimeout};
    vm.runInNewContext(code, context);
    return context.window;
}
const config = {url:'/quote', availabilityUrl:'/available', room:'1', arrival:'2026-09-27', departure:'2026-09-28', rate:4500, discountType:'amount', discountValue:500, method:'cash', failure:'Failed', unavailable:'Unavailable', dirtyMessage:'Dirty', walkIn:true};
const response = data => ({ok:true,json:async()=>data});
const availableRooms = {rooms:[{id:'1',rate:4500,label:'Room 1'}]};
const withAvailability = quote => (url, options) => String(url).startsWith('/available?')
    ? Promise.resolve(response(availableRooms)) : quote(url, options);
const tick = () => new Promise(resolve => setImmediate(resolve));

function guestInputs() {
    const form = setup(() => assert.fail('Unexpected request')).hotelBookingForm({
        customers: {9: {name: 'Saved', phone: 'saved-phone'}, 10: {name: 'No phone', phone: null}},
        recentGuests: {7: {name: 'Recent', phone: 'recent-phone', cnic: 'synthetic-id'}, 8: {name: 'Other'}}
    });
    const refs = form.$refs = Object.fromEntries(['guest','phone','cnic','recentGuest','guestCustomer','payer'].map(key => [key, {value: ''}]));
    refs.payer.value = '42';
    const select = (key, handler) => value => {
        refs[key].value = value;
        form[handler]({target: refs[key]});
        assert.equal(refs.payer.value, '42');
    };
    return {refs, recent: select('recentGuest', 'selectRecentGuest'), saved: select('guestCustomer', 'selectGuest')};
}

test('selecting a saved customer removes the previous recent guest identity', () => {
    const {refs, recent, saved} = guestInputs();
    recent('7');
    assert.equal(refs.cnic.value, 'synthetic-id');
    saved('9');
    assert.deepEqual([refs.guest.value, refs.phone.value, refs.cnic.value, refs.recentGuest.value, refs.guestCustomer.value],
        ['Saved', 'saved-phone', '', '', '9']);
});
test('selecting a recent guest cannot submit an earlier customer ID', () => {
    const {refs, recent, saved} = guestInputs();
    saved('9');
    recent('7');
    assert.deepEqual([refs.guestCustomer.value, refs.guest.value, refs.phone.value, refs.cnic.value],
        ['', 'Recent', 'recent-phone', 'synthetic-id']);
    recent('8');
    assert.deepEqual([refs.phone.value, refs.cnic.value], ['', '']);
});
test('switching customers clears manually entered identity but placeholders leave edits alone', () => {
    const {refs, saved, recent} = guestInputs();
    saved('9');
    refs.cnic.value = 'manual';
    recent('');
    assert.equal(refs.cnic.value, 'manual');
    saved('10');
    assert.deepEqual([refs.cnic.value, refs.phone.value], ['', '']);
    refs.cnic.value = 'edited';
    saved('');
    assert.equal(refs.cnic.value, 'edited');
});
test('the shared booking form binds distinct guest selectors and an independent payer', () => {
    const blade = readFileSync(new URL('../../resources/views/pos/hotel/_stay-form.blade.php', import.meta.url), 'utf8');
    assert.match(blade, /<select x-ref="recentGuest" @change="selectRecentGuest\(\$event\)"/);
    assert.match(blade, /<select x-ref="guestCustomer" @change="selectGuest\(\$event\)" name="guest_customer_id"/);
    assert.ok(blade.includes('x-ref="cnic" name="guest_cnic"'));
    assert.ok(blade.includes('<select name="payer_customer_id"'));
});

test('old quote response cannot replace a newer rate response', async () => {
    const pending = [];
    const form = setup(withAvailability(() => new Promise(resolve => pending.push(resolve)))).hotelBookingForm(config);
    const first = form.refresh(); await tick(); form.rate = 4000; const second = form.refresh(); await tick();
    pending[1]({ok:true,json:async()=>({total:3500,available:true,dirty:false})}); await second;
    pending[0]({ok:true,json:async()=>({total:4000,available:true,dirty:false})}); await first;
    assert.equal(form.quote.total,3500); assert.equal(form.busy,false);
});
test('unavailable and dirty rooms show actionable validation', async () => {
    const form = setup(withAvailability(async()=>response({available:false,dirty:false}))).hotelBookingForm(config);
    await form.refresh(); assert.equal(form.error,'Unavailable');
    const dirty = setup(withAvailability(async()=>response({available:true,dirty:true}))).hotelBookingForm(config);
    await dirty.refresh(); assert.equal(dirty.error,'Dirty');
});
test('late availability response cannot restore a room cleared by newer dates', async () => {
    const pending = [];
    const form = setup(url => new Promise(resolve => pending.push({url:String(url),resolve}))).hotelBookingForm(config);
    const first = form.refresh();
    form.arrival = '2026-10-10'; form.departure = '2026-10-11';
    const second = form.refresh();
    pending[1].resolve(response({rooms:[{id:'2',rate:5000,label:'Room 2'}]})); await second;
    pending[0].resolve(response(availableRooms)); await first;
    assert.equal(form.room,''); assert.equal(form.rate,''); assert.equal(form.quote,null);
    assert.equal(form.options[0].id,'2'); assert.equal(form.error,'Unavailable'); assert.equal(form.busy,false);
    assert.match(pending[1].url,/check_in_date=2026-10-10/);
    assert.equal(pending.length,2,'unavailable selection must not request a quote');
});
test('failed checkout quote blocks stale payment submission', async () => {
    const form = setup(async()=>({ok:false,json:async()=>({message:'Rate changed'})})).hotelCheckoutForm({url:'/checkout',method:'card',quote:{balance:100},amount:100});
    await form.refresh(); assert.equal(form.error,'Rate changed'); assert.equal(form.busy,false);
});
test('cash to card replaces amount with server balance', async () => {
    const form = setup(async()=>({ok:true,json:async()=>({balance:9555})})).hotelCheckoutForm({url:'/checkout',method:'card',amount:10556});
    await form.refresh(); assert.equal(form.amount,9555);
});
