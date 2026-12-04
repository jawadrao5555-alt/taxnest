@extends('connect-developer.workspace-layout')
@section('title','Sandbox developer sign-in')
@section('content')
<h1>Email verified</h1><a href="{{ route('connect.developer.workspace.external.index') }}">Open your sandbox developer workspace</a>
@endsection
