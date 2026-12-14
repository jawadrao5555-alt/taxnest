@if($service === 'fbr_pos')
    @if($pairing)
        <p>Registered POS ID {{ $pairing['pos'] }} · Paired Agent {{ $pairing['agent'] }} (…{{ $pairing['suffix'] }})</p>
        <p>Last heartbeat {{ $pairing['heartbeat'] ?? 'Unknown' }}. Device pairing does not confirm fiscal acceptance.</p>
    @else
        <p>Production POS and paired Agent could not be verified for this branch.</p>
    @endif
@endif
