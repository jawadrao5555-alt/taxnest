@if (\App\Services\TaxNestConnect\ReceiptBrand::available() && isset($company)
    && auth($panel)->user()?->role === 'company_admin' && !session()->has('impersonation')
    && !session()->has(\App\Services\ConsultantService::SESSION_KEY)
    && \App\Services\TaxNestConnect\ReceiptBrand::entitled($company))
    <p><a class="underline" href="{{ route('connect.receipt-brand.'.$panel.'.owner') }}">Review this branch’s Connect sandbox receipt artwork</a></p>
@endif
