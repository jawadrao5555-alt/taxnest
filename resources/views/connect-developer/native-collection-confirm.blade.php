@if(\App\Services\TaxNestConnect\NativeCollectionBinding::enabled() && \App\Services\TaxNestConnect\ConnectOwner::account(auth('fbrpos')->user(), 'fbrpos') && !session()->has('impersonation') && !session()->has(\App\Services\ConsultantService::SESSION_KEY))
<details><summary>Link this new payment to TaxNest Connect</summary>
<p>This optional sandbox link is for one fully settled, mapped payment. Give your authorized integration this form’s payment request ID <code>{{ $requestKey }}</code>. Enter the binding reference it returns before confirming payment.</p>
<label>Connect binding reference <input name="connect_binding_reference" autocomplete="off" spellcheck="false" maxlength="36" placeholder="Optional sandbox reference"></label>
</details>
@endif
