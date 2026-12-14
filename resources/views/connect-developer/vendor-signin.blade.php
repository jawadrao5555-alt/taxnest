@extends('connect-developer.workspace-layout')
@section('title','External developer sign-in')
@section('content')
<h1>External developer sign-in</h1><p>This workspace requires an owner invitation, administrator approval and an email sign-in code. Access applies to one sandbox branch and service.</p>
@if(isset($notice))<p role="status">{{ $notice }}</p>@endif
<section><h2>Use a one-time code</h2>
<form method="post" action="{{ route('connect.developer.workspace.external.verify') }}">@csrf
<label>Workspace ID <input required type="text" name="workspace_id" maxlength="36"></label>
<label>Sign-in code <input required type="password" name="developer_code" autocomplete="one-time-code" maxlength="48"></label><button>Verify and sign in</button></form></section>
<section><h2>Request a fresh code</h2>
<form method="post" action="{{ route('connect.developer.workspace.external.code') }}">@csrf
<label>Workspace ID <input required type="text" name="workspace_id" maxlength="36"></label>
<label>Invited email <input required type="email" name="developer_email"></label><button>Send sign-in code</button></form></section>
@endsection
