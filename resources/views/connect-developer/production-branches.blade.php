@extends('connect-developer.workspace-layout')
@section('title', 'Connect production access')
@section('content')
<h1>Connect production access</h1>
<p>Choose the branch that needs a Digital Invoicing API key.</p>
<ul>
    @forelse($branches as $branch)
        <li><a href="{{ route('connect.developer.production.branch', $branch->id) }}">{{ $branch->name }}</a></li>
    @empty
        <li>No active branches are available.</li>
    @endforelse
</ul>
@endsection
