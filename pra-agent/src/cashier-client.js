'use strict';

const lan = require('./cashier-lan');
const {binding} = require('./local-core/counter-resume');
const {heartbeatAllowsCore} = require('./local-core/lifecycle');
const ttl = 12*3600000;

// The client never opens a journal. Keep the device secret and session proof
// in Main, even when the POS page is served from the sealed offline cache.
function cashierClient({storage, current, heartbeat, capture}) {
  let epoch = 0, busy = false, activePage = null;
  const slot = 'cashierLanClient';
  function clear() {
    epoch++;
    activePage = null;
    storage.save(slot,null);
  }
  function configure(code) {
    const link=lan.decode(code);
    clear();
    storage.save(slot,{link});
  }
  function recent(config,value) {
    return heartbeatAllowsCore(config,value) && value.positive===true &&
      value.at_ms<=Date.now() && Date.now()-value.at_ms<ttl;
  }
  async function validate(session,origin,record) {
    const start=epoch;
    if (!record?.key || !(record.expires>Date.now() && record.expires<=Date.now()+ttl)) return null;
    const cookies=await session.cookies.get({url:origin+'/pos/invoice/create'});
    const config=current(session,origin)?.config;
    if (!config || start!==epoch || record.client!==config.deviceUid ||
        record.scope.company_id!==String(config.companyId) || !recent(config,heartbeat() || record.heartbeat)) return null;
    const proof=binding(config,origin,cookies,Date.now(),record.sessionBinding);
    return proof && proof===record.binding ? record : null;
  }
  async function refresh(session,origin) {
    if(busy) return;
    busy=true;
    const start=epoch;
    try {
      const config=current(session,origin)?.config;
      const saved=storage.read(slot);
      if(!saved || !config || !recent(config,heartbeat())) return;
      if(saved.key) {
        if(!await validate(session,origin,saved) && start===epoch) clear();
        return;
      }
      if ((saved.pending?.link || saved.link)?.until<=Date.now()) {clear();return;}
      const pending=saved.pending || await lan.prepare(saved.link,session,origin,config);
      const cookies=await session.cookies.get({url:origin+'/pos/invoice/create'});
      const proof=binding(config,origin,cookies,Date.now(),pending.result.desktop_resume);
      if (!proof || start!==epoch || (saved.pending && saved.binding!==proof)) return;
      // Keep the short-lived envelope OS-protected before the host can
      // commit. No admission is possible with this pending record.
      storage.save(slot,{pending,binding:proof});
      const record=await lan.redeem(pending,config);
      record.binding=proof;
      record.heartbeat=heartbeat();
      if (!record.binding || start!==epoch || !await validate(session,origin,record) || start!==epoch) return;
      storage.save(slot,record);
      await capture(session,origin,origin+'/pos/invoice/create');
    } catch (_) { /* No standalone fallback or replacement journal. */ }
    finally {busy=false;}
  }
  async function dispatch(contents,origin,action,input) {
    try {
      const url=new URL(contents.getURL());
      const session=contents.session;
      if (url.origin!==origin || url.pathname!=='/pos/invoice/create' ||
          current(session,origin)?.win.webContents!==contents) return lan.blocked();
      const record=await validate(session,origin,storage.read(slot));
      if(record && contents.getURL()===url.href) return await lan.request(record,action,input);
    } catch (_) {}
    return lan.blocked();
  }
  async function cached(session,origin,page,readPage) {
    const start=epoch;
    try {
      const record=await validate(session,origin,storage.read(slot));
      if(!record || start!==epoch) return null;
      const data=page || record.page;
      const age=Date.now()-Date.parse(data?.savedAt);
      if(data?.origin!==origin || !data.hash || !data.assets || !(age>=0 && age<ttl) ||
          !['company_id','branch_id','user_id'].every(k=>record.scope[k]===data[k])) return null;
      if(page) {
        storage.save(slot,{...record,page});
        return null;
      }
      const result=await readPage(data);
      if (!result || start!==epoch) return null;
      activePage={data,expires:record.expires};
      return result;
    } catch (_) {return null;}
  }
  return {configure,clear,refresh,dispatch,cached,
    active:(session,origin)=>activePage?.expires>Date.now() && current(session,origin) ? activePage.data:null};
}
module.exports={cashierClient};
