<x-admin-layout>
    <div class="tn-live-ops mx-auto max-w-5xl space-y-5 p-4 sm:p-6">
        <a class="text-sm underline" href="{{ route('saas.admin.live-ops', ['product' => $product]) }}">Back to Live Ops companies</a>
        <header>
            <h1 class="text-2xl font-bold">{{ $company->name }}</h1>
            <p>{{ \App\Support\ProductCatalog::label($product, \App\Support\NestErps::hasVertical($vertical) ? $vertical : null) }} · Product diagnostics</p>
            <p class="text-sm">Retained records from {{ $filters['date_from'] }} through {{ $filters['date_to'] }}. Measured {{ $report['measured_at'] }}.</p>
            @if($product === \App\Support\ProductCatalog::POS)
                <a class="text-sm underline" href="{{ route('saas.admin.live-ops.company', $company->id) }}">Company-wide PRA diagnostics</a>
            @elseif($product === \App\Support\ProductCatalog::FBRPOS && !$company->isLocalCollectionPilot())
                <a class="text-sm underline" href="{{ route('saas.admin.live-ops.fbr-reconciliation', $company->id) }}">Company-wide FBR reconciliation</a>
            @endif
        </header>

        <form method="GET" action="{{ route('saas.admin.live-ops.product-company', $company->id) }}" class="grid gap-3 rounded-lg border p-4 sm:grid-cols-2 lg:grid-cols-4">
            <input type="hidden" name="product" value="{{ $product }}">
            @if(\App\Support\NestErps::hasVertical($vertical))
                <input type="hidden" name="vertical" value="{{ $vertical }}">
            @endif
            <label>Start date
                <input type="date" name="date_from" value="{{ $filters['date_from'] }}" class="block w-full rounded border-gray-500 bg-transparent">
            </label>
            <label>End date
                <input type="date" name="date_to" value="{{ $filters['date_to'] }}" class="block w-full rounded border-gray-500 bg-transparent">
            </label>
            @if($branches->isNotEmpty())
                <label>Branch or campus
                    <select name="branch_id" class="block w-full rounded border-gray-500 bg-white dark:bg-gray-900">
                        <option value="">All branches and campuses</option>
                        @foreach($branches as $branch)
                            <option value="{{ $branch->id }}" @selected(($filters['branch_id'] ?? null) === $branch->id)>{{ $branch->name }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            @if($counters->isNotEmpty())
                <label>Counter
                    <select name="counter_id" class="block w-full rounded border-gray-500 bg-white dark:bg-gray-900">
                        <option value="">All counters</option>
                        @foreach($counters as $counter)
                            <option value="{{ $counter->id }}" @selected(($filters['counter_id'] ?? null) === $counter->id)>{{ $counter->name ?: ($counter->hostname ?: substr($counter->device_uid, 0, 12)) }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            @foreach($errors->all() as $error)
                <p class="text-sm text-red-400 sm:col-span-3">{{ $error }}</p>
            @endforeach
            <button class="justify-self-start rounded bg-indigo-600 px-4 py-2 text-white">Run diagnostics</button>
            <p class="text-xs sm:col-span-2 lg:col-span-4">Branch/campus scopes supported business evidence. Counter scopes the Agent and printer card only; fiscal and billing evidence is never attributed to a counter unless its source retains that scope.</p>
        </form>

        @include('saas-admin.live-ops.connect-inbox-evidence')

        @if($counters->isNotEmpty())
            <section class="space-y-3 rounded-lg border p-4" aria-labelledby="counter-observations-heading">
                <h2 id="counter-observations-heading" class="text-lg font-semibold">Latest counter observations</h2>
                <p class="text-sm">Current device evidence for this company, independent of branch and date filters.
                    A completed poll does not prove fiscal acceptance. Local IMS acknowledgement does not confirm central receipt.
                    Only production acknowledgements recorded since monitoring began appear here.</p>
                <p class="text-sm">Unknown means missing or invalid evidence. A time beside Unknown is the last valid reading.
                    The POS result retry queue counts POS result retries only, not the separate PRA-to-FBR IMS journal. An empty queue without a sample time is unverified. Readings at least two minutes old are stale. Quiet counters may have older acknowledgements.</p>
                @foreach($counters as $device)
                    @continue(isset($filters['counter_id']) && (int) $device->id !== $filters['counter_id'])
                    <article class="space-y-2 rounded border p-3">
                        <h3 class="font-semibold break-words">{{ $device->label() }} · Counter #{{ $device->id }}</h3>
                        <p class="text-sm">Last reported Agent version · {{ $device->agent_version ?: 'Unknown' }}</p>
                        <dl class="grid gap-2 text-sm sm:grid-cols-2">
                            @foreach(\App\Services\LiveOps\CounterObservations::display($device) as $label => $reading)
                                <div><dt class="font-semibold">{{ $label }}</dt><dd class="break-words">{{ $reading }}</dd></div>
                            @endforeach
                        </dl>
                    </article>
                @endforeach
            </section>
        @endif

        @if($report['counter'])
            @php($counter = $report['counter'])
            <section class="space-y-2 rounded-lg border p-4" aria-labelledby="counter-evidence-heading">
                <h2 id="counter-evidence-heading" class="text-lg font-semibold">Selected counter · {{ $counter['label'] }}</h2>
                <p>Heartbeat only · <strong>{{ $counter['state'] }}</strong> · {{ $counter['reason'] }}</p>
                <dl class="grid gap-2 text-sm sm:grid-cols-2">
                    <div><dt>Agent version</dt><dd>{{ $counter['agent_version'] ?? 'No Data' }}</dd></div>
                    <div><dt>Last signal</dt><dd>{{ $counter['last_signal_at'] ?? 'No Data' }}</dd></div>
                    <div><dt>Assigned receipt printer</dt><dd>{{ $counter['assigned_receipt_printer'] ?? 'No Data' }}</dd></div>
                    <div><dt>Reported printers</dt><dd>{{ $counter['reported_printer_count'] }} · {{ $counter['printers_reported_at'] ?? 'No Data' }}</dd></div>
                    <div class="sm:col-span-2"><dt>Last print attempt in range</dt><dd>
                        @if($counter['last_print_attempt'])
                            {{ $counter['last_print_attempt']['status'] }} · {{ $counter['last_print_attempt']['at'] }} · attempts {{ $counter['last_print_attempt']['attempts'] }} · {{ $counter['last_print_attempt']['target_printer'] ?? 'target unavailable' }}
                        @else
                            No Data
                        @endif
                    </dd></div>
                </dl>
                <p class="text-sm">Saved printer and job evidence does not prove physical paper output.</p>
            </section>
        @endif

        <section class="space-y-3" aria-labelledby="stored-evidence-heading">
            <h2 id="stored-evidence-heading" class="text-lg font-semibold">Stored evidence</h2>
            <p class="text-sm">Counts reflect records retained in the selected scope. Collection history may be incomplete.</p>
            <div class="grid gap-3 sm:grid-cols-2">
                @foreach($report['measurements'] as $check)
                    <article class="rounded-lg border p-4">
                        <h3 class="font-semibold">{{ $check['label'] }}</h3>
                        <dl class="text-sm">
                            <dt class="sr-only">Measurement</dt>
                            <dd>{{ $check['state'] }} @if($check['count'] !== null) · {{ number_format($check['count']) }} retained records @endif</dd>
                            <dt class="sr-only">Latest evidence</dt>
                            <dd>Latest evidence {{ $check['latest_evidence'] ?? 'unavailable' }}</dd>
                            <dt class="sr-only">Collection observation</dt>
                            <dd>Collection observation {{ $check['observation_state'] }} @if($check['observed_at']) · {{ $check['observed_at'] }} @endif</dd>
                        </dl>
                    </article>
                @endforeach
            </div>
        </section>

        @if($report['local'])
            @php($local = $report['local'])
            <section class="space-y-2 rounded-lg border p-4" aria-labelledby="local-ledger-heading">
                <h2 id="local-ledger-heading" class="text-lg font-semibold">Local collections</h2>
                <p class="text-sm">{{ $local['coverage']['status'] === 'UNAVAILABLE' ? 'Missing. ' : '' }}{{ $local['coverage']['reason'] }}</p>
                @if(isset($local['payments']))
                    <dl class="grid gap-2 text-sm sm:grid-cols-2">
                        <div><dt>Receipts</dt><dd>{{ number_format($local['payments']['receipt_count']) }}</dd></div>
                        <div><dt>Collected</dt><dd>PKR {{ number_format($local['payments']['collected_paisa'] / 100, 2) }}</dd></div>
                        <div><dt>Billed principal</dt><dd>PKR {{ number_format($local['billing']['principal_paisa'] / 100, 2) }}</dd></div>
                        <div><dt>Outstanding through {{ $local['balances']['as_of_date'] }}</dt><dd>{{ $local['balances']['outstanding_paisa'] === null ? 'Unknown' : 'PKR '.number_format($local['balances']['outstanding_paisa'] / 100, 2) }}</dd></div>
                        <div><dt>Saved closings</dt><dd>{{ number_format($local['closings']['snapshot_count']) }} · {{ $local['closings']['latest_closed_at'] ?? 'No saved closing' }}</dd></div>
                        <div><dt>Saved closing cash</dt><dd>{{ $local['closings']['cash_paisa'] === null ? 'Unavailable' : 'PKR '.number_format($local['closings']['cash_paisa'] / 100, 2) }}</dd></div>
                    </dl>
                @endif
            </section>
        @endif

        @if($report['fiscal'])
            @php($fiscal = $report['fiscal'])
            <section class="space-y-2 rounded-lg border p-4" aria-labelledby="receipt-fiscal-heading">
                <h2 id="receipt-fiscal-heading" class="text-lg font-semibold">Stored fiscal status for receipts</h2>
                <p class="text-sm">{{ $fiscal['state'] }} @if($fiscal['total'] !== null) · {{ count($fiscal['receipts']) }} of {{ number_format($fiscal['total']) }} receipts shown @endif</p>
                @if($fiscal['receipts'])
                    <ul class="divide-y text-sm">
                        @foreach($fiscal['receipts'] as $receipt)
                            <li class="flex flex-wrap justify-between gap-x-4 gap-y-1 py-2">
                                <span>Receipt #{{ $receipt['id'] }} · {{ $receipt['at'] }}</span>
                                <span>{{ $receipt['status'] }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        @endif

        @if($report['erp'])
            <section class="space-y-2 rounded-lg border p-4">
                <h2 class="text-lg font-semibold">ERP module activity</h2>
                <p>{{ $report['erp']['state'] }} · {{ $report['erp']['message'] }}</p>
                <p class="text-sm">Healthcare diagnostics · Not applicable</p>
                @if(isset($report['erp']['fees']))
                    <p class="text-sm">School ERP fee receipts {{ number_format($report['erp']['fees']['receipt_count']) }}</p>
                @endif
            </section>
        @endif
    </div>
</x-admin-layout>
