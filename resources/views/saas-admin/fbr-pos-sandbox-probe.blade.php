<x-admin-layout>
    <div class="tn-content-rail mx-auto max-w-3xl space-y-5 p-4 sm:p-6">
        <a class="tn-admin-action inline-block rounded-lg px-3 py-2 text-sm font-semibold" href="{{ route('saas.admin.companies.show', $company->id) }}">Back to company</a>
        <h1 class="text-2xl font-bold">Test FBR Sandbox</h1>
        <p><strong>{{ $company->name }}</strong> · Company #{{ $company->id }} · Sandbox POS {{ $result->pos_id ?? $pos ?? 'not configured' }}</p>
        <p>This sends one new Rs. 1 synthetic cash invoice directly to the FBR POS sandbox. The saved sandbox token stays on the server. The shop’s sales, reporting settings and local fiscal device are unchanged.</p>

        @if($result)
            <h2 class="text-lg font-semibold">Sandbox result</h2>
            <p role="status">
                @switch($result->outcome)
                    @case('fiscalized') FBR fiscalized this invoice in the sandbox. Direct cloud submission worked for this POS. @break
                    @case('reserved') The attempt was reserved. A final result has not been recorded. @break
                    @case('no_response') No complete HTTP response was recorded. FBR may have received the invoice. @break
                    @default Fiscalization was not confirmed for this invoice.
                @endswitch
            </p>
            @if($result->fbr_code === '112')
                <p>FBR returned code 112 for this request. This result alone cannot establish whether the cloud service is retired for all POS IDs.</p>
            @endif
            <dl class="grid gap-2 sm:grid-cols-2">
                <dt>Synthetic invoice reference (USIN)</dt><dd class="break-all">{{ $result->usin }}</dd>
                <dt>HTTP status</dt><dd>{{ $result->http_status ?? 'No response recorded' }}</dd>
                <dt>FBR response code</dt><dd>{{ $result->fbr_code ?? 'Not available' }}</dd>
                <dt>Confirmed fiscal invoice number</dt><dd>{{ $result->fiscal_number ?? 'None confirmed' }}</dd>
            </dl>
            <h3 class="font-semibold">HTTP response body</h3>
            <pre class="max-h-80 overflow-auto whitespace-pre-wrap break-all rounded border p-3">{{ $result->response_body === '' ? '[Empty body]' : ($result->response_body ?? '[No body recorded]') }}</pre>
            <p>This attempt cannot be sent again. Keep the USIN for reconciliation if the outcome is unclear.</p>
        @elseif(!$ready)
            <p role="status">This company needs an eligible FBR POS add-on, a saved sandbox POS ID and a sandbox token before the test can run.</p>
        @else
            @error('confirm')<p role="alert">{{ $message }}</p>@enderror
            @error('sandbox_url')<p role="alert">{{ $message }}</p>@enderror
            @error('pos_id')<p role="alert">{{ $message }}</p>@enderror
            <form method="POST" action="{{ route('saas.admin.companies.fbr-pos-sandbox.send', $company->id) }}" class="space-y-4">
                @csrf
                <input type="hidden" name="pos_id" value="{{ $pos }}">
                <label class="flex items-start gap-2"><input type="checkbox" name="confirm" value="1" required>
                    Send one Rs. 1 sandbox cash invoice for {{ $company->name }} using POS {{ $pos }}.</label>
                <button type="submit" class="tn-admin-action rounded-lg px-4 py-2 font-semibold">Send Rs. 1 to FBR sandbox</button>
            </form>
        @endif
    </div>
</x-admin-layout>
