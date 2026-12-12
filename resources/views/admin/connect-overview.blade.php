<x-admin-layout>
    <x-slot name="header">
        <h2 class="text-xl font-semibold">TaxNest Connect overview</h2>
    </x-slot>

    <div class="mx-auto max-w-6xl space-y-6 px-4 py-6">
        <p>Sandbox records only. Counts reflect the Connect inbox, not verified fiscal acceptance. Each sandbox key is restricted to one company, branch and service. This page cannot submit invoices, pair devices, or activate fiscal reporting.</p>
        @if (!$ready)
            <p role="status">Connect foundation migrations are not available.</p>
        @else
            <form method="get" action="{{ route('saas.admin.connect-overview') }}" class="flex flex-wrap items-end gap-4">
                <label class="block">Company ID
                    <input type="number" name="company" min="1" value="{{ $input['company'] ?? '' }}" class="block rounded border-gray-300 text-gray-900">
                </label>
                <label class="block">Branch ID (requires company ID)
                    <input type="number" name="branch" min="1" value="{{ $input['branch'] ?? '' }}" class="block rounded border-gray-300 text-gray-900">
                </label>
                <button type="submit" class="rounded bg-indigo-700 px-4 py-2 text-white">Filter</button>
                <a href="{{ route('saas.admin.connect-overview') }}" class="underline">Reset</a>
            </form>
            @if ($errors->any())
                <p role="alert">{{ $errors->first() }}</p>
            @endif

            @if ($workspaces)
                <nav aria-label="Connect workspaces">
                    <h3 class="text-lg font-semibold">Connect workspaces</h3>
                    <ul class="space-y-1">
                        @foreach ($workspaces as $label => $url)
                            <li><a class="underline" href="{{ $url }}">{{ $label }}</a></li>
                        @endforeach
                    </ul>
                </nav>
            @endif

            <section>
                <h3 class="text-lg font-semibold">Sandbox FBR POS credential</h3>
                @if ($credentialActions === [])
                    <p>Select an eligible company and branch. Key controls also require the Connect foundation credential route.</p>
                @else
                    <p class="mb-2">Issue and rotation open a one-time key response. Copy the key directly into approved secure storage. Never send it in chat or save a screenshot. Rotation and revocation invalidate the previous key immediately.</p>
                    <div class="flex flex-wrap gap-4">
                        @foreach ($credentialActions as $action)
                            <form method="post" autocomplete="off" action="{{ route('connect.admin.credential', ['company' => $input['company'], 'branch' => $input['branch'], 'action' => $action]) }}">
                                @csrf
                                @if ($action !== 'issue')
                                    <label class="block">
                                        <input type="checkbox" required>
                                        Confirm invalidation of the previous key
                                    </label>
                                @endif
                                <button type="submit" class="rounded bg-indigo-700 px-4 py-2 text-white">{{ ucfirst($action) }} sandbox key</button>
                            </form>
                        @endforeach
                    </div>
                @endif
            </section>

            @foreach ($fiscalActions as $service => $actions)
                <section>
                    <h3 class="text-lg font-semibold">{{ $service === 'fbr_di' ? 'FBR Digital Invoicing' : 'PRA EIMS' }} sandbox credential</h3>
                    <p>Issuing or rotating a key shows it once. Store it securely. The scope cannot be changed after issue.</p>
                    <div class="flex flex-wrap gap-4">
                    @foreach ($actions as $action)
                        <form method="post" autocomplete="off" action="{{ route('connect.admin.service-credential', ['company' => $input['company'], 'branch' => $input['branch'], 'service' => $service, 'action' => $action]) }}">
                            @csrf
                            @if ($action !== 'issue')
                                <label><input type="checkbox" required> Confirm invalidation of the current {{ $service }} key</label>
                            @endif
                            <button type="submit" class="rounded bg-indigo-700 px-4 py-2 text-white">{{ ucfirst($action) }} {{ $service }} sandbox key</button>
                        </form>
                    @endforeach
                    </div>
                </section>
            @endforeach

            @if ($labPilotCheck !== null)
                <section aria-label="Lab IMS setup check">
                    <h3 class="text-lg font-semibold">Lab IMS setup check</h3>
                    <p role="status">{{ $labPilotCheck }}</p>
                    <p>Read-only. An enrolled device does not prove exclusive routing, approved tax mapping, or fiscal acceptance.</p>
                </section>
            @endif

            <section>
                <h3 class="text-lg font-semibold">Credential records</h3>
                <ul class="list-disc ps-5">
                    @forelse ($grantCounts as $row)
                        <li>{{ $row->service }}: {{ $row->active_count }} with a current key / {{ $row->grant_count }} recorded grants</li>
                    @empty
                        <li>No sandbox credentials in this scope.</li>
                    @endforelse
                </ul>
            </section>

            <section>
                <h3 class="text-lg font-semibold">Invoice inbox</h3>
                <ul class="list-disc ps-5">
                    @forelse ($inboxCounts as $row)
                        <li>{{ $row->service }} / {{ $row->status }}: {{ $row->invoice_count }}</li>
                    @empty
                        <li>No sandbox invoices in this scope.</li>
                    @endforelse
                </ul>
            </section>
        @endif
    </div>
</x-admin-layout>
