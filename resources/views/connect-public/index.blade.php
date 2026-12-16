<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="Read the TaxNest Connect developer guide and request a reviewed integration.">
    <title>Developer Portal | TaxNest Connect</title>
    <link rel="canonical" href="{{ route('connect.public.index') }}">
    <link rel="stylesheet" href="{{ asset('css/connect-public.css') }}">
</head>
<body>
    <a class="skip" href="#main">Skip to content</a>
    <header><nav aria-label="Main">
        <a class="brand" href="{{ url('/') }}">TaxNest</a>
        <a href="#guide">Developer guide</a>
        <a href="#request">Request access</a>
    </nav></header>
    <main id="main">
        <section class="hero" aria-labelledby="title">
            <p class="eyebrow">TaxNest Connect</p>
            <h1 id="title">Developer Portal</h1>
            <p>Learn how to connect an application to TaxNest. The guide is public; production access is reviewed for a specific company, branch and service.</p>
            <div class="actions"><a class="primary" href="#request">Request developer access</a><a href="#guide">Read the guide</a></div>
        </section>
        <section aria-labelledby="services">
            <h2 id="services">Integration services</h2>
            <div class="grid">
                <article><h3>Lab IMS</h3><p>Work with Lab POS fiscal records through a reviewed branch and paired device.</p></article>
                <article><h3>Digital Invoicing</h3><p>Integrate with a company’s reviewed FBR DI service.</p></article>
                <article><h3>PRA EIMS</h3><p>Integrate with a company’s reviewed PRA EIMS service.</p></article>
            </div>
            <p>Listing a service here does not confirm provider approval, production availability or pricing for any branch.</p>
        </section>
        <section id="guide" aria-labelledby="guide-title">
            <h2 id="guide-title">Quick start</h2>
            <ol>
                <li>Request a review for one integration. The request does not create an account or grant access.</li>
                <li>Have the company owner confirm the branch and service from their own TaxNest panel. TaxNest staff review production access separately.</li>
                <li>After approval, use the versioned guide for that approved scope. Store credentials server-side, never in public web or mobile code.</li>
                <li>Use a stable invoice reference and the service’s retry rules. A local acknowledgement is not central provider confirmation. Check the saved original before retrying an uncertain submission.</li>
            </ol>
            <p>This example uses fictional values and is not a live API response or submission payload:</p>
            <pre aria-label="Fictional status example"><code>{
  "original_reference": "DEMO-001",
  "local_acknowledgement": "received",
  "central_confirmation": "pending"
}</code></pre>
            @if($ownerAccessEnabled)
                <h3>Already a TaxNest company owner?</h3>
                <p>Sign in to the correct product to open your existing scoped workspace.</p>
                <ul>
                    <li><a href="{{ route('connect.developer.production.health.branches') }}">Lab IMS owner workspace</a></li>
                    <li><a href="{{ route('connect.developer.production.branches') }}">Digital Invoicing owner workspace</a></li>
                    <li><a href="{{ route('connect.developer.production.pos.branches') }}">PRA EIMS owner workspace</a></li>
                </ul>
            @else
                <p>Production key management is not open. You can still submit a request for review below.</p>
            @endif
        </section>
        <section id="diagnostics" aria-labelledby="diagnostics-title">
            <h2 id="diagnostics-title">When an invoice does not go through</h2>
            <p>With approved branch access, use the read-only recovery request from your scoped guide. Send the original ID in <code>X-Connect-External-Invoice-Id</code> and add <code>X-Connect-Diagnostics: 1</code>. Keep the bearer key in the Authorization header on your server, never in a URL or this page.</p>
            <p><a href="{{ route('connect.public.readonly-client') }}">Download the read-only Node.js client</a>. Run it on your server with your approved key in the <code>TAXNEST_CONNECT_KEY</code> environment variable and the existing invoice ID as the last argument. It makes one GET, does not retry and does not print the key or invoice number.</p>
            <p>API route: <code>GET /api/connect/v1/production/{service}/invoices/recovery</code>. The scoped guide lists the contract for <code>fbr_pos</code>, <code>fbr_di</code> or <code>pra_eims</code>.</p>
            <p>The source field separates a confirmed TaxNest-side pause, an evidenced provider or local IMS result, and a pending or unknown outcome. A provider rejection does not by itself mean the developer caused it.</p>
            <p>For a production submission with authorized branch credentials, the same header can add safe field hints to payload validation errors. Hints identify contract fields only, not submitted values. A lookup or authentication error might not include field hints.</p>
            <dl>
                <dt><strong>Dispatch paused or not recorded</strong></dt><dd>Ask the company owner to check branch setup and whether dispatch is enabled.</dd>
                <dt><strong>Pending or unknown</strong></dt><dd>Check the same original later. Do not submit a replacement.</dd>
                <dt><strong>Rejected</strong></dt><dd>Have the owner review the original rejection and setup before making a correction.</dd>
                <dt><strong>IMS accepted locally</strong></dt><dd>Check for separate central evidence. A local number alone is not central confirmation.</dd>
                <dt><strong>HTTP 401 or 403</strong></dt><dd>Check that your key and approved branch/service are current.</dd>
                <dt><strong>HTTP 404</strong></dt><dd>The route or lookup is unavailable in your scope; check the service and original ID with the owner.</dd>
                <dt><strong>HTTP 409, 422 or 429</strong></dt><dd>For a conflict reconcile the original before sending again; for a validation error check the scoped guide; for a rate limit wait before another read.</dd>
            </dl>
        </section>
        <section class="card" id="request" aria-labelledby="request-title">
            <h2 id="request-title">Request developer access</h2>
            <p id="request-info">We use your email to review this request. Do not send a password, API key, CNIC or invoice data. Send one request per email and service. This form does not display existing requests or their decisions. No live access is granted. <a href="{{ route('privacy') }}">Privacy policy</a></p>
            @if(session('connect_access_received'))
                <p role="status" class="message">No production access was issued. If this was your first request for this email and service, it is queued for review.</p>
            @endif
            @if($errors->any())
                <p role="alert" class="message error">Please correct the fields marked below.</p>
            @endif
            <form action="{{ route('connect.public.request') }}" method="post" aria-describedby="request-info">
                @csrf
                <label for="email">Work email</label>
                <input id="email" type="email" name="email" value="{{ old('email') }}" maxlength="254" autocomplete="email" required @error('email') aria-invalid="true" aria-describedby="email-error" @enderror>
                @error('email') <p class="error" id="email-error">{{ $message }}</p> @enderror
                <label for="service">Integration</label>
                <select id="service" name="service" required @error('service') aria-invalid="true" aria-describedby="service-error" @enderror>
                    <option value="">Choose a service</option>
                    @foreach($services as $value => $label)
                        <option value="{{ $value }}" @selected(old('service') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                @error('service') <p class="error" id="service-error">{{ $message }}</p> @enderror
                <div class="check">
                    <input id="consent" type="checkbox" name="consent" value="1" @checked(old('consent')) required @error('consent') aria-invalid="true" aria-describedby="consent-error" @enderror>
                    <label for="consent">I agree to be contacted about this request.</label>
                </div>
                @error('consent') <p class="error" id="consent-error">{{ $message }}</p> @enderror
                <button class="primary" type="submit">Send request</button>
            </form>
        </section>
    </main>
    <footer><a href="{{ route('contact') }}">TaxNest support</a></footer>
</body>
</html>
