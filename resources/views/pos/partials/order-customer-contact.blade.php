{{-- Shared by both sale screens. A native modal keeps scanner and checkout shortcuts out of the editor. --}}
<dialog id="tn-order-contact" x-ignore aria-labelledby="tn-contact-title"
        data-api="{{ $customerApi }}" data-csrf="{{ csrf_token() }}"
        data-labels="{{ json_encode(__('pos-contact'), JSON_UNESCAPED_UNICODE) }}">
    <div class="tn-contact-body">
        <h2 id="tn-contact-title">{{ __('pos-contact.title') }}</h2>
        <div data-field="current"></div>
        <fieldset>
            <label>{{ __('pos-contact.phone') }}
                <input name="phone" dir="ltr" type="tel" autocomplete="off" maxlength="30" autofocus>
            </label>
            <label>{{ __('pos-contact.name') }}
                <input name="name" autocomplete="off" maxlength="255">
            </label>
            <label data-field="destination">{{ __('pos-contact.address') }}
                <input name="address" autocomplete="off" maxlength="500" placeholder="{{ __('pos-contact.newAddress') }}">
            </label>
        </fieldset>
        <p data-field="notice" role="status" aria-live="polite"></p>
        <div data-field="matches"></div>
        <a data-field="manage" target="_blank" rel="noopener noreferrer" hidden>{{ __('pos-contact.manage') }} ↗</a>
        <div class="tn-contact-actions">
            <button type="button" data-action="update" hidden>{{ __('pos-contact.update') }}</button>
            <button type="button" data-action="create" hidden>{{ __('pos-contact.create') }}</button>
            <button type="button" data-action="once" hidden>{{ __('pos-contact.once') }}</button>
            <button type="button" data-action="retry" hidden>{{ __('pos-contact.retry') }}</button>
            <button type="button" data-action="cancel">{{ __('pos-contact.cancel') }}</button>
        </div>
    </div>
</dialog>
<style>
    #tn-order-contact {width:min(96vw, 30rem); max-height:92vh; margin:auto; padding:0; background:white; color:#172337;
        border:0; border-radius:16px; box-shadow:0 20px 70px #0004; font-size:14px; overflow-y:auto; overscroll-behavior:contain}
    #tn-order-contact::backdrop {background:#0f172a99}
    #tn-order-contact [hidden] {display:none!important}
    #tn-order-contact .tn-contact-body {padding:18px; display:grid; gap:12px; overflow-wrap:anywhere}
    #tn-order-contact h2 {font-weight:800; font-size:18px; margin:0}
    #tn-order-contact fieldset {display:grid; gap:10px; border:0; padding:0; min-width:0}
    #tn-order-contact label {font-size:13px; display:grid; gap:3px; font-weight:600}
    #tn-order-contact input {width:100%; min-width:0; border:1px solid #94a3b8; padding:9px; border-radius:8px; color:#142031; background:white; font-size:16px}
    #tn-order-contact :focus-visible {outline:3px solid #38bdf8; outline-offset:2px}
    #tn-order-contact [data-field=current] {font-size:13px; white-space:pre-line; border-inline-start:3px solid #0284c7; padding-inline-start:10px}
    #tn-order-contact [data-field=notice] {font-weight:600; margin:0; font-size:13px}
    #tn-order-contact [data-field=matches]:empty {display:none}
    #tn-order-contact [data-field=matches] section {padding:10px; border:1px solid #0d9488; border-radius:10px; margin-bottom:6px; white-space:pre-line}
    #tn-order-contact [data-field=matches] button {margin-top:6px; width:100%}
    #tn-order-contact a {text-decoration:underline}
    #tn-order-contact .tn-contact-actions {display:flex; flex-wrap:wrap; gap:8px}
    #tn-order-contact button {flex:1 1 45%; border-radius:9px; min-height:44px; padding:8px; background:#e2e8f0; color:#172337; font-weight:700}
    #tn-order-contact button[data-action=update], #tn-order-contact button[data-action=use] {background:#086353; color:white}
    #tn-order-contact button[data-action=create] {background:#1d4ed8; color:white}
    #tn-order-contact button:disabled {opacity:.55}
    .dark #tn-order-contact {background:#152033; color:#f1f5f9}
</style>
