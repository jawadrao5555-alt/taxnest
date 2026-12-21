@extends('connect-developer.workspace-layout')
@section('title', $labels[$service].' integration guide')
@section('content')
<h1>{{ $labels[$service] }} integration guide</h1>
<p>Production · Company {{ $company }} · Branch {{ $branch }}</p>
<p>These instructions apply only to this branch. Contact the account owner for enrollment or key changes.</p>
@include('connect-developer.production-guide')
@endsection
