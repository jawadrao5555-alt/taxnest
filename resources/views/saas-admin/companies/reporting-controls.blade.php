@php
    $items = [];
    $delegated = session()->has('impersonation');
    $reviewUrl = route('saas.admin.companies.ims-fee-review', $company->id);
    foreach (['pra' => 'PRA Reporting', 'ims' => 'FBR Reporting'] as $key => $label) {
        $report = \App\Services\PosReportingPreference::state($company, $key);
        $known = $key === 'pra' ? $company->pra_reporting_enabled !== null : $report['environment'] !== '';
        $on = $known ? $report['enabled'] : null;
        $reason = $report['reason'] ?? ($known ? null : 'Reporting state unavailable.');
        $url = route('saas.admin.companies.reporting', [$company->id, $key]);
        $fields = ['revision' => $report['revision'], 'enabled' => $on ? 0 : 1];
        $effect = $key === 'pra'
            ? 'Change the company default for new sales. Explicit cashier overrides remain in force.'
            : 'Change IMS reporting on the saved '.ucfirst($report['environment']).' connection. Unclaimed sales pause while Off. In-flight work can still complete.';
        $items[$key] = compact('label', 'on', 'reason', 'url', 'fields', 'effect');
    }
    $fee = \Illuminate\Support\Facades\Schema::hasTable('pos_ims_profiles')
        ? \App\Services\PosImsFeePreference::describe($company) : [];
    $grant = $fee['activation'] ?? null;
    $finding = $fee['finding'] ?? null;
    $reason = null;
    $on = null;
    $url = null;
    $fields = [];
    $effect = '';
    if (!($fee['activationAvailable'] ?? false) || config('pra_di_sandbox.reviewed_online_fee') === true) {
        $reason = 'Individual fee preference unavailable.';
    } elseif ($grant && (!$finding || $finding['applicable'] || $finding['fact_id'] !== (int) $grant->fact_id
        || $fee['scope'] !== $grant->scope_hash)) {
        $reason = 'Saved Off is inactive. Review the previous registration.';
        $on = ($finding['applicable'] ?? false) ? true : null;
    } elseif (!$finding) {
        $reason = 'Fee eligibility has not been verified.';
    } elseif ($finding['applicable']) {
        $on = true;
        $reason = 'The verified registration requires the fee.';
    } else {
        $on = !$grant;
        $pos = $grant?->production_pos_id ?? $fee['posId'];
        $url = route('saas.admin.companies.ims-fee-review.activation', [
            $company->id, $grant?->branch_id ?? $fee['outlet']['key'], $grant?->fact_id ?? $finding['fact_id'],
        ]);
        $fields = ['from_details' => 1, 'production_pos_id' => $pos,
            'expected_scope_hash' => $grant?->scope_hash ?? $fee['scope'], 'action' => $on ? 'activate' : 'stop'];
        $effect = ($on ? 'Activate reviewed Rs 0' : 'Restore standard fee policy').' for '.$fee['outlet']['label']
            .' · Production POS '.$pos.'. Only eligible new cloud retail bills are affected. Offline, Local Core and existing bills stay unchanged.';
    }
    $items['fee'] = ['label' => 'IMS Fee Rs. 1'] + compact('on', 'reason', 'url', 'fields', 'effect');
@endphp
<style>
.tn-fiscal{display:flex;flex-wrap:wrap;align-items:center;max-width:100%;gap:4px 12px;font-size:13px;font-weight:600}
.tn-fiscal .tn-setting{display:flex;align-items:center;gap:7px;white-space:nowrap;min-height:36px}
.tn-fiscal .tn-setting+.tn-setting{border-left:1px solid #64748b;padding-left:12px}
.tn-fiscal button.tn-toggle{display:inline-flex;align-items:center;justify-content:space-between;gap:5px;border-radius:99px;border:1px solid #94a3b8;background:#334155;color:white;padding:4px 7px;min-width:61px;font:bold 12px/1.35 system-ui;cursor:pointer}
.tn-fiscal .tn-toggle::before{content:'';background:currentColor;width:15px;height:15px;border-radius:50%}
.tn-fiscal button[aria-checked=true]{background:#047857;border-color:#34d399;flex-direction:row-reverse}
.tn-fiscal button.tn-toggle:disabled{cursor:not-allowed;border-style:dashed}
.tn-fiscal button[data-state=unknown]{background:#713f12;color:#fef3c7}
.tn-fiscal button[data-state=unknown]::before{display:none}
.tn-fiscal .tn-help{width:26px;height:26px;border:1px solid currentColor;border-radius:50%;cursor:pointer}
.tn-fiscal :focus-visible{outline:3px solid #38bdf8;outline-offset:3px}
.tn-fiscal dialog{margin:auto;max-width:min(26rem,90vw);white-space:normal;overflow-wrap:anywhere;background:#fff;color:#0f172a;padding:20px;border-radius:12px}
.tn-fiscal dialog::backdrop{background:rgba(15,23,42,.65)}
.tn-fiscal dialog p{margin:12px 0;font-weight:400}
.tn-fiscal dialog button,.tn-fiscal dialog a{padding:8px 12px;border:1px solid #64748b;border-radius:6px}
.tn-fiscal dialog button[type=submit]{background:#065f46;color:white}
@media(max-width:760px){.tn-fiscal .tn-setting+.tn-setting{border:0;padding:0}}
</style>
<div class="tn-fiscal" role="group" aria-label="Company reporting and fee preferences">
    @foreach($items as $key => $item)
        @php
            $reason = $delegated ? 'Sign in directly to change preferences.' : $item['reason'];
            $state = $item['on'] === null ? 'Unknown' : ($item['on'] ? 'On' : 'Off');
            $target = $item['on'] ? 'Off' : 'On';
        @endphp
        <div class="tn-setting" data-setting="{{ $key }}">
            <span>{{ $item['label'] }}</span>
            <button type="button" class="tn-toggle" data-state="{{ strtolower($state) }}"
                aria-label="{{ $item['label'] }}{{ $state === 'Unknown' ? ' · Unknown' : '' }}"
                @if($item['on'] !== null) role="switch" aria-checked="{{ $item['on'] ? 'true' : 'false' }}" @endif
                @disabled($reason !== null)>{{ $state }}</button>
            @if($reason)
                <button type="button" class="tn-help" aria-label="{{ $item['label'] }} details" aria-haspopup="dialog">?</button>
            @endif
            <dialog aria-labelledby="tn-title-{{ $key }}">
                <h2 id="tn-title-{{ $key }}">{{ $item['label'] }} · {{ $company->name }}</h2>
                @if($reason)
                    <p>{{ $reason }}</p>
                    <button type="button" data-close>Close</button>
                    @if(!$delegated && $key !== 'pra')<a href="{{ $reviewUrl }}">Fee review</a>@endif
                @else
                    <form method="POST" action="{{ $item['url'] }}">
                        @csrf
                        <input type="hidden" name="company_id" value="{{ $company->id }}">
                        @foreach($item['fields'] as $name => $value)
                            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                        @endforeach
                        <p>{{ $item['effect'] }}</p>
                        <p>Confirm this change is authorized and meets the company's reporting obligations. Reload connected counters after saving.</p>
                        <p role="alert" hidden>Save unconfirmed. Reload to check the saved setting before retrying.</p>
                        <button type="button" data-close autofocus>Cancel</button>
                        <button type="submit" name="{{ $key === 'fee' ? 'confirm_outlet' : 'confirm_reporting' }}" value="yes">Turn {{ $target }} {{ $item['label'] }}</button>
                    </form>
                @endif
            </dialog>
        </div>
    @endforeach
</div>
<script>
(() => {
    const bar = document.currentScript.previousElementSibling;
    for (const entry of bar.querySelectorAll('.tn-setting')) {
        const dialog = entry.querySelector('dialog');
        const trigger = entry.querySelector('.tn-help') || entry.querySelector('.tn-toggle');
        trigger.addEventListener('click', () => dialog.showModal());
        dialog.querySelector('[data-close]').addEventListener('click', () => dialog.close());
        const form = dialog.querySelector('form');
        if (!form) continue;
        dialog.addEventListener('cancel', event => {
            if (form.hasAttribute('aria-busy')) event.preventDefault();
        });
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (form.hasAttribute('aria-busy')) return;
            const submit = form.querySelector('[type=submit]');
            const cancel = form.querySelector('[data-close]');
            const body = new FormData(form);
            body.set(submit.name, submit.value);
            form.setAttribute('aria-busy', 'true');
            submit.disabled = cancel.disabled = true;
            try {
                const response = await fetch(form.getAttribute('action'), {method:'POST', body, credentials:'same-origin',
                    headers:{Accept:'application/json'}});
                if (!response.ok || !response.redirected || new URL(response.url).pathname !== location.pathname) throw Error();
                location.reload();
            } catch {
                form.removeAttribute('aria-busy');
                form.querySelector('[role=alert]').hidden = false;
                cancel.disabled = false;
                cancel.textContent = 'Close';
                cancel.focus();
            }
        });
    }
})();
</script>
