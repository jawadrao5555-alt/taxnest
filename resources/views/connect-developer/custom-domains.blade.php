<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Connect domain settings</title>
<style>body{font:16px/1.55 system-ui,sans-serif;margin:auto;padding:2rem 1rem;max-width:55rem;color:#172536}h1,h2{line-height:1.2}main,section{margin-block:2rem}input,button{font:inherit;padding:.4rem .6rem}article{border-top:1px solid #bcc8d0;padding-block:1rem}form.inline{display:inline-block;margin:.25rem}code{overflow-wrap:anywhere}strong{font-weight:650}</style></head><body><main>
<p>TaxNest Connect · Sandbox settings</p>
<h1>Custom domains</h1>
<p>Company {{ $company }} · Branch {{ $branch }}</p>
<p>Verify control of a DNS name for this branch. Verification does not issue a certificate or change production traffic.</p>
@if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
@if($challenge)
<section aria-label="DNS challenge"><h2>Publish this TXT record</h2>
<p>Name<br><code>{{ $challenge['name'] }}</code></p><p>TXT value<br><code>{{ $challenge['value'] }}</code></p>
<p>Copy this value now. Replace any previous TaxNest challenge at this exact name and leave unrelated TXT records in place. Ask your platform administrator to verify within 24 hours.</p></section>
@endif
@if($canEnroll)
<form method="post" action="{{ route($route.'issue', $params, false) }}">@csrf<label>DNS hostname <input required type="text" name="hostname" maxlength="253" autocomplete="off" placeholder="receipts.yourcompany.pk"></label> <button type="submit">Create challenge</button></form>
@else<p>New domain verification requires an active branch and white-label entitlement. Existing enrollments can still be revoked.</p>@endif
<section><h2>Branch enrollments</h2>
@forelse($domains as $domain)
<article><strong>{{ $domain->hostname }}</strong>
<p>{{ ($domain->state === 'verified' && $domain->verified_until_epoch <= now()->timestamp) || ($domain->state === 'pending' && $domain->expires_epoch <= now()->timestamp) ? 'Expired' : ucfirst($domain->state) }}
@if($domain->state === 'verified' && $domain->verified_until_epoch > now()->timestamp) · valid until {{ gmdate('Y-m-d H:i', $domain->verified_until_epoch) }} UTC @endif</p>
@if($canEnroll && config('taxnest-connect-domains.receipts_enabled') === true && $domain->state === 'verified' && $domain->verified_until_epoch > now()->timestamp)
<p>After your operator provisions a private, receipt-only HTTPS ingress for this name, request a two-minute read proof at your trusted TaxNest API origin using <code>POST /api/connect/v1/{service}/custom-domain/receipt-proof</code>, the sandbox grant, <code>X-Connect-Receipt-Host</code> and <code>X-Connect-External-Invoice-Id</code>. Then send only the returned proof as a bearer to
<code>https://{{ $domain->hostname }}/api/connect/v1/{service}/custom-domain/receipt</code>.
Use your grant’s service (<code>fbr_pos</code>, <code>fbr_di</code> or <code>pra_eims</code>). An IMS local receipt does not confirm central reporting. Keep the grant on the TaxNest origin. Do not put any credentials in a link or send an ERP cookie.</p>
@endif
@php($target = $params + ['domain' => $domain->id])
@if($canEnroll && $operator && $domain->state === 'pending')
<form class="inline" method="post" action="{{ route($route.'verify', $target, false) }}">@csrf<input type="hidden" name="generation" value="{{ $domain->generation }}"><button>Verify DNS TXT</button></form>
@endif
@if($canEnroll)
<form class="inline" method="post" action="{{ route($route.'rotate', $target, false) }}">@csrf<input type="hidden" name="generation" value="{{ $domain->generation }}"><button>Replace challenge</button></form>
@endif
@if($domain->state !== 'revoked')
<form class="inline" method="post" action="{{ route($route.'revoke', $target, false) }}">@csrf<input type="hidden" name="generation" value="{{ $domain->generation }}"><button>Revoke</button></form>
@endif
</article>
@empty<p>No domains have been enrolled for this branch.</p>@endforelse
<p>Replacing a challenge or revoking an enrollment immediately disables its verified status. A completed verification lasts 30 days.</p>
</section></main></body></html>
