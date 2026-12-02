<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>TaxNest Connect branding preview</title>
</head>
<body>
<main>
    <h1>TaxNest Connect branding preview</h1>
    <p>Company: {{ $company->name }}. Changes apply only to this isolated preview.</p>
    @if (session('status'))
        <p role="status">{{ session('status') }}</p>
    @endif
    @if ($errors->any())
        <ul role="alert">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    @endif
    <form method="post" action="{{ route('saas.admin.connect-branding.update', ['company' => $company->getKey()]) }}">
        @csrf
        @method('PUT')
        <p>
            <label for="connect-branding-enabled">Brand display</label>
            <select id="connect-branding-enabled" name="enabled">
                <option value="0" @selected(!old('enabled', $settings['enabled']))>Default</option>
                <option value="1" @selected(old('enabled', $settings['enabled']))>Custom preview</option>
            </select>
        </p>
        <p>
            <label for="connect-branding-name">Display name</label>
            <input id="connect-branding-name" name="display_name" required maxlength="80"
                   value="{{ old('display_name', $settings['display_name']) }}">
        </p>
        <p>
            <label for="connect-branding-accent">Accent color (hex)</label>
            <input id="connect-branding-accent" name="accent" required maxlength="7"
                   pattern="#[0-9a-fA-F]{6}" value="{{ old('accent', $settings['accent']) }}">
        </p>
        <button type="submit">Save preview</button>
        <button type="submit" formaction="{{ route('saas.admin.connect-branding.sample-draft', ['company' => $company->getKey()]) }}">Try on sample without saving</button>
    </form>
    <form method="post" action="{{ route('saas.admin.connect-branding.reset', ['company' => $company->getKey()]) }}">
        @csrf
        <p>
            <label><input type="checkbox" name="confirm_reset" value="1" required> Restore this company's saved preview name and color to defaults</label>
        </p>
        <button type="submit">Reset saved preview</button>
    </form>
    <section aria-label="Receipt identity preview">
        <h2 style="color: {{ $preview['accent_text'] }}; background-color: {{ $preview['accent'] }}">{{ $preview['display_name'] }}</h2>
        <p>TaxNest Connect · Preview only · Not a fiscal receipt</p>
        <p><a href="{{ route('saas.admin.connect-branding.sample', ['company' => $company->getKey()]) }}">Open printable sample receipt</a></p>
    </section>
</main>
</body>
</html>
