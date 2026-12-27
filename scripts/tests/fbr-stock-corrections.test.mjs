import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';

const blade = readFileSync(new URL('../../resources/views/fbr-pos/stock.blade.php', import.meta.url),'utf8');
function fixture() {
    const start = blade.indexOf('corrPage: 1,');
    const end = blade.indexOf('pickFirst()', start);
    assert.ok(start > 0 && end > start);
    const calls = [], queue = [];
    const fetch = async url => {
        calls.push(new URLSearchParams(url.split('?')[1]));
        return queue.shift();
    };
    const state = vm.runInNewContext('({' + blade.slice(start,end) + '})',{fetch, URLSearchParams});
    Object.assign(state,{corrections:[{id:101}],corrHasMore:true});
    return {state,calls,queue};
}
const ok = (page,id,has_more=false) => ({ok:true,json:async()=>({page,corrections:[{id}],has_more})});

test('failed new search cannot append page two to earlier corrections', async()=>{
    const {state:s,calls,queue} = fixture();
    s.corrQ=' 0 '; s.corrDate='2025-01-02';
    queue.push({ok:false,status:422},ok(1,202));
    await s.fetchCorrections(true);
    await s.fetchCorrections(false);
    assert.equal(calls.length,1);
    assert.equal(s.corrections.length,0);
    assert.equal(s.corrFailed,true);
    assert.match(blade,/@click="fetchCorrections\(corrPage === 0\)"/);
    await s.fetchCorrections(s.corrPage===0);
    assert.deepEqual(calls.map(q=>q.toString()),Array(2).fill('q=0&page=1&date=2025-01-02'));
    assert.deepEqual(s.corrections,[{id:202}]);
    assert.equal(s.corrFailed,false);
});

test('failed append preserves valid rows and retries the same page',async()=>{
    const {state:s,calls,queue}=fixture();
    queue.push({ok:true,json:async()=>{throw Error('offline')}},ok(2,102));
    await s.fetchCorrections(false);
    assert.equal(s.corrFailed,true);
    assert.equal(s.corrPage,1);
    assert.deepEqual(s.corrections,[{id:101}]);
    await s.fetchCorrections(s.corrPage===0);
    assert.deepEqual(calls.map(q=>q.get('page')),['2','2']);
    assert.deepEqual(s.corrections,[{id:101},{id:102}]);
});

test('typing blocks old pagination, clearing wins over a delayed failure',async()=>{
    const {state:s,calls,queue}=fixture();
    s.corrQ='new';
    await s.fetchCorrections(false);
    assert.equal(calls.length,0);
    let release;
    queue.push(new Promise(resolve=>{release=resolve}),ok(1,303));
    const pending=s.fetchCorrections(true);
    s.corrQ='';
    await s.fetchCorrections(true);
    release({ok:false}); await pending;
    assert.equal(s.corrFailed,false);
    assert.equal(s.corrLoading,false);
    assert.deepEqual(s.corrections,[{id:303}]);
});

test('never append a mismatched page',async()=>{
    const {state:s,queue}=fixture();
    queue.push(ok(1,101));
    await s.fetchCorrections(false);
    assert.deepEqual(s.corrections,[{id:101}]);
    assert.equal(s.corrFailed,true);
});
