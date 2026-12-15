@extends('connect-developer.workspace-layout')
@section('title', 'Production key review result')
@section('content')
<h1>Request {{ $decision === 'approve' ? 'approved' : 'declined' }}</h1>
@if($secret)
    <p>The key is shown once. Save it in the approved secret store for this branch.</p>
    <p><code>{{ $secret }}</code></p>
@endif
<p><a href="{{ route('connect.developer.production.admin.queue') }}">Back to production key requests</a></p>
@endsection
