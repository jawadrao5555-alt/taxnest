@if(\App\Services\TaxNestConnect\NativeCollectionBinding::offerOnForm($company, (int) $connectBranch, $connectPurpose))
<details data-connect-native-link><summary>Link this new payment to TaxNest Connect</summary>
<p>This optional sandbox link is for one fully settled, mapped payment. Give your authorized integration this form’s payment request ID <code>{{ $connectRequestKey }}</code>. Enter the binding reference it returns before confirming payment.</p>
<label>Connect binding reference <input name="connect_binding_reference" autocomplete="off" spellcheck="false" maxlength="36" placeholder="Optional sandbox reference"></label>
</details>
@endif
