@extends('connect-developer.workspace-layout')
@section('title','Sandbox credential review')
@section('content')
<h1>Sandbox credential review</h1><p>Only owner-confirmed, unexpired requests are listed. Approval changes the current branch credential immediately. A new credential is shown once.</p>
@forelse($requests as $r)
<section><h2>{{ ucfirst($r->action) }} · {{ $r->service }}</h2><p>Company {{ $r->company_id }}, branch {{ $r->branch_id }}, generation {{ $r->grant_generation }}. Expires {{ $r->expires_at }}.</p>
@foreach(['approve','decline'] as $decision)
<form method="post" action="{{ route('connect.developer.workspace.admin.review',['id'=>$r->id,'decision'=>$decision]) }}">@csrf
@foreach(['company_id','branch_id','service','action','grant_generation'] as $field)<input type="hidden" name="{{ $field }}" value="{{ $r->$field }}">@endforeach
<button>{{ ucfirst($decision) }} {{ $r->action }} request</button></form>
@endforeach</section>
@empty<p>No requests await review.</p>@endforelse
@if($requests->previousPageUrl())<a href="{{ $requests->previousPageUrl() }}">Previous</a>@endif
@if($requests->nextPageUrl())<a href="{{ $requests->nextPageUrl() }}">Next</a>@endif
<h2>External developer invitations</h2>
@forelse($invitations as $v)<section><strong>{{ $v->recipient }}</strong><p>Company {{ $v->company_id }}, branch {{ $v->branch_id }}, {{ $v->service }}. Access permits status and credential proposals only.</p>
@foreach(['approve','decline'] as $decision)<form method="post" action="{{ route('connect.developer.workspace.admin.invitation',['id'=>$v->id,'decision'=>$decision]) }}">@csrf
@foreach(['company_id','branch_id','service'] as $field)<input type="hidden" name="{{ $field }}" value="{{ $v->$field }}">@endforeach
<input type="hidden" name="version" value="{{ $v->access_version }}"><button>{{ ucfirst($decision) }} developer invitation</button></form>@endforeach</section>
@empty<p>No pending external developer invitations.</p>@endforelse
@if($invitations->previousPageUrl())<a href="{{ $invitations->previousPageUrl() }}">Previous invitations</a>@endif
@if($invitations->nextPageUrl())<a href="{{ $invitations->nextPageUrl() }}">Next invitations</a>@endif
@endsection
