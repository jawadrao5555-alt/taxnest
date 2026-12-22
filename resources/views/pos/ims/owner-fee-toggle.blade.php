<form method="POST" action="{{ route('pos.tax-integrations.ims.toggle-fee') }}">
    @csrf
    <input type="hidden" name="company_id" value="{{ $company->id }}">
    <input type="hidden" name="revision" value="{{ $control['revision'] }}">
    <button class="button" name="action" value="{{ $control['on'] ? 'activate' : 'stop' }}">{{ $control['on'] ? 'Off · save fee preference' : 'On · restore standard fee policy' }}</button>
</form>
