<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Lab sandbox device setup</title></head><body><main>
<h1>Lab sandbox device setup</h1>
<p>Device setup ID <strong>{{ $device }}</strong></p>
@isset($name)
<p>Reviewed PC <strong>{{ $name }}</strong></p>
<p>Open Lab sandbox setup in the Agent on this PC. Compare the device setup ID before proceeding.</p>
<form method="post" action="{{ route('connect.lab-setup.begin') }}">@csrf
<input type="hidden" name="device_uid" value="{{ $device }}">
<button type="submit">Review device</button>
<button type="submit" formaction="{{ route('connect.lab-setup.revoke') }}">Revoke existing setup</button>
</form>
@endisset
@isset($nonce)
<p>Compare this ID with the named PC in the Agent's Lab sandbox setup panel. Confirm within five minutes while signed in to this branch.</p>
<form method="post" action="{{ route('connect.lab-setup.confirm') }}">@csrf
<input type="hidden" name="device_uid" value="{{ $device }}"><input type="hidden" name="nonce" value="{{ $nonce }}">
<button type="submit">Confirm this device</button></form>
@endisset
@isset($credential)
<p>Enter this setup key in the Agent on the confirmed PC. This key expires in one hour and only records a reporting-OFF heartbeat.</p>
<code>{{ $credential }}</code>
@endisset
@isset($revoked)<p>This device's setup has been revoked. Start a new setup to issue a replacement key.</p>@endisset
<p><a href="{{ route('connect.lab-setup.index') }}">View reviewed device</a></p>
</main></body></html>
