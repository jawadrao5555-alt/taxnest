@extends('connect-developer.workspace-layout')
@section('title','Developer invitation decision')
@section('content')
<h1>{{ $decision === 'approve' ? 'Developer invitation approved' : 'Developer invitation declined' }}</h1>
@if($decision === 'approve')<p>The invited address was sent a one-time sign-in code.</p>@endif
<a href="{{ route('connect.developer.workspace.admin.index') }}">Back to requests</a>
@endsection
