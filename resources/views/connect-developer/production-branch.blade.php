@extends('connect-developer.workspace-layout')
@section('title', $labels[$service].' production key')
@section('content')
<p><a href="{{ route($prefix.'branches') }}">Choose another branch</a></p>
<h1>{{ $labels[$service] }} production key</h1>
<p>{{ $branch->name }} · {{ $active ? 'Active key' : 'No active key' }} · Generation {{ $generation }}</p>
@include('connect-developer.production-pairing')
@if(!$eligible)
    <p>A verified, active Connect {{ $labels[$service] }} subscription is required to issue or rotate a key.</p>
@endif
@if(!$allowsIssuance)
    <p>Production key issuance is paused while the production connection is unavailable.</p>
@endif
<p>A super administrator reviews each request. Rotation and revocation end access with the current key as soon as the request is approved.</p>
@foreach($actions as $action)
    <form method="post" action="{{ route($prefix.'propose', $branch->id) }}">
        @csrf
        <input type="hidden" name="company" value="{{ $company }}">
        <input type="hidden" name="branch" value="{{ $branch->id }}">
        <input type="hidden" name="generation" value="{{ $generation }}">
        <input type="hidden" name="action" value="{{ $action }}">
        <button>Request {{ $action }}</button>
    </form>
@endforeach
<section>
    <h2>Key requests</h2>
    @forelse($history as $item)
        <p>{{ ucfirst($item->action) }} · {{ $item->status }}</p>
        @if($item->status === 'pending')
            <form method="post" action="{{ route($prefix.'withdraw', [$branch->id, $item->id]) }}">
                @csrf
                <input type="hidden" name="company" value="{{ $company }}">
                <input type="hidden" name="branch" value="{{ $branch->id }}">
                <button>Withdraw {{ $item->action }} request</button>
            </form>
        @endif
    @empty
        <p>No key requests for this branch.</p>
    @endforelse
</section>
<h2>Vendor guide</h2>
<p>After approval the vendor can retrieve the guide from its server with
    <code>GET {{ route('connect.production.guide', $service, false) }}</code> over HTTPS.
    Supply the approved branch key in the Authorization bearer header only. Never include a key in the address.</p>
@include('connect-developer.production-guide')
@endsection
