<x-admin-layout>
<div class="tn-live-ops p-4 sm:p-6 max-w-7xl mx-auto">
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-white">Live Ops</h1>
        <p class="text-sm text-gray-400 mt-1">Company diagnostics and operational reports. Supported remediation requires owner approval.</p>
    </div>

    <form class="mb-6 rounded-xl border border-gray-700 bg-gray-900 p-4 text-sm text-gray-200" method="post" action="{{ route('saas.admin.live-ops.diagnose') }}">
        @csrf
        <input type="hidden" name="operation" value="DAILY_OPS">
        <h2 class="mb-2 font-semibold">Daily Ops · company activity and system health</h2>
        <label>From <input class="bg-gray-950" type="date" required name="date_from" value="{{ now('Asia/Karachi')->toDateString() }}"></label>
        <label>Through <input class="bg-gray-950" type="date" required name="date_to" value="{{ now('Asia/Karachi')->toDateString() }}"></label>
        <button class="rounded bg-indigo-600 px-3 py-2 text-white">Run Daily Ops</button>
    </form>

    @if(session('success'))
        <div class="mb-4 rounded-lg border border-emerald-800 bg-emerald-950/40 px-4 py-3 text-sm text-emerald-300">{{ session('success') }}</div>
    @endif
    @if(session('error'))
        <div class="mb-4 rounded-lg border border-red-800 bg-red-950/40 px-4 py-3 text-sm text-red-300">{{ session('error') }}</div>
    @endif

    <div class="grid lg:grid-cols-2 gap-6 mb-8">
        <div class="bg-gray-900 border border-gray-800 rounded-xl p-4">
            <h2 class="text-sm font-semibold text-white mb-3">Company search</h2>
            <p class="text-[11px] text-gray-500 mb-3">Find a company across products and open its available operational report.</p>
            <form method="get" action="{{ route('saas.admin.live-ops') }}" class="grid grid-cols-1 sm:grid-cols-3 gap-2 mb-3">
                @foreach(($dates ?? []) as $key => $value)
                    <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                @endforeach
                <input type="text" name="search" aria-label="Company search" value="{{ $search ?? $q }}" placeholder="Search name, NTN, owner, Company ID, account code…" class="w-full rounded-lg bg-gray-950 border border-gray-700 text-sm text-white px-3 py-2">
                <select name="status" aria-label="Company status" class="rounded-lg bg-gray-950 border border-gray-700 text-sm text-white px-3 py-2">
                    <option value="">All statuses</option>
                    <option value="approved" @selected(($status ?? '') === 'approved')>Approved</option>
                    <option value="pending" @selected(($status ?? '') === 'pending')>Pending</option>
                    <option value="suspended" @selected(($status ?? '') === 'suspended')>Suspended</option>
                </select>
                <select name="product" aria-label="Product" class="rounded-lg bg-gray-950 border border-gray-700 text-sm text-white px-3 py-2">
                    <option value="">All products</option>
                    @foreach(\App\Support\ProductCatalog::TYPES as $type)
                        <option value="{{ $type }}" @selected($product === $type)>{{ \App\Support\ProductCatalog::label($type) }}</option>
                    @endforeach
                </select>
                <button class="sm:col-span-3 px-3 py-2 rounded-lg bg-indigo-600 text-white text-sm">Search</button>
            </form>
            <ul class="space-y-2 text-sm">
                @forelse($companies as $c)
                    <li class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-800 pb-2">
                        <div>
                            <span class="text-white">{{ $c->name }}</span>
                            @if($c->product_company_id ?? null)<span class="font-mono text-gray-200">{{ $c->product_company_id }}</span>@endif
                            <span class="text-gray-500">#{{ $c->id }}</span>
                            @if($c->account_code)<span class="text-gray-600">{{ $c->account_code }}</span>@endif
                            @if($c->status)<span class="text-[10px] uppercase text-gray-500">{{ $c->status }}</span>@endif
                        </div>
                        @php
                            $productType = \App\Support\ProductCatalog::normalize($c->product_type);
                            [$reportUrl, $reportLabel] = match ($productType) {
                                'pos' => [route('saas.admin.live-ops.company', $c->id), 'PRA diagnostic'],
                                'fbrpos' => [route('saas.admin.live-ops.fbr-reconciliation', $c->id), 'FBR reconciliation'],
                                'di' => [route('saas.admin.dashboard.detail', ['metric' => 'di_invoices', 'company_id' => $c->id]), 'DI invoice report'],
                                \App\Support\ProductCatalog::ERPS => [route('saas.admin.live-ops.erp-company', $c->id), 'ERP activity and billing'],
                                default => [route('saas.admin.companies.show', $c->id), 'Company details'],
                            };
                        @endphp
                        <div class="flex flex-wrap gap-x-3 gap-y-1">
                            @if($productType !== null)
                                <a href="{{ route('saas.admin.live-ops.product-company', ['id' => $c->id, 'product' => $productType] + ($dates ?? [])) }}" class="text-indigo-300 hover:underline">Product diagnostics</a>
                            @endif
                            <a href="{{ $reportUrl }}" class="text-indigo-400 hover:underline">{{ $reportLabel }}</a>
                        </div>
                    </li>
                @empty
                    <li class="text-gray-500">{{ ($search ?? $q ?? '') === '' && ($status ?? '') === '' && $product === null ? 'Enter a search term or choose a filter.' : 'No matching companies.' }}</li>
                @endforelse
            </ul>
            @if($companies instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator)
                <p class="text-gray-300">{{ $companies->total() }} matching companies</p>
                {{ $companies->links() }}
            @endif
        </div>

        <div class="bg-gray-900 border border-gray-800 rounded-xl p-4">
            <h2 class="text-sm font-semibold text-white mb-3">Run diagnostic</h2>
            <p class="text-[11px] text-gray-500 mb-3"><strong>DAILY_OPS</strong> is the all-company daily report (no company id). <strong>SERVER_HEALTH</strong> is host/app/DB/queue only. Company-scoped ops (<code>COMPANY_HEALTH</code>, <code>COMPANY_DIAGNOSTIC</code>, <code>PRINTER_HEALTH</code>) still need a company. <code>INVOICE_DIAGNOSTIC</code> also needs the exact POS invoice number and returns a redacted saved-calculation proof. Dual ops (<code>ERROR_SUMMARY</code>, <code>PRA_HEALTH</code>, <code>AGENT_HEALTH</code>, <code>BILLING_SUMMARY</code>) are fleet-wide when company is blank.</p>
            <form method="post" action="{{ route('saas.admin.live-ops.diagnose') }}" class="space-y-3">
                @csrf
                <div>
                    <label class="block text-xs text-gray-500 mb-1">Operation</label>
                    <select name="operation" class="w-full rounded-lg bg-gray-950 border border-gray-700 text-sm text-white px-3 py-2">
                        @foreach($operations as $op)
                            <option value="{{ $op }}" @selected($op === 'DAILY_OPS')>{{ $op }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="grid grid-cols-2 gap-2">
                    <div>
                        <label class="block text-xs text-gray-500 mb-1">Internal company ID</label>
                        <input type="number" name="company_id" class="w-full rounded-lg bg-gray-950 border border-gray-700 text-sm text-white px-3 py-2">
                    </div>
                    <div>
                        <label class="block text-xs text-gray-500 mb-1">Company name</label>
                        <input type="text" name="company_name" class="w-full rounded-lg bg-gray-950 border border-gray-700 text-sm text-white px-3 py-2">
                    </div>
                </div>
                <div>
                    <label class="block text-xs text-gray-500 mb-1">Exact POS invoice number (invoice diagnostic only)</label>
                    <input type="text" name="invoice_reference" maxlength="80" placeholder="e.g. P2240" class="w-full rounded-lg bg-gray-950 border border-gray-700 text-sm text-white px-3 py-2">
                </div>
                <div class="grid grid-cols-2 gap-2">
                    <div>
                        <label class="block text-xs text-gray-500 mb-1">Date from</label>
                        <input type="date" name="date_from" class="w-full rounded-lg bg-gray-950 border border-gray-700 text-sm text-white px-3 py-2">
                    </div>
                    <div>
                        <label class="block text-xs text-gray-500 mb-1">Date to</label>
                        <input type="date" name="date_to" class="w-full rounded-lg bg-gray-950 border border-gray-700 text-sm text-white px-3 py-2">
                    </div>
                </div>
                <button class="px-3 py-2 rounded-lg bg-indigo-600 text-white text-sm">Run (read-only)</button>
            </form>
        </div>
    </div>

    <div class="bg-gray-900 border border-gray-800 rounded-xl p-4 mb-8">
        <h2 class="text-sm font-semibold text-white mb-3">Propose remediation (does not execute)</h2>
        <form method="post" action="{{ route('saas.admin.live-ops.propose') }}" class="grid md:grid-cols-2 gap-3">
            @csrf
            <div>
                <label class="block text-xs text-gray-500 mb-1">Action</label>
                <select name="action" class="w-full rounded-lg bg-gray-950 border border-gray-700 text-sm text-white px-3 py-2">
                    @foreach($actions as $a)
                        <option value="{{ $a }}">{{ $a }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-xs text-gray-500 mb-1">Internal company ID</label>
                <input type="number" name="company_id" required class="w-full rounded-lg bg-gray-950 border border-gray-700 text-sm text-white px-3 py-2">
            </div>
            <div class="md:col-span-2">
                <label class="block text-xs text-gray-500 mb-1">Parameters JSON</label>
                <textarea name="parameters_json" rows="3" placeholder='{"printer":"XP-80","transaction_id":123,"command_type":"RESYNC"}' class="w-full rounded-lg bg-gray-950 border border-gray-700 text-sm text-white px-3 py-2 font-mono"></textarea>
            </div>
            <div class="md:col-span-2">
                <label class="block text-xs text-gray-500 mb-1">Proposal</label>
                <input type="text" name="proposal" class="w-full rounded-lg bg-gray-950 border border-gray-700 text-sm text-white px-3 py-2">
            </div>
            <div>
                <button class="px-3 py-2 rounded-lg bg-amber-600 text-white text-sm">Propose</button>
            </div>
        </form>
        <p class="text-xs text-gray-500 mt-2">Approval phrase required later: <code class="text-gray-400">{{ $approvalPhrase }}</code>. High-risk actions are rejected.</p>
    </div>

    <div class="grid lg:grid-cols-2 gap-6">
        <div class="bg-gray-900 border border-gray-800 rounded-xl p-4">
            <h2 class="text-sm font-semibold text-white mb-3">Recent diagnostics</h2>
            <ul class="space-y-2 text-xs text-gray-300">
                @forelse($recentReports as $r)
                    <li><a class="underline" href="{{ route('saas.admin.live-ops.retained',$r->id) }}">#{{ $r->id }} {{ $r->operation }}</a> company={{ $r->company_id ?? '-' }} <span class="text-gray-500">{{ $r->created_at }}</span></li>
                @empty
                    @if(data_get($historyCoverage, 'reports.omitted') === null)
                        <li class="text-amber-300">History unavailable. The number of records is unknown.</li>
                    @else
                        <li class="text-gray-500">No diagnostic reports yet. Run a diagnostic to see its result here.</li>
                    @endif
                @endforelse
                @if(data_get($historyCoverage, 'reports.omitted'))
                    <li data-history-coverage="reports" class="text-amber-300">Earlier diagnostic reports omitted. Showing the latest {{ data_get($historyCoverage, 'reports.shown') }} retained records.</li>
                @endif
            </ul>
        </div>
        <div class="bg-gray-900 border border-gray-800 rounded-xl p-4">
            <h2 class="text-sm font-semibold text-white mb-3">Recent remediations</h2>
            <ul class="space-y-2 text-xs text-gray-300">
                @forelse($recentRemediations as $r)
                    <li>
                        <a href="{{ route('saas.admin.live-ops.remediation', $r->action_id) }}" class="text-indigo-400 hover:underline">{{ $r->action_id }}</a>
                        {{ $r->action }} {{ $r->status }} company={{ $r->company_id }}
                    </li>
                @empty
                    @if(data_get($historyCoverage, 'remediations.omitted') === null)
                        <li class="text-amber-300">History unavailable. The number of records is unknown.</li>
                    @else
                        <li class="text-gray-500">No remediation requests yet. Proposed actions will appear here before approval.</li>
                    @endif
                @endforelse
                @if(data_get($historyCoverage, 'remediations.omitted'))
                    <li data-history-coverage="remediations" class="text-amber-300">Earlier remediation requests omitted. Showing the latest {{ data_get($historyCoverage, 'remediations.shown') }} retained records.</li>
                @endif
            </ul>
        </div>
        <div class="bg-gray-900 border border-gray-800 rounded-xl p-4">
            <h2 class="text-sm font-semibold text-white mb-3">Agent commands</h2>
            <ul class="space-y-2 text-xs text-gray-300">
                @forelse($recentCommands as $c)
                    <li>{{ $c->command_type }} {{ $c->status }} company={{ $c->company_id }}</li>
                @empty
                    @if(data_get($historyCoverage, 'commands.omitted') === null)
                        <li class="text-amber-300">History unavailable. The number of records is unknown.</li>
                    @else
                        <li class="text-gray-500">No agent commands yet. Commands will appear here when requested.</li>
                    @endif
                @endforelse
                @if(data_get($historyCoverage, 'commands.omitted'))
                    <li data-history-coverage="commands" class="text-amber-300">Earlier agent commands omitted. Showing the latest {{ data_get($historyCoverage, 'commands.shown') }} retained records.</li>
                @endif
            </ul>
        </div>
        <div class="bg-gray-900 border border-gray-800 rounded-xl p-4">
            <h2 class="text-sm font-semibold text-white mb-3">Audit trail</h2>
            <ul class="space-y-2 text-xs text-gray-300">
                @forelse($recentAudit as $a)
                    <li>{{ $a->event_type }} {{ $a->operation }} <span class="text-gray-500">{{ $a->created_at }}</span></li>
                @empty
                    @if(data_get($historyCoverage, 'audit.omitted') === null)
                        <li class="text-amber-300">History unavailable. The number of records is unknown.</li>
                    @else
                        <li class="text-gray-500">No audit events yet. Live Ops activity will appear here.</li>
                    @endif
                @endforelse
                @if(data_get($historyCoverage, 'audit.omitted'))
                    <li data-history-coverage="audit" class="text-amber-300">Earlier audit events omitted. Showing the latest {{ data_get($historyCoverage, 'audit.shown') }} retained records.</li>
                @endif
            </ul>
        </div>
    </div>
</div>
</x-admin-layout>
