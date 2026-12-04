<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Lab sandbox device setup</title></head><body><main>
<h1>Lab sandbox device setup</h1>
@if(app()->environment('staging'))<p>Private sandbox <strong>{{ config('taxnest-connect.lab_staging_origin') }}</strong>. Check that this matches the Agent before entering a setup key.</p>@endif
<p>Device setup ID <strong>{{ $device }}</strong></p>
@isset($seenAt)<p>Reporting-OFF heartbeat received on {{ $seenAt }}. No fiscal invoice was sent.</p>@endisset
@isset($name)
<p>Reviewed PC <strong>{{ $name }}</strong></p>
<p>Open Lab sandbox setup in the Agent on this PC. Compare the device setup ID before proceeding.</p>
<form method="post" action="{{ route('connect.lab-setup.begin', [], false) }}">@csrf
<input type="hidden" name="device_uid" value="{{ $device }}">
<button type="submit">Review device</button>
<button type="submit" formaction="{{ route('connect.lab-setup.revoke', [], false) }}">Revoke existing setup</button>
</form>
@endisset
@isset($nonce)
<p>Compare this ID with the named PC in the Agent's Lab sandbox setup panel. Confirm within five minutes while signed in to this branch.</p>
<form method="post" action="{{ route('connect.lab-setup.confirm', [], false) }}">@csrf
<input type="hidden" name="device_uid" value="{{ $device }}"><input type="hidden" name="nonce" value="{{ $nonce }}">
<button type="submit">Confirm this device</button></form>
@endisset
@isset($credential)
<p>Enter this setup key in the Agent on the confirmed PC. @if(app()->environment('staging'))Use this key once within five minutes. It records a reporting-OFF heartbeat on the approved QA host.@else This key expires in one hour and only records a reporting-OFF heartbeat.@endif</p>
<code>{{ $credential }}</code>
@endisset
@isset($revoked)<p>This device's setup has been revoked. Start a new setup to issue a replacement key.</p>@endisset
<p><a href="{{ route('connect.lab-setup.index', [], false) }}">View reviewed device</a></p>
</main></body></html>
