@extends('connect-developer.workspace-layout')
@section('title','Developer workspace')
@section('content')
<h1>Developer workspace</h1>
<p>Sandbox only · {{ $scope['service'] }} · Company {{ $scope['company_id'] }} · Branch {{ $scope['branch_id'] }}</p>
<section><h2>Credential status</h2>
<p>{{ $grant['active'] ? 'An active sandbox credential exists.' : 'No active sandbox credential.' }} Generation {{ $grant['generation'] }}. {{ $canIssue ? 'Credential issuance is available for review.' : 'New credential issuance is paused.' }} Provider acceptance is unverified.</p>
@foreach(($grant['active'] ? ($canIssue ? ['rotate','revoke'] : ['revoke']) : ($canIssue ? ['issue'] : [])) as $action)
<form method="post" action="{{ route('connect.developer.workspace.'.$panel.'.request') }}">@include('connect-developer.scope-fields')
<input type="hidden" name="generation" value="{{ $grant['generation'] }}"><input type="hidden" name="action" value="{{ $action }}"><button>Request {{ $action }}</button></form>
@endforeach
<p>A developer can propose a change. The account owner confirms it and a SaaS super administrator reviews it. Only the approving administrator can copy a new credential once.</p></section>
@if($isOwner)
<section><h2>Developer access</h2>
<p>{{ $member ? 'Assigned company user #'.$member.'.' : ($vendor ? 'An external developer invitation is on record.' : 'No developer assigned.') }} An assignment permits this user to read sandbox status and propose credential changes for this branch. For a company user, choose an active account posted to this branch. For an independent developer, use the invitation form below.</p>
<form method="post" action="{{ route('connect.developer.workspace.'.$panel.'.member') }}">@include('connect-developer.scope-fields')
<input type="hidden" name="version" value="{{ $version }}"><input type="hidden" name="decision" value="assign"><label>Company user email <input required type="email" autocomplete="off" name="developer_email"></label><button>{{ $member ? 'Transfer developer access' : 'Assign developer' }}</button></form>
<form method="post" action="{{ route('connect.developer.workspace.'.$panel.'.member') }}">@include('connect-developer.scope-fields')
<input type="hidden" name="version" value="{{ $version }}"><input type="hidden" name="decision" value="invite">
<label>External developer email <input type="email" name="developer_email" required></label>
<button>Invite external developer</button><p>This replaces any previous assignment immediately. A super administrator must approve the invitation. The recipient has 24 hours to accept by proving control of this email address. External access grants no ERP login.</p></form>
@if($vendor)<p>External invitation status: {{ $vendor }}. @if($vendor === 'expired')Send a new invitation to restart the review.@endif</p>@endif
@if($member || $vendor)<form method="post" action="{{ route('connect.developer.workspace.'.$panel.'.member') }}">@include('connect-developer.scope-fields')
<input type="hidden" name="version" value="{{ $version }}"><input type="hidden" name="decision" value="revoke"><button>Revoke developer access</button></form>@endif
</section>@endif
@if($brandSettings && Route::has('connect.receipt-brand.health.owner'))<p><a href="{{ route('connect.receipt-brand.health.owner') }}">Receipt branding settings</a></p>@endif
@if($panel === 'external')<form method="post" action="{{ route('connect.developer.workspace.external.logout') }}">@csrf<button>Sign out of developer workspace</button></form>@endif
<section><h2>Credential requests</h2>
@forelse($requests as $item)
<div><strong>{{ ucfirst($item->action) }}</strong> · {{ str_replace('_', ' ', $item->status) }} · expires {{ $item->expires_at }}
@if($isOwner && in_array($item->status, ['awaiting_owner','awaiting_admin'], true))
@foreach(($item->status === 'awaiting_owner' ? ['confirm','withdraw'] : ['withdraw']) as $decision)
<form method="post" action="{{ route('connect.developer.workspace.'.$panel.'.decision', ['id'=>$item->id, 'decision'=>$decision]) }}">@include('connect-developer.scope-fields')
<button>{{ ucfirst($decision) }} {{ $item->action }} request</button></form>
@endforeach @endif</div>
@empty<p>No requests in this scope.</p>@endforelse</section>
<section><h2>Sandbox API guide</h2><p>Use an authorization bearer credential scoped to the displayed company, branch and service. Keep the original external invoice ID for recovery. Never resend an uncertain submission.</p>
@switch($scope['service'])
@case('fbr_pos')<h3>FBR POS through the paired Agent</h3><p>Read <code>GET /api/connect/v1/capabilities</code>. Reviewed IMS submission requires <code>ims_submission_supported</code>. Send <code>POST /api/connect/v1/invoices</code> with <code>X-Connect-Mode: ims-submit</code>, <code>X-Connect-Company-Id</code> and <code>X-Connect-Device-Uid</code> matching the reviewed pairing. Unverified School and Hospital events remain disabled.</p><code>GET /api/connect/v1/invoices/recovery</code><p>Saved local acceptance does not establish Central FBR reporting.</p>@break
@case('fbr_di')<h3>FBR Digital Invoicing</h3><p>Only approved standard-rate goods mappings qualify. Send <code>POST /api/connect/v1/fbr_di/invoices</code> with <code>X-Connect-Mode: sandbox-submit</code>. To record intake only, use <code>intake-only</code>.</p><code>GET /api/connect/v1/fbr_di/invoices/recovery</code><p>On an accepted original, use <code>GET /api/connect/v1/fbr_di/invoices/receipt</code> with the same original invoice ID and active grant.</p>@break
@case('pra_eims')<h3>PRA EIMS</h3><p>Direct enrolled sandbox services require reviewed classifications. Send <code>POST /api/connect/v1/pra_eims/invoices</code> with <code>X-Connect-Mode: sandbox-submit</code>.</p><code>GET /api/connect/v1/pra_eims/invoices/recovery</code><p>The accepted original receipt is available at <code>GET /api/connect/v1/pra_eims/invoices/receipt</code>. An unknown provider outcome remains pending.</p>@break
@endswitch
<p>On recovery, supply <code>X-Connect-External-Invoice-Id</code> for the original invoice. Pending evidence carries no confirmed fiscal number or printable acknowledgement.</p>
<details><summary>Fictional JSON request</summary><p>This illustrates the request shape. Use only reviewed item codes, classifications and prices for your own approved sandbox enrollment. This workspace cannot send it.</p>
<pre style="white-space:pre-wrap;overflow-wrap:anywhere"><code>{{ json_encode($example, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</code></pre></details>
</section>@endsection
