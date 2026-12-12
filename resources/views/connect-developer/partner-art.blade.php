<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Partner artwork</title><style>body{font:1rem/1.5 system-ui;margin:auto;max-width:42rem;padding:1.5rem;color:#19242e}label{display:block;margin:1rem 0}button{padding:.5rem}section{margin:1rem 0;border-top:1px solid #cad2d8}</style></head><body><main>
<h1>Partner artwork</h1>
@if(session('status'))<p role="status">{{ session('status') }}</p>@endif
@if($errors->any())<ul role="alert">@foreach($errors->all() as $err)<li>{{ $err }}</li>@endforeach</ul>@endif
@if($mode === 'owner')
<p>Branch <strong>{{ $branch->name }}</strong></p>
<p>You can allow the assigned reseller to suggest an image and display name for this branch. A Super Admin must review each proposal. You can withdraw permission at any time.</p>
@if($share && !$current)
<form method="post" action="{{ route('connect.receipt-brand.partner-change','grant') }}">@csrf
<input type="hidden" name="selected_branch" value="{{ $branch->id }}"><input type="hidden" name="assignment" value="{{ $share->reseller_assignment_key }}">
<input type="hidden" name="consent_nonce" value="{{ $share->art_consent_nonce }}"><button>Allow {{ $share->partner_name }} to propose artwork for this branch</button></form>
@elseif(!$share)<p>No eligible branch consent. Review your <a href="{{ route('fbrpos.connect-partner.consent') }}">partner branch-sharing settings</a> before granting artwork permission.</p>@endif
@foreach($records as $d)<section><p>Reseller {{ $d->franchise_id }} · {{ $current && $current->id === $d->id ? 'Authorized' : 'Inactive' }}</p>
<form method="post" action="{{ route('connect.receipt-brand.partner-change','revoke') }}">@csrf<input type="hidden" name="selected_branch" value="{{ $branch->id }}"><input type="hidden" name="delegation" value="{{ $d->id }}"><button>Withdraw artwork permission</button></form></section>@endforeach
@elseif($mode === 'list')
<p>Choose a branch whose owner has granted you permission to submit artwork.</p>
<ul>@forelse($rows as $row)<li><a href="{{ route('connect.reseller.art.form',$row->id) }}">{{ $row->company_name }} · {{ $row->branch_name }}</a></li>@empty<li>No branch artwork permissions.</li>@endforelse</ul>
{{ $rows->links() }}
@else
<p>Your submission is private until a Super Admin reviews it.</p>
<form method="post" enctype="multipart/form-data" action="{{ route('connect.reseller.art.submit',$delegation) }}">@csrf
<label>Display name <input name="display_name" required maxlength="80"></label><label>Accent color <input type="color" name="accent" value="#1d4ed8" required></label>
<label>PNG or JPEG logo under 256 KiB <input type="file" name="logo" required accept="image/png,image/jpeg"></label><button>Send artwork for review</button></form>
@endif</main></body></html>
