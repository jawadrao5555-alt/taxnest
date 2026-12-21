@extends('pos.di-sandbox.layout')
@section('title', 'PRA + FBR POS · IMS configuration')
@section('content')
<h2>{{ $company->name }}</h2>
<p><a class="button" href="{{ route('pos.tax-integrations.ims.report') }}">Match FBR Live report</a> Check multiple local acknowledgements without sending invoices again.</p>
<p>IMS reporting: <strong>{{ $profile?->enabled ? 'Enabled' : 'Disabled' }}</strong> · Selected environment: <strong>{{ strtoupper($profile?->environment ?? 'sandbox') }}</strong></p>
<section class="card" aria-labelledby="ims-fee-review-heading">
    <h2 id="ims-fee-review-heading">FBR POS fee (Rs 1)</h2>
    <p>Retail invoice fee review: <strong>{{ match($feeReviewStatus ?? 'not_verified') {
        'on' => 'On · verified applicable',
        'off' => 'Off · verified not applicable',
        default => 'Not verified',
    } }}</strong></p>
    <p class="muted">This shows the reviewed registration status, not the current checkout charge. It does not change IMS reporting or any saved invoice.</p>
</section>
@include('pos.partials.reporting-preference', ['channel' => 'ims', 'superAdmin' => false])
@include('pos.ims.fee-preference', ['superAdmin' => false])
<section class="card"><form method="post" action="{{ route('pos.tax-integrations.ims.save') }}">@csrf
    @if($bindingProof)
    <input type="hidden" name="expected_ims_binding" value="{{ $bindingProof }}">
    <p class="muted">Saving a different online PC immediately replaces the previous local IMS designation. Existing bills, PRA pairing and printers stay unchanged.</p>
    @endif
    <label for="enabled">Enable FBR POS alongside PRA</label><select id="enabled" name="enabled"><option value="0" @selected(!old('enabled',$profile?->enabled))>Disabled</option><option value="1" @selected(old('enabled',$profile?->enabled))>Enabled · select IMS as federal reporting channel</option></select>
    <label for="environment">Active environment</label><select id="environment" name="environment">@foreach(['sandbox','production'] as $env)<option value="{{ $env }}" @selected(old('environment',$profile?->environment ?? 'sandbox')===$env)>{{ ucfirst($env) }}</option>@endforeach</select>
    <label for="mode">IMS connection</label><select id="mode" name="connection_mode"><option value="cloud" @selected(old('connection_mode',$profile?->connection_mode ?? 'cloud')==='cloud')>Cloud API · supported older POS registrations</option><option value="fiscal_device" @selected(old('connection_mode',$profile?->connection_mode)==='fiscal_device')>Local FBR IMS · dedicated Desktop Agent device</option></select>
    <div class="columns">@foreach(['sandbox','production'] as $env)<section class="card"><h2>{{ ucfirst($env) }} configuration</h2>
        <label for="{{ $env }}-id">{{ ucfirst($env) }} POS ID</label><input id="{{ $env }}-id" name="{{ $env }}_pos_id" type="text" value="{{ old($env.'_pos_id',$profile?->{$env.'_pos_id'}) }}">
        <label for="{{ $env }}-url">{{ ucfirst($env) }} API endpoint</label><input id="{{ $env }}-url" name="{{ $env }}_url" type="url" value="{{ old($env.'_url',$profile?->{$env.'_url'} ?: \App\Services\PosTaxIntegrationEndpoints::url('ims',$env)) }}" required>
        <label for="{{ $env }}-token">{{ ucfirst($env) }} token · {{ $profile?->{$env.'_token'} ? 'Saved' : 'Not configured' }}</label><input id="{{ $env }}-token" name="{{ $env }}_token" type="password" autocomplete="new-password" maxlength="8192">
    </section>@endforeach</div>
    <p class="muted">Official cloud endpoints only. Blank tokens keep saved values. Local IMS uses its own installed credentials; no cloud token is sent to the local component.</p>
    <h2>Local FBR IMS device</h2><p>Use the FBR component on the designated shop PC. Its URL must identify FBR IMS, not PRA IMS. Both components need separate listeners when installed on one PC. Install an Agent build supporting “FBR alongside PRA”; older Agents continue PRA work and cannot dispatch this queue.</p>
    <label for="device">FBR IMS shop PC</label><select id="device" name="device_uid"><option value="">Select a connected PC</option>
    @foreach($devices as $device)<option value="{{ $device->device_uid }}" @selected(old('device_uid',$profile?->device_uid)===$device->device_uid)>{{ $device->label() }} · {{ $device->isOnline() ? 'Online' : 'Offline' }}</option>@endforeach
    @if($profile?->device_uid && !$devices->contains('device_uid',$profile->device_uid))<option value="{{ $profile->device_uid }}" selected>Previously selected PC · reconnect Agent</option>@endif
    </select>
    <label for="local-url">Detected FBR IMS local service</label><select id="local-url" name="local_ims_url"></select>
    <p id="ims-discovery-note" class="muted">The Agent detects local services. If more than one is found, select the intended FBR service. Local discovery does not verify its POS registration or environment.</p>
    <script>
    (() => {
      const devices = @json($deviceOptions);
      const saved = {{ \Illuminate\Support\Js::from(old('local_ims_url',$profile?->local_ims_url)) }};
      const savedDevice = {{ \Illuminate\Support\Js::from(old('device_uid',$profile?->device_uid)) }};
      const pc=document.getElementById('device'), url=document.getElementById('local-url');
      function update() {
        const device=devices.find(d=>d.uid===pc.value);
        const values=device?.online ? (device.services || []).map(s=>s.url) : [];
        url.replaceChildren(new Option('No detected service · update/reconnect Agent and reload settings',''));
        for(const value of [...new Set(values)]) url.add(new Option(value,value));
        if(pc.value===savedDevice && saved) { if(!values.includes(saved)) url.add(new Option(saved+' · saved connection',saved)); url.value=saved; }
        else if(values.length===1) url.value=values[0];
      }
      pc.addEventListener('change',update); update();
    })();
    </script>
    <label><input name="confirm_setup" type="checkbox" value="1">I reviewed the IMS connection, POS ID and federal tax mapping. When enabled, select IMS for new federal submissions and disable new DI requests. Keep DI credentials and history.</label>
    <label><input name="confirm_production" type="checkbox" value="1">For Production: this company's FBR POS registration and credentials are live; the selected local component (if used) belongs to this POS and environment. Enable live reporting.</label>
    <button>Save FBR POS setup</button>
</form></section>
<section class="card">
    <h2>Saved FBR IMS counter designation</h2>
    @if($profile?->device_uid)
        <p data-ims-saved-counter="designated">{{ $savedCounter?->label() ?? 'Previously designated counter (not in the current device list)' }}. A device being online or detected does not change this saved designation.</p>
    @elseif($profile?->local_ims_url)
        <p data-ims-saved-counter="incomplete">No designated counter. A saved local connection remains.</p>
    @else
        <p data-ims-saved-counter="unbound">No counter designated for local FBR IMS.</p>
    @endif
    @if($bindingProof)
        <form method="post" action="{{ route('pos.tax-integrations.ims.clear-counter') }}">@csrf
            <input type="hidden" name="expected_binding" value="{{ $bindingProof }}">
            <label><input name="confirm_clear_binding" type="checkbox" value="1" required>Clear the saved local FBR IMS designation. If local IMS is selected, FBR IMS reporting pauses until new setup is saved. PRA pairing, printing, and existing invoices are not changed.</label>
            <button>Clear FBR IMS counter designation</button>
        </form>
    @endif
</section>
<section class="card"><h2>Prepare one completed bill</h2><p>Capture never sends or creates a second sale. Review the federal mapping before explicitly submitting.</p>
@if($profile?->enabled)<form method="post" action="{{ route('pos.tax-integrations.ims.capture') }}">@csrf<input type="hidden" name="environment" value="{{ $profile->environment }}">
    <label for="bill">Completed POS bill</label><select id="bill" name="transaction_id" required><option value="">Select a bill</option>@foreach($sales as $sale)<option value="{{ $sale->id }}">{{ $sale->invoice_number }} · {{ $sale->payment_method }} · Rs {{ number_format($sale->total_amount,2) }}</option>@endforeach</select>
    <label><input type="checkbox" name="confirm_copy" value="1" required>I authorize this bill for {{ strtoupper($profile->environment) }} IMS preparation. {{ $profile->environment==='production' ? 'This is a real completed sale.' : 'This is a sandbox test copy.' }}</label><button>Prepare IMS record</button>
</form>@else<p>Enable IMS above before preparing a bill.</p>@endif</section>
<section class="card"><h2>IMS history · both environments</h2><table><thead><tr><th>Bill</th><th>Environment</th><th>State</th><th>Review</th></tr></thead><tbody>@forelse($records as $r)<tr><td>{{ $r->snapshot['invoice_number'] }}</td><td>{{ $r->environment }}</td><td>{{ $r->state }}</td><td><a href="{{ route('pos.tax-integrations.ims.show',$r->id) }}">Open</a></td></tr>@empty<tr><td colspan="4">No IMS records yet.</td></tr>@endforelse</tbody></table></section>
@endsection
