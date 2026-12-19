@extends('connect-developer.workspace-layout')
@section('title', 'Connect production access')
@section('content')
<h1>Connect production access</h1>
<p>Choose a branch for your {{ $labels[$service] }} API key.</p>
@if($billingAvailable)
    <p><a href="{{ route($panel.'.connect.purchase.index') }}">Connect purchase and billing</a></p>
@endif
<ul>
    @forelse($branches as $branch)
        <li><a href="{{ route($prefix.'branch', $branch->id) }}">{{ $branch->name }}</a></li>
    @empty
        <li>No active branches are available.</li>
    @endforelse
</ul>
@endsection
