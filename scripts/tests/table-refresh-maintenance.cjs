// No network, submissions or browser state. Exercise the board's actual refresh binding.
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');
const board = fs.readFileSync(path.join(__dirname, '../../resources/views/pos/restaurant/tables.blade.php'), 'utf8');
const [banner, , actions] = [...board.matchAll(/<script>([\s\S]*?)<\/script>/g)].map(m => m[1]);
const maintenance = [503, {success:false, error:'deploy_maintenance'}];
const valid = [200, [{id:7,status:'available'}]];
async function check(replies, count, success, message) {
    const calls = [], waits = [], el = {}, link = {
        href:'fictional', removeAttribute(k){delete this[k]}, setAttribute(k,v){this[k]=v}
    };
    let reloads = 0;
    const ctx = vm.createContext({
        window:{addEventListener(){}}, navigator:{onLine:true}, AbortController,
        document:{getElementById:id=>id==='tn-table-status'?el:null, querySelectorAll:s=>s==='[data-table-selection]'?[link]:[]},
        location:{reload(){reloads++}},
        setTimeout(fn, ms){if(ms===4000){waits.push(ms);fn()}},clearTimeout(){},clearInterval(){},setInterval(){},
        async fetch(url, opts) {
            const reply = replies[calls.length];
            calls.push([url,opts?.method,opts?.headers?.Accept]);
            if (!reply) throw Error('transport');
            const [status,body,type='application/json',redirected=false]=reply;
            return {status,ok:status===200,redirected,headers:{get:()=>type},json:async()=>body};
        }
    });
    vm.runInContext((banner + '\n' + actions).replace('{{ $tvSnapshotMs }}','1'),ctx);
    const ui=ctx.tableView();
    await Promise.all([ui.refreshStatus(),ui.refreshStatus()]);
    assert.equal(reloads,Number(success),'reload only on fresh table JSON');
    assert.equal(calls.length,count,'bounded, single-flight GET');
    for(const call of calls) assert.deepEqual(call,['{{ route("pos.restaurant.table-status") }}','GET','application/json']);
    assert.equal(waits.length,count-1);
    assert.equal(link.href,undefined);
    if(message) assert.match(el.textContent,message);
}
(async()=>{
    await check([[200,'Updating','text/html']],1,false,/Refresh/);
    await check([maintenance,valid],2,true);
    await check([maintenance,maintenance,[200,[]]],3,true);
    await check([maintenance,maintenance,maintenance],3,false,/still in progress/);
    await check([valid],1,true);
    for (const status of [401,403,419]) await check([maintenance,[status,{}]],2,false,/access/);
    await check([[200,[],'text/html',true]],1,false,/access/);
    for (const bad of [null,[200,{}],[200,[{}]],[503,{}],[500,{}]]) await check([bad],1,false,/Refresh/);
    assert.equal((board.match(/<a data-table-selection/g)||[]).length,2);
    assert.match(board,/@click="refreshStatus\(\)"/);
    console.log('PASS: 14 standalone board refresh scenarios');
})().catch(e=>{console.error(e);process.exitCode=1});
