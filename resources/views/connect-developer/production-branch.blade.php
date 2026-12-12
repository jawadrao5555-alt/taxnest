@extends('connect-developer.workspace-layout')
@section('title', 'Digital Invoicing production key')
@section('content')
<p><a href="{{ route('connect.developer.production.branches') }}">Choose another branch</a></p>
<h1>Digital Invoicing production key</h1>
<p>{{ $branch->name }} · {{ $active ? 'Active key' : 'No active key' }} · Generation {{ $generation }}</p>
@if(!$eligible)
    <p>A verified, active Connect Digital Invoicing subscription is required to issue or rotate a key.</p>
@endif
@if(!$allowsIssuance)
    <p>Production key issuance is paused while the production connection is unavailable.</p>
@endif
<p>A super administrator reviews each request. Rotation and revocation end access with the current key as soon as the request is approved.</p>
@foreach($actions as $action)
    <form method="post" action="{{ route('connect.developer.production.propose', $branch->id) }}">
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
            <form method="post" action="{{ route('connect.developer.production.withdraw', [$branch->id, $item->id]) }}">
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
@endsection
