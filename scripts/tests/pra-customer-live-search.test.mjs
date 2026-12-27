import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import {readFileSync} from 'node:fs';
const source=readFileSync(new URL('../../resources/views/pos/customers.blade.php',import.meta.url),'utf8');
const flush=()=>new Promise(resolve=>setImmediate(resolve));

function directory() {
    const start=source.indexOf('(function () {');
    const end=source.indexOf('</script>',start);
    assert(start>0 && end>start);
    const vars={baseUrl:'/pos/customers?group=gone-quiet',foundTpl:'__F__/__T__',totalTpl:'total __T__',searchingTxt:'busy',failedTxt:'failed'};
    const js=source.slice(start,end).replace(/var (foundTpl|totalTpl|searchingTxt|failedTxt|baseUrl) = .*?;/g,
        (_,k)=>'var '+k+' = '+JSON.stringify(vars[k])+';');
    const events={}, calls=[], history=[], swaps=[];
    let parsed=false,timer=null;
    const row={style:{},getAttribute:()=>'synthetic',remove(){}};
    const nodes={
        custSearchInput:{value:'',addEventListener:(name,fn)=>events[name]=fn},
        custTable:{querySelectorAll:()=>[row],insertAdjacentHTML:(_,html)=>{row.style.display='';swaps.push(html);}},
        custCountLine:{},custPager:{innerHTML:'old page 2'},
        custClearBtn:{classList:{toggle:(_,hidden)=>nodes.custClearBtn.hidden=hidden}}
    };
    vm.runInNewContext(js,{
        document:{getElementById(id){
            const at=source.indexOf('id="'+id+'"');
            assert(at>=0,id);
            return parsed || at<end ? nodes[id] : null;
        }},
        window:{location:{href:'https://fixture.invalid/pos/customers?page=2'},history:{replaceState:(_,__,url)=>history.push(url)}},
        URL,AbortController,setTimeout(fn,ms){assert.equal(ms,350);timer=fn;},clearTimeout(){timer=null;},
        // Transport can still finish decoding after cancellation.
        fetch:(url,opts)=>new Promise((resolve,reject)=>calls.push({url,opts,reject,
            reply:(html,pagination='')=>resolve({ok:true,json:async()=>({success:true,found:1,total:200,html,pagination})})}))
    });
    parsed=true;
    return {calls,history,swaps,row,...nodes,
        type(q){nodes.custSearchInput.value=q;events.input();},
        fire(){const fn=timer;timer=null;fn?.();},
        enter(){let stopped=false;events.keydown({key:'Enter',preventDefault(){stopped=true;}});assert(stopped);}
    };
}

test('literal zero, scoped pagination and clearing the search',async()=>{
    const d=directory();
    d.type('0');d.fire();
    assert.equal(d.calls[0].url.search,'?group=gone-quiet&q=0&rows=1');
    d.calls[0].reply('zero','zero page 2');await flush();
    assert.equal(d.custPager.innerHTML,'zero page 2');
    assert.equal(d.custCountLine.textContent,'1/200');
    assert.equal(d.custClearBtn.hidden,false);
    d.type('');d.fire();d.calls[1].reply('all');await flush();
    assert.equal(d.custPager.innerHTML,'');
    assert.equal(d.custClearBtn.hidden,true);
    assert.deepEqual(d.history,['/pos/customers?group=gone-quiet&q=0','/pos/customers?group=gone-quiet']);
});

test('old response during debounce cannot replace rows or navigation',async()=>{
    const d=directory();
    d.type('a');d.fire();d.type('b');d.calls[0].reply('old','old links');await flush();
    assert.deepEqual(d.swaps,[]);assert.deepEqual(d.history,[]);
    assert.equal(d.custPager.innerHTML,'');
    assert.equal(d.calls[0].opts.signal.aborted,true);
    d.fire();d.calls[1].reply('new');await flush();
    assert.deepEqual(d.swaps,['new']);
});

test('return to original term and ignore obsolete failure after success',async()=>{
    const d=directory();
    d.type('a');d.fire();d.type('b');d.type('a');d.enter();d.fire();
    assert.equal(d.calls.length,2);
    d.calls[1].reply('latest');await flush();d.calls[0].reject(Error('late'));await flush();
    assert.equal(d.custCountLine.textContent,'1/200');
    assert.deepEqual(d.swaps,['latest']);
});

test('Enter retry after current failure, no stale navigation or duplicate request',async()=>{
    const d=directory();
    d.type('foo');d.enter();d.fire();assert.equal(d.calls.length,1);
    d.calls[0].reject(Error('current'));await flush();
    assert.equal(d.custCountLine.textContent,'failed');assert.equal(d.custPager.innerHTML,'');
    d.enter();d.calls[1].reply('ok');await flush();assert.deepEqual(d.swaps,['ok']);
});

test('same trimmed query keeps server matches visible',async()=>{
    const d=directory();
    d.type('123');d.fire();d.calls[0].reply('server match');await flush();
    d.type('123 ');d.fire();
    assert.equal(d.calls.length,1);assert.equal(d.row.style.display,'');
});
