'use strict';

const { counterAdmission, counterSummary } = require('./local-core/counter-admission');
const actions = ['order.hold', 'order.settle'];

// POS 2 has an independent authenticated window. It may use the enrolled
// counter's existing journal, never a copied lease or a second domain.
function sharedRestaurantCounter(runtime, primary, lease, grant, active) {
  const domain = runtime?.domain;
  if (!domain || !primary || !lease || !grant || runtime.store !== domain.eventStore) return null;
  const scope = lease.scope;
  const state = domain.snapshot();
  const fence = state.settings?.counter_fence;
  if (!scope || !fence?.restaurant || !grant.journal || grant.journal !== fence.journal ||
      state.counter_journal !== grant.journal || primary.user_id === scope.user_id ||
      ['company_id', 'branch_id', 'device_id'].some(k => primary[k] !== scope[k]) ||
      state.settings?.session_identity?.user_id !== primary.user_id ||
      scope.company_id !== runtime.companyId || scope.device_id !== runtime.deviceUid ||
      grant.pra_reporting_enabled !== state.settings.pra_reporting_enabled ||
      ![grant.billing_scope, 'both'].includes(state.settings.billing_scope) ||
      !['both', grant.pra_reporting_enabled ? 'pra' : 'local'].includes(grant.billing_scope) ||
      !Array.isArray(lease.allowed_actions) || !actions.every(a => lease.allowed_actions.includes(a)) ||
      runtime.store.readOnly || runtime.store.storageFull) return null;
  // Laravel issues increasing scope lease IDs. A previous grant must never
  // rotate a signed chain backwards, including after a journal restart.
  const previous = state.actors[scope.device_id + ':' + scope.user_id];
  if (!Number.isSafeInteger(lease.lease_id) || lease.lease_id < 1 || previous?.revoked_at_ms != null ||
      (previous && previous.chain.lease_id > lease.lease_id)) return null;
  const current = () => active() && runtime.domain === domain && runtime.store === domain.eventStore &&
    !runtime.store.readOnly && !runtime.store.storageFull &&
    domain.cashierGeneration() === (state.generation ?? 0);
  const settings = { counter_fence: fence, allowed_actions: actions, permission_version: lease.permission_version,
    billing_scope: grant.billing_scope, pra_reporting_enabled: grant.pra_reporting_enabled,
    session_identity: { user_id: scope.user_id, role: grant.role } };
  const satellite=typeof grant.clientDrawer==='string';
  if (satellite && (fence.open_terminals === null ? grant.clientDrawer !== '' :
      !Array.isArray(fence.open_terminals) || !fence.open_terminals.includes(grant.clientDrawer))) return null;
  const delegated = q => satellite && typeof grant.clientUid==='string' && !!grant.clientUid &&
    grant.clientUid!==primary.device_id && lease.allowed_actions.length===2 &&
    grant.role==='pos_cashier' && q?.delegate?.client===grant.clientUid && q.delegate.drawer===grant.clientDrawer &&
    q.delegate.lease_id===String(lease.lease_id) && q.delegate.user_id===scope.user_id &&
    q.delegate.primary_user===primary.user_id && q.cash_lease===String(domain.authority?.lease_id) &&
    (scope.branch_id==='0')===(q.head_office===true) && q.journal===grant.journal && q.day===fence.day;
  const own = order => order && order.held_by_user_id === scope.user_id && order.held_by_device_id === scope.device_id &&
    (!satellite || String(order.terminal_id ?? '')===grant.clientDrawer) &&
    (!order.lines?.[0]?.held_offer || order.lines.every(line=>delegated(line.held_offer)));
  function admission(request) {
    if (!current() || fence.closed || fence.requests[fence.day] || (request?.business_date && request.business_date !== fence.day)) {
      return { selected: true, ready: false };
    }
    if (satellite && request?.summary) {
      // Use the existing retained-receipt summary, with only this actor's
      // events and this drawer's kitchen jobs. Never include another till.
      const events=new Map(), outbox=new Map();
      for (const [id,event] of runtime.store.events) {
        if (!['company_id','branch_id','device_id','user_id'].every(k=>event.scope?.[k]===scope[k])) continue;
        const data=event.payload?.data;
        const doc=data?.order_snapshot || data?.sale_snapshot;
        if (!doc || String(doc.terminal_id ?? '')!==grant.clientDrawer) continue;
        events.set(id,event);
        if (runtime.store.outbox.has(id)) outbox.set(id,runtime.store.outbox.get(id));
      }
      const print_queue=Object.values(state.print_queue || {}).filter(job=>own(state.orders[job.order_id]));
      return counterSummary(scope,lease,{...state,settings,print_queue},request,{events,outbox});
    }
    return counterAdmission(scope, lease, { ...state, settings }, request);
  }
  function allowed(action) {
    return admission({ ...scope, action, pra_reporting_enabled: grant.pra_reporting_enabled }).ready;
  }
  if (!allowed('order.hold') || !allowed('order.settle')) return null;
  return {
    scope, admission,
    query(name) {
      // Only this operator's detail and shared occupancy. No staff sessions,
      // journal, other cashier orders, customer list or printer queue.
      if (!allowed('order.hold')) return null;
      if (name === 'catalog') {
        const catalog={ tables:state.catalog.tables, floors:state.catalog.floors };
        if (satellite && Array.isArray(state.catalog.delegated_offers)) {
          catalog.counter_offers=state.catalog.delegated_offers.filter(q=>delegated(q) &&
            domain.authority?.expires_at_ms>domain.now() && (scope.branch_id!=='0' || domain.authority?.head_office===true) &&
            q.valid_from_ms<=domain.now() && q.valid_before_ms>domain.now() && q.partial_allowed===true);
        }
        return catalog;
      }
      if (name === 'tables') return state.tables;
      const ids = Object.keys(state.orders).filter(id => own(state.orders[id]));
      if (name === 'orders' || name === 'revisions') return Object.fromEntries(ids.map(id => [id, state[name][id]]));
      return null;
    },
    queryReply(name, id) {
      const rows = this.query(name);
      if (!rows) return null;
      const data = id == null ? rows : Object.hasOwn(rows, String(id)) ? rows[String(id)] : null;
      const reply = { ok:true, success:true, local:true, pending:false, state:'local', data };
      // Both projections use this immutable view. Other tills' activity and
      // the global journal sequence must never be observable by a cashier.
      if (id == null && (name === 'orders' || name === 'revisions')) {
        const revisions = name === 'revisions' ? rows : this.query('revisions');
        if (!revisions) return null;
        reply.sequence = require('node:crypto').createHash('sha256').update(JSON.stringify([
          lease.lease_id, grant.clientDrawer ?? null, grant.journal,
          Object.keys(revisions).sort().map(key => [key, revisions[key]]),
        ])).digest('hex');
      }
      return reply;
    },
    execute(input) {
      if (!actions.includes(input.type) || !allowed(input.type)) throw new Error('Cashier action unavailable');
      const data = input.payload || {};
      const settle = input.type === 'order.settle';
      const doc = settle ? data.sale_snapshot : data.order_snapshot;
      const held = state.orders[input.aggregate_id];
      const terminal = String(doc?.terminal_id ?? '');
      const validDrawer = fence.open_terminals === null ? terminal === '' :
        Array.isArray(fence.open_terminals) && fence.open_terminals.includes(terminal);
      if (!doc || !validDrawer || (satellite && terminal!==grant.clientDrawer) ||
          (!settle && doc.lines?.some?.(l=>l.held_offer) && !doc.lines.every(l=>delegated(l.held_offer))) ||
          doc.business_date !== fence.day ||
          (settle && (!own(held) || String(held.terminal_id ?? '') !== terminal ||
            String(doc.payment?.terminal_id ?? '') !== terminal ||
            ['company_id', 'branch_id', 'user_id'].some(k => doc.scope?.[k] !== scope[k]) ||
            doc.pra_reporting_enabled !== grant.pra_reporting_enabled ||
            doc.counter_reporting !== grant.pra_reporting_enabled ||
            doc.payment_method !== 'cash' || doc.payment?.method !== 'cash' || doc.online_payment_confirmed)) ||
          (!settle && !['dine_in', 'takeaway'].includes(doc.order_type))) {
        throw new Error('Check the original counter and payment');
      }
      const actor = state.actors[scope.device_id + ':' + scope.user_id];
      if (actor?.chain.lease_id===lease.lease_id && actor.clientUid &&
          (actor.clientUid!==grant.clientUid || actor.clientDrawer!==grant.clientDrawer)) throw new Error('Check the original cashier pairing');
      if (actor?.chain.lease_id !== lease.lease_id || !domain.authorities.has(scope.device_id + ':' + scope.user_id)) {
        domain.registerActorSession({ scope, lease_id: lease.lease_id, token: lease.token, ...lease.chain,
          role: grant.role, owner: false, allowed_actions: actions, permissions: actions,
          ...(satellite && grant.clientUid ? {clientUid:grant.clientUid,clientDrawer:grant.clientDrawer} : {}),
          head_office:lease.head_office===true,
          allow_rotation: true, expires_at_ms: Date.parse(lease.expires_at) });
      }
      return domain.execute({ v: 1, id: input.id, type: input.type, aggregate_id: input.aggregate_id,
        expected_revision: input.expected_revision, at_ms: Date.now(), scope, payload: data });
    },
  };
}

module.exports = { sharedRestaurantCounter };
