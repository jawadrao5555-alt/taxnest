@extends('connect-developer.workspace-layout')
@section('title','Sandbox review result')
@section('content')
<h1>{{ $decision === 'approve' ? 'Sandbox request approved' : 'Sandbox request declined' }}</h1>
@if($secret)<section><h2>Copy the sandbox credential now</h2><p>This value is shown once. Deliver it using your approved private credential channel. Keep it out of receipts, logs and support messages.</p><samp>{{ $secret }}</samp></section>@endif
<a href="{{ route('connect.developer.workspace.admin.index') }}">Back to requests</a>
@endsection
