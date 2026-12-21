<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $environment === 'production' ? 'Production receipt artwork' : 'Sandbox receipt branding' }}</title>
<style>
* {box-sizing:border-box} body {font:1rem/1.5 system-ui,sans-serif;color:#172333;background:#f7f8fa;margin:0}
main {max-width:46rem;margin:auto;padding:1rem} section {padding:1rem;background:white;border:1px solid #c1ced6;margin:1rem 0}
label,input {display:block;margin:.5rem 0} input {max-width:100%} button {padding:.5rem .8rem;margin:.4rem 0}
section img {display:block;max-width:100%;width:auto;max-height:96px} h1,h2,p,strong {overflow-wrap:anywhere}
</style></head><body><main>
<h1>{{ $environment === 'production' ? 'Production receipt artwork' : 'Sandbox receipt branding' }}</h1>
<p>{{ $company->name }} · {{ $branch->name }}</p>
@if ($environment === 'production')
<p>Submit artwork for this branch and track its approval. Applying approved artwork to production receipts requires a separate release.</p>
@else
<p>Reviewed artwork appears on new accepted sandbox receipts for this branch. Existing receipts keep their original artwork. The fiscal number, QR and verification details stay unchanged.</p>
@endif
@if (session('status')) <p role="status">{{ session('status') }}</p> @endif
@if ($errors->any()) <ul role="alert">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul> @endif
@forelse ($versions as $version)
<section><h2>{{ $version['state'] === 'staged' ? 'Awaiting review' : ($environment === 'production' ? 'Approved artwork' : 'Approved for new receipts') }}</h2>
@if ($version['partner'] ?? false)<p>Proposed by the delegated reseller for this branch.</p>@endif
@if ($brand = $version['brand'])
<img alt="Private receipt logo" src="data:image/png;base64,{{ $brand['logo_png'] }}">
<p><strong>{{ $brand['name'] }}</strong> · Accent {{ $brand['accent'] }}</p>
@else <p>Artwork unavailable.</p> @endif
@if ($panel === 'admin')
@foreach ($version['state'] === 'staged' ? ['approve' => 'Approve artwork', 'reject' => 'Reject artwork'] : ['retire' => 'Retire for future receipts'] as $action => $label)
<form method="post" action="{{ route('connect.receipt-brand.admin.decide', [$company->id, $branch->id, $version['id'], $action]) }}">@csrf<button>{{ $label }}</button></form>
@endforeach
@endif
</section>
@empty <p>{{ $environment === 'production' ? 'No artwork submitted.' : 'Standard receipt branding is in use.' }}</p> @endforelse
@if($panel === 'fbrpos' && \App\Services\TaxNestConnect\PartnerArt::enabled())
<p><a href="{{ route('connect.receipt-brand.partner-owner') }}">Manage partner artwork permission</a></p>
@endif
@if ($panel !== 'admin')
<section><h2>Submit artwork for review</h2>
<form method="post" enctype="multipart/form-data" action="{{ route('connect.receipt-brand.'.$panel.'.stage', $panel === 'schoolerp' ? [$branch->id] : []) }}">@csrf
<input type="hidden" name="selected_branch" value="{{ $branch->id }}">
<label>Display name <input name="display_name" required maxlength="80" value="{{ old('display_name') }}"></label>
<label>Accent color <input type="color" name="accent" value="#1d4ed8" required></label>
<label>Logo image <input type="file" name="logo" accept="image/png,image/jpeg" required></label>
<p>Use a PNG or JPEG, up to 256 KiB, 1600 pixels per side and 1.6 megapixels. Only a resized image is retained.</p>
<button>Submit for review</button></form></section>
@endif
</main></body></html>
