<x-admin-layout>
<div class="tn-content-rail p-4 sm:p-6" x-data="{ showDeleteModal: false }">
    <div class="flex flex-wrap items-center gap-3 mb-6">
        <a href="{{ route('saas.admin.companies') }}" class="text-gray-500 dark:text-gray-400 hover:text-indigo-400 transition text-sm">&larr; Back</a>
        <h1 class="text-2xl font-bold text-white min-w-0 break-words">{{ $company->name }}</h1>
        @if($isSuperAdmin && $company->product_type === 'pos')
            @include('saas-admin.companies.reporting-controls')
        @endif
        @php
            $sc = ['approved' => 'bg-emerald-100 text-emerald-900', 'active' => 'bg-emerald-100 text-emerald-900', 'pending' => 'bg-amber-100 text-amber-900', 'suspended' => 'bg-red-100 text-red-900', 'rejected' => 'bg-gray-200 text-gray-900'];
            // Product label + colour come from the catalogue: a hand-written
            // map here used to leave a new product line grey and unnamed.
            $erpsVertical = \App\Support\NestErps::verticalOf($company);
            $isErpWorkspace = \App\Support\NestErps::isProductType($company->product_type);
        @endphp
        @if($canManageBilling)
            <a class="text-sm text-indigo-400 underline" href="{{ route('saas.admin.companies.package-receipts', $company->id) }}">Package receipts</a>
            @if(!$company->trashed() && $company->product_type === 'pos'
                && \App\Services\PosAddonService::isPraCompany($company)
                && \App\Services\HistoricalPosFederalAddon::available())
                <a class="tn-admin-action rounded-lg px-3 py-2 text-sm font-semibold" href="{{ route('saas.admin.companies.historical-federal-addon', $company->id) }}">Historical federal add-on</a>
            @endif
        @endif
        @if($canReviewWebsiteClient)
            <a class="tn-website-client-action" href="{{ route('saas.admin.website-clients.create', ['company' => $company->id]) }}">Review for Our Clients</a>
        @endif
        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium {{ $sc[$company->status] ?? 'bg-gray-800 text-gray-400' }}">{{ $company->status }}</span>
        <span class="inline-flex items-center px-2 py-0.5 rounded text-[10px] font-bold uppercase {{ \App\Support\ProductCatalog::chipClass($company->product_type) }}">{{ \App\Support\ProductCatalog::label($company->product_type, $erpsVertical) }}</span>
        @if(!$company->trashed())
        @if($canManageCompanyLifecycle)
        <div class="w-full sm:w-auto sm:ml-auto flex flex-wrap items-center gap-2">
            @if($isSuperAdmin && ($company->company_status ?? null) === 'active')
            <form method="POST" action="{{ route('saas.admin.companies.impersonate', $company->id) }}" onsubmit="return confirm('Open this company in VIEW-ONLY mode? You will see their panel exactly as they do, but cannot make any changes.');">
                @csrf
                <input type="hidden" name="mode" value="view">
                <button type="submit" class="flex items-center gap-1.5 px-3 py-1.5 bg-amber-100 hover:bg-amber-200 text-amber-900 text-xs font-semibold rounded-lg transition border border-amber-500">
                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                    View as Company
                </button>
            </form>
            <form method="POST" action="{{ route('saas.admin.companies.impersonate', $company->id) }}"
                  class="flex flex-wrap items-center gap-2">
                @csrf
                <input type="hidden" name="mode" value="full">
                <p id="manage-company-warning" class="max-w-xs rounded-md bg-amber-100 px-2 py-1 text-xs text-amber-950">
                    <strong>Full Access.</strong> Changes to invoices and settings, and live FBR or PRA submissions, are real.
                </p>
                <button type="submit" aria-describedby="manage-company-warning"
                        class="flex items-center gap-1.5 px-3 py-1.5 bg-red-100 hover:bg-red-200 text-red-900 text-xs font-semibold rounded-lg transition border border-red-500">
                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"/></svg>
                    Manage as Company
                </button>
            </form>
            @endif
            <a href="{{ route('saas.admin.companies.edit', $company->id) }}" class="flex items-center gap-1.5 px-3 py-1.5 bg-indigo-100 hover:bg-indigo-200 text-indigo-900 text-xs font-semibold rounded-lg transition border border-indigo-500">
                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                Edit Profile
            </a>
        </div>
        @endif
        @endif
    </div>

    @if($errors->any())
    <div role="alert" class="mb-4 rounded-lg bg-red-100 text-red-900 p-4">{{ $errors->first() }}</div>
    @endif
    @include('saas-admin.companies.partials.account-overview')
    @php
        $artworkEnvironment = auth('admin')->user()?->isSuperAdmin()
            ? \App\Services\TaxNestConnect\ReceiptBrand::workspaceEnvironment()
            : null;
    @endphp
    @if ($artworkEnvironment && !\App\Services\TaxNestConnect\ConnectOwner::delegatedSession()
        && \App\Services\TaxNestConnect\ReceiptBrand::workspaceEntitled($company, $artworkEnvironment))
        <section><h2>Connect {{ $artworkEnvironment === 'sandbox' ? 'sandbox ' : '' }}receipt artwork</h2>
            @foreach ($company->branches()->where('is_active', true)->orderBy('name')->get(['id', 'name']) as $brandBranch)
                <p><a class="underline" href="{{ route('connect.receipt-brand.admin.review', [$company->id, $brandBranch->id]) }}">Review artwork for {{ $brandBranch->name }}</a></p>
            @endforeach
        </section>
    @endif

    <div class="grid grid-cols-1 md:grid-cols-2 gap-6 mb-6">
        <div class="bg-gray-900 border border-gray-800 rounded-xl p-5">
            <h3 class="text-sm font-semibold text-white mb-3">Company Details</h3>
@if($isSuperAdmin && $company->product_type === 'pos')
<div class="text-xs flex flex-wrap gap-2"><a class="text-teal-500 underline" href="{{ route('saas.admin.companies.ims-fee-review', $company->id) }}">FBR POS fee review</a>
    @php
        $imsOutlets = \App\Services\PosImsOutlet::inventory((int) $company->id);
    @endphp
    @if($imsOutlets['operating'] !== null)
        <span>Operating outlets: {{ $imsOutlets['operating'] }} · Additional branches: {{ $imsOutlets['additional'] }}</span>
    @endif
</div>
<div class="text-xs flex flex-wrap gap-2"><a class="text-teal-500 underline" href="{{ route('saas.admin.local-bill-records', $company->id) }}">SaaS local bill records &amp; retention</a></div>
@endif
            <div class="space-y-2 text-sm">
                @unless($company->product_company_id ?? null)
                    <div class="flex justify-between gap-2"><span class="text-gray-400">Company ID</span><span class="text-white tabular-nums">{{ $company->id }}</span></div>
                @endunless
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Name</span><span class="text-white font-medium text-right min-w-0 break-words">{{ $company->name }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Owner</span><span class="text-white text-right min-w-0 break-words">{{ $company->owner_name ?? '—' }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">NTN</span><span class="text-white text-right min-w-0 break-all">{{ $company->ntn ?? '—' }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">CNIC</span><span class="text-white text-right min-w-0 break-all">{{ $company->cnic ?? '—' }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Email</span><span class="text-white text-right min-w-0 break-all">{{ $company->email ?? '—' }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Phone</span><span class="text-white text-right min-w-0 break-all">{{ $company->phone ?? '—' }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">City</span><span class="text-white text-right min-w-0 break-words">{{ $company->city ?? '—' }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Address</span><span class="text-white text-right min-w-0 break-words">{{ $company->address ?? '—' }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Province</span><span class="text-white text-right min-w-0 break-words">{{ $company->province ?? '—' }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Franchise</span><span class="text-white text-right min-w-0 break-words">{{ $company->franchise->name ?? 'None' }}</span></div>
                @if($company->product_company_id ?? null)
                    <div class="flex justify-between gap-2"><span class="text-gray-400">Company ID</span><span class="font-mono font-semibold text-white">{{ $company->product_company_id }}</span></div>
                @endif
                @if($company->account_code ?? null)
                    <div class="flex justify-between gap-2"><span class="text-gray-400">Legacy account code</span><span class="font-mono text-white">{{ $company->account_code }}</span></div>
                @endif
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Created</span><span class="text-white text-right min-w-0">{{ $company->created_at->format('d M Y, h:i A') }}</span></div>
            </div>
        </div>

        <div class="bg-gray-900 border border-gray-800 rounded-xl p-5">
            <h3 class="text-sm font-semibold text-white mb-3">
                @if($company->product_type === 'di') FBR Integration
                @elseif($company->product_type === 'fbrpos') FBR POS Integration
                @elseif($isErpWorkspace) ERP Workspace
                @else PRA Integration
                @endif
            </h3>
            <div class="space-y-2 text-sm">
                @if($company->product_type === 'di')
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">FBR Environment</span><span class="text-white text-right min-w-0 break-words">{{ ucfirst($company->fbr_environment ?? 'N/A') }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">FBR Reg No</span><span class="text-white text-right min-w-0 break-all">{{ $company->fbr_registration_no ?? '—' }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">FBR Business</span><span class="text-white text-right min-w-0 break-words">{{ $company->fbr_business_name ?? '—' }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Token Expiry</span><span class="text-white text-right min-w-0">{{ $company->token_expiry_date ? $company->token_expiry_date->format('d M Y') : '—' }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Connection</span>
                    <span class="inline-flex items-center px-2 py-0.5 rounded text-xs {{ $company->fbr_connection_status === 'connected' ? 'bg-emerald-900/30 text-emerald-400' : 'bg-gray-800 text-gray-400' }}">{{ $company->fbr_connection_status ?? 'N/A' }}</span>
                </div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Last Submission</span><span class="text-white text-right min-w-0">{{ $company->last_successful_submission ? $company->last_successful_submission->format('d M Y h:i A') : '—' }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Invoice Prefix</span><span class="text-white text-right min-w-0 break-all">{{ $company->invoice_number_prefix ?? '—' }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Compliance Score</span><span class="text-white text-right min-w-0">{{ $company->compliance_score ?? '—' }}%</span></div>
                @elseif($company->product_type === 'fbrpos')
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">FBR POS Environment</span><span class="text-white text-right min-w-0 break-words">{{ ucfirst($company->fbr_pos_environment ?? 'N/A') }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">FBR POS ID</span><span class="text-white text-right min-w-0 break-all">{{ $company->fbr_pos_id ?? '—' }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">FBR Reporting</span>
                    <span class="inline-flex items-center px-2 py-0.5 rounded text-xs {{ $company->fbr_reporting_enabled ? 'bg-emerald-900/30 text-emerald-400' : 'bg-gray-800 text-gray-400' }}">{{ $company->fbr_reporting_enabled ? 'Enabled' : 'Disabled' }}</span>
                </div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">FBR POS Module</span>
                    <span class="inline-flex items-center px-2 py-0.5 rounded text-xs {{ $company->fbr_pos_enabled ? 'bg-emerald-900/30 text-emerald-400' : 'bg-gray-800 text-gray-400' }}">{{ $company->fbr_pos_enabled ? 'Enabled' : 'Disabled' }}</span>
                </div>
                <a href="{{ route('saas.admin.live-ops.fbr-reconciliation', $company->id) }}"
                   class="mt-3 flex items-center justify-between gap-3 rounded-lg border border-indigo-800/70 bg-indigo-900/20 px-3 py-2 text-xs text-indigo-300 hover:bg-indigo-900/40">
                    <span>
                        <span class="block font-semibold text-indigo-200">FBR reconciliation</span>
                        <span class="block text-indigo-300/70">Read-only local IMS vs central evidence</span>
                    </span>
                    <span aria-hidden="true">→</span>
                </a>
                @elseif($isErpWorkspace)
                @php
                    $erpSubscription = $accountOverview['current'];
                    $erpPlan = $erpSubscription?->entitlementPlan();
                    $demoExpiry = ($erpPlan?->features['erp_demo_access'] ?? false) === true
                        ? $erpSubscription->trial_ends_at
                        : null;
                @endphp
                <div class="flex justify-between gap-2 min-w-0">
                    <span class="text-gray-400 shrink-0">Workspace sign-in</span>
                    <a class="text-indigo-400 underline font-semibold text-right min-w-0 break-words" href="{{ \App\Support\NestErps::loginPath($erpsVertical) }}">
                        Open {{ \App\Support\NestErps::verticalLabel($erpsVertical) }} sign-in
                    </a>
                </div>
                @if($demoExpiry)
                <div class="flex justify-between gap-2 min-w-0">
                    <span class="text-gray-400 shrink-0">Recorded demo expiry</span>
                    <time class="text-white text-right min-w-0 break-words" datetime="{{ $demoExpiry->toIso8601String() }}">{{ $demoExpiry->format('d M Y, H:i T') }}</time>
                </div>
                @endif
                @else
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">PRA Environment</span><span class="text-white text-right min-w-0 break-words">{{ ucfirst($company->pra_environment ?? 'N/A') }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">POS ID</span><span class="text-white text-right min-w-0 break-all">{{ $company->pra_pos_id ?? '—' }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">PRA Reporting</span>
                    <span class="inline-flex items-center px-2 py-0.5 rounded text-xs {{ $company->pra_reporting_enabled ? 'bg-emerald-900/30 text-emerald-400' : 'bg-gray-800 text-gray-400' }}">{{ $company->pra_reporting_enabled ? 'Enabled' : 'Disabled' }}</span>
                </div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Inventory</span>
                    <span class="inline-flex items-center px-2 py-0.5 rounded text-xs {{ $company->inventory_enabled ? 'bg-emerald-900/30 text-emerald-400' : 'bg-gray-800 text-gray-400' }}">{{ $company->inventory_enabled ? 'Enabled' : 'Disabled' }}</span>
                </div>
                @php
                    // Canonical liveness check (Task 1062) — one verdict everywhere.
                    $praAgentOnline = $company->agentOnline();
                    // Version vs latest release (cached 10 min) + last self-update attempt.
                    $__agentRelease = \App\Http\Controllers\AgentManagementController::latestReleaseInfo();
                    $__agentReleaseAvailable = (bool) ($__agentRelease['available'] ?? false);
                    $__latestAgentTag = $__agentReleaseAvailable ? ($__agentRelease['tag'] ?? null) : null;
                    $__latestAgentVer = ($__latestAgentTag && preg_match('/^v?(\d{1,2})\.(\d+)\.(\d+)$/', $__latestAgentTag, $__lm))
                        ? "{$__lm[1]}.{$__lm[2]}.{$__lm[3]}" : null;
                    $__agentOutdated = $__latestAgentVer && $company->agent_version
                        && version_compare($company->agent_version, $__latestAgentVer, '<');
                    $__updateStuck = $__agentOutdated && !empty($company->agent_update_error ?? null);
                    $__agentDiagnostics = is_array($company->pos_printer_settings ?? null)
                        ? ($company->pos_printer_settings['agent_diagnostics'] ?? null) : null;
                @endphp
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Desktop Agent</span>
                    <span class="inline-flex items-center px-2 py-0.5 rounded text-xs text-right min-w-0 break-words {{ $praAgentOnline ? 'bg-emerald-900/30 text-emerald-400' : 'bg-gray-800 text-gray-400' }}">
                        {{ $praAgentOnline ? 'Online' : ($company->agent_last_seen ? 'Offline' : 'Never connected') }}{{ $company->agent_version ? ' · v' . $company->agent_version : '' }}
                    </span>
                </div>
                @if(!$__agentReleaseAvailable)
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Agent Release</span>
                    <span class="inline-flex items-center px-2 py-0.5 rounded text-xs text-right min-w-0 break-words bg-amber-900/30 text-amber-400" data-agent-release-unavailable>
                        Verification unavailable · self-update safely paused
                    </span>
                </div>
                @endif
                @if(is_array($__agentDiagnostics))
                @php
                    $__printerDiag = is_array($__agentDiagnostics['printer'] ?? null) ? $__agentDiagnostics['printer'] : [];
                    $__fiscalDiag = is_array($__agentDiagnostics['fiscal_connectivity'] ?? null) ? $__agentDiagnostics['fiscal_connectivity'] : [];
                    $__queueDiag = is_array($__agentDiagnostics['queue'] ?? null) ? $__agentDiagnostics['queue'] : [];
                    $__fiscalState = $__fiscalDiag['state'] ?? 'unknown';
                @endphp
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Printer Health</span>
                    <span class="text-white text-right text-xs min-w-0 break-words">
                        {{ !empty($__printerDiag['healthy']) ? 'Healthy' : 'Needs attention' }} · {{ (int) ($__printerDiag['printers_reported'] ?? 0) }} discovered
                    </span>
                </div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Fiscal Connectivity</span>
                    <span class="text-right text-xs min-w-0 break-words {{ $__fiscalState === 'reachable' ? 'text-emerald-400' : ($__fiscalState === 'unreachable' ? 'text-red-400' : 'text-gray-300') }}">
                        {{ $__fiscalState === 'reachable' ? 'Reachable' : ($__fiscalState === 'unreachable' ? 'Unreachable' : 'Not checked') }}
                    </span>
                </div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Callback Queue</span>
                    <span class="text-white text-right text-xs min-w-0 break-words">
                        {{ (int) ($__queueDiag['pending_callbacks'] ?? 0) }} waiting{{ !empty($__queueDiag['last_sync_at']) ? ' · last sync ' . \Carbon\Carbon::parse($__queueDiag['last_sync_at'])->diffForHumans() : '' }}
                    </span>
                </div>
                @endif
                @if($company->agent_version && $__latestAgentVer)
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Agent Version</span>
                    <span class="inline-flex items-center px-2 py-0.5 rounded text-xs text-right min-w-0 break-words {{ $__agentOutdated ? ($__updateStuck ? 'bg-red-900/30 text-red-400' : 'bg-amber-900/30 text-amber-400') : 'bg-emerald-900/30 text-emerald-400' }}">
                        @if(!$__agentOutdated)
                            Up to date (v{{ $company->agent_version }})
                        @elseif($__updateStuck)
                            UPDATE STUCK · v{{ $company->agent_version }} → v{{ $__latestAgentVer }}
                        @else
                            Outdated · v{{ $company->agent_version }} (latest v{{ $__latestAgentVer }})
                        @endif
                    </span>
                </div>
                @endif
                @if($__agentOutdated && ($company->agent_update_target ?? null))
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Last Update Attempt</span>
                    <span class="text-right min-w-0 break-words text-xs {{ $company->agent_update_error ? 'text-red-400' : 'text-gray-300' }}">
                        v{{ $company->agent_update_target }}{{ $company->agent_update_stage ? ' · ' . $company->agent_update_stage : '' }}{{ $company->agent_update_at ? ' · ' . $company->agent_update_at->diffForHumans() : '' }}
                        @if($company->agent_update_error)
                            <br>{{ \Illuminate\Support\Str::limit($company->agent_update_error, 140) }}
                        @endif
                    </span>
                </div>
                @endif
                @if(!is_null($company->agent_offline_mode))
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Offline Mode</span>
                    <span class="inline-flex items-center px-2 py-0.5 rounded text-xs text-right min-w-0 break-words {{ $company->agent_offline_mode ? 'bg-emerald-900/30 text-emerald-400' : 'bg-gray-800 text-gray-400' }}">
                        @if($company->agent_offline_mode)
                            ON · Snapshot {{ $company->agent_snapshot_at ? $company->agent_snapshot_at->diffForHumans() : 'not captured' }}
                        @else
                            OFF
                        @endif
                    </span>
                </div>
                @endif
                @endif
            </div>
        </div>
    </div>

    {{-- ============================================================
         LOGIN CREDENTIALS — main company admin account. Passwords are
         one-way hashed (bcrypt) and can NEVER be displayed; the super
         admin can only set a NEW password here. Audit-logged.
         ============================================================ --}}
    <div class="bg-gray-900 border border-gray-800 rounded-xl p-5 mb-6" x-data="{ showPw: false }">
        <div class="flex items-center justify-between mb-3">
            <h3 class="text-sm font-semibold text-white flex items-center gap-2">
                <span class="text-emerald-400">🔑</span> Login Credentials
            </h3>
        </div>
        @if($companyAdmin)
        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
            <div class="space-y-2 text-sm">
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Login Email</span><span class="text-white font-medium text-right min-w-0 break-all">{{ $companyAdmin->email }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Account Name</span><span class="text-white text-right min-w-0 break-words">{{ $companyAdmin->name ?? '—' }}</span></div>
                @if($companyAdmin->username)
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Username</span><span class="text-white text-right min-w-0 break-all">{{ $companyAdmin->username }}</span></div>
                @endif
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Current Password</span><span class="text-gray-500 italic text-right min-w-0 break-words">Hidden — one-way encrypted, cannot be shown</span></div>
                <p class="text-xs text-gray-500 pt-1">Passwords are stored one-way encrypted for security — nobody (including admins) can view them. To help a locked-out company, set a new password on the right and share it with the owner.</p>
            </div>
            @if($isSuperAdmin)
            <form method="POST" action="{{ route('saas.admin.companies.resetPassword', $company->id) }}"
                  onsubmit="return confirm('Change this company\'s login password? Their old password will stop working immediately.');"
                  class="space-y-3">
                @csrf
                <label class="block text-xs font-medium text-gray-400">Set New Password</label>
                <div class="relative">
                    <input :type="showPw ? 'text' : 'password'" name="new_password" required minlength="6" maxlength="100"
                           autocomplete="new-password" placeholder="Type new password (min 6 characters)"
                           class="w-full rounded-lg bg-gray-800 border border-gray-700 text-white text-sm px-3 py-2 pr-16 focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500 placeholder-gray-500">
                    <button type="button" @click="showPw = !showPw"
                            class="absolute inset-y-0 right-0 px-3 text-xs text-gray-400 hover:text-white"
                            x-text="showPw ? 'Hide' : 'Show'"></button>
                </div>
                <button type="submit" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-medium rounded-lg">Change Password</button>
            </form>
            @else
                <p class="text-sm text-gray-400">Credential reset is restricted to a super administrator.</p>
            @endif
        </div>
        @else
        <div class="text-center py-4 text-xs text-gray-500 border border-dashed border-gray-700 rounded-lg">No admin login account found for this company.</div>
        @endif
    </div>

    @if($company->product_type === 'fbrpos')
    {{-- ============================================================
         VPS / FISCAL DEVICE SETUP (super-admin) — everything needed to
         install FBRIMS + the Desktop Sync Agent on the cloud VPS for
         this client without logging into their panel. Access Code
         reveal is audit-logged.
         ============================================================ --}}
    <script>
        function vpsSetupCard() {
            return {
                showKey: false, code: null, loading: false,
                async reveal() {
                    this.loading = true;
                    try {
                        const r = await fetch('{{ route('saas.admin.companies.revealAccessCode', $company->id) }}', {
                            method: 'POST',
                            headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' }
                        });
                        const d = await r.json();
                        if (r.ok && d.code) { this.code = d.code; } else { alert(d.error || 'Failed to reveal access code'); }
                    } catch (e) { alert('Failed to reveal access code'); }
                    this.loading = false;
                },
                copy(input, btn) {
                    navigator.clipboard.writeText(input.value).then(() => {
                        const t = btn.textContent; btn.textContent = 'Copied!';
                        setTimeout(() => btn.textContent = t, 1200);
                    });
                }
            };
        }
    </script>
    @php
        // Canonical liveness check (Task 1062) — one verdict everywhere.
        $vpsAgentOnline = $company->agentOnline();
        $__vpsLatestTag = \App\Http\Controllers\AgentManagementController::latestReleaseInfo()['tag'] ?? null;
        $__vpsLatestVer = ($__vpsLatestTag && preg_match('/^v?(\d{1,2})\.(\d+)\.(\d+)$/', $__vpsLatestTag, $__vm))
            ? "{$__vm[1]}.{$__vm[2]}.{$__vm[3]}" : null;
        $__vpsOutdated = $__vpsLatestVer && $company->agent_version
            && version_compare($company->agent_version, $__vpsLatestVer, '<');
    @endphp
    <div class="bg-gray-900 border border-gray-800 rounded-xl p-5 mb-6" x-data="vpsSetupCard()">
        <div class="flex items-center justify-between mb-3">
            <h3 class="text-sm font-semibold text-white">VPS / Fiscal Device Setup</h3>
            <span class="inline-flex items-center gap-1.5">
                @if($__vpsOutdated)
                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs {{ !empty($company->agent_update_error ?? null) ? 'bg-red-900/30 text-red-400' : 'bg-amber-900/30 text-amber-400' }}"
                      title="{{ $company->agent_update_error ? 'Last update attempt: ' . \Illuminate\Support\Str::limit($company->agent_update_error, 200) : 'Waiting for self-update' }}">
                    {{ !empty($company->agent_update_error ?? null) ? 'UPDATE STUCK' : 'Outdated' }} · v{{ $company->agent_version }} → v{{ $__vpsLatestVer }}
                </span>
                @endif
                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs {{ $vpsAgentOnline ? 'bg-emerald-900/30 text-emerald-400' : 'bg-gray-800 text-gray-400' }}">
                    Agent {{ $vpsAgentOnline ? 'Online' : ($company->agent_enabled ? 'Offline' : 'Disabled') }}{{ $company->agent_version ? ' · v' . $company->agent_version : '' }}
                </span>
            </span>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-x-6 gap-y-2 text-sm mb-4">
            <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Connection Mode</span><span class="text-white text-right min-w-0 break-words">{{ ($company->fbr_connection_mode ?? 'cloud') === 'fiscal_device' ? 'Fiscal Device (Agent)' : 'Cloud' }}</span></div>
            <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">FBR POS ID</span><span class="text-white font-mono text-right min-w-0 break-all">{{ $company->fbr_pos_id ?? '—' }}</span></div>
            <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Environment</span><span class="text-white text-right min-w-0 break-words">{{ ucfirst($company->fbr_pos_environment ?? 'sandbox') }}</span></div>
            <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Agent Last Seen</span><span class="text-white text-right min-w-0">{{ $company->agent_last_seen ? \Carbon\Carbon::parse($company->agent_last_seen)->format('d M Y h:i A') : 'Never' }}</span></div>
        </div>
        <div class="space-y-3 text-sm">
            <div>
                <label class="block text-xs text-gray-400 mb-1">Agent Server URL</label>
                <div class="flex gap-2">
                    <input type="text" readonly value="{{ url('/api/agent') }}" x-ref="srv" class="w-full min-w-0 rounded-lg bg-gray-800 border-gray-700 text-gray-200 text-xs font-mono">
                    <button type="button" @click="copy($refs.srv, $el)" class="px-3 py-1.5 bg-gray-800 hover:bg-gray-700 text-gray-200 text-xs rounded-lg">Copy</button>
                </div>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs text-gray-400 mb-1">Agent Company ID (numeric)</label>
                    <div class="flex gap-2">
                        <input type="text" readonly value="{{ $company->id }}" x-ref="cid" class="w-full min-w-0 rounded-lg bg-gray-800 border-gray-700 text-gray-200 text-xs font-mono">
                        <button type="button" @click="copy($refs.cid, $el)" class="px-3 py-1.5 bg-gray-800 hover:bg-gray-700 text-gray-200 text-xs rounded-lg">Copy</button>
                    </div>
                </div>
                <div>
                    <label class="block text-xs text-gray-400 mb-1">Agent API Key</label>
                    <div class="flex gap-2">
                        <input :type="showKey ? 'text' : 'password'" readonly value="{{ $isSuperAdmin ? ($company->agent_api_key ?? '') : '' }}" placeholder="{{ $isSuperAdmin ? 'Not generated yet' : 'Restricted to super administrator' }}" x-ref="agkey" class="w-full min-w-0 rounded-lg bg-gray-800 border-gray-700 text-gray-200 text-xs font-mono">
                        @if($isSuperAdmin)
                        <button type="button" @click="showKey = !showKey" class="px-3 py-1.5 bg-gray-800 hover:bg-gray-700 text-gray-200 text-xs rounded-lg" x-text="showKey ? 'Hide' : 'Show'"></button>
                        <button type="button" @click="copy($refs.agkey, $el)" class="px-3 py-1.5 bg-blue-600 hover:bg-blue-700 text-white text-xs rounded-lg">Copy</button>
                        @endif
                    </div>
                </div>
            </div>
            <div>
                <label class="block text-xs text-gray-400 mb-1">FBR Access Code (IRIS)</label>
                <template x-if="!code">
                    <div class="flex items-center gap-2">
                        <span class="text-gray-500 text-xs">{{ $company->fbr_access_code ? 'Saved (encrypted) — reveal to view' : 'Not saved yet — client adds it in FBR POS settings' }}</span>
                        @if($isSuperAdmin && $company->fbr_access_code)
                        <button type="button" @click="reveal()" :disabled="loading" class="px-3 py-1.5 bg-amber-600 hover:bg-amber-700 text-white text-xs rounded-lg" x-text="loading ? '...' : 'Reveal'"></button>
                        @endif
                    </div>
                </template>
                <template x-if="code">
                    <div class="flex gap-2">
                        <input type="text" readonly :value="code" x-ref="ac" class="w-full min-w-0 rounded-lg bg-gray-800 border-amber-700 text-amber-300 text-xs font-mono">
                        <button type="button" @click="copy($refs.ac, $el)" class="px-3 py-1.5 bg-blue-600 hover:bg-blue-700 text-white text-xs rounded-lg">Copy</button>
                    </div>
                </template>
                <p class="text-xs text-gray-500 mt-1">Reveal is audit-logged. Needed once while installing the FBR fiscal component (FBRIMS) on the VPS.</p>
            </div>
        </div>
    </div>
    @endif

    {{-- Team & Last Logins: stamped on every successful login (all panels). --}}
    <div class="bg-gray-900 border border-gray-800 rounded-xl p-5 mb-6">
        <h3 class="text-sm font-semibold text-white mb-3">Team &amp; Last Logins</h3>
        @if(($teamUsers ?? collect())->isEmpty())
        <p class="text-xs text-gray-500">No user accounts for this company.</p>
        @else
        <div class="overflow-x-auto">
            <table class="w-full text-sm table-static">
                <thead>
                    <tr class="text-left text-xs text-gray-500 border-b border-gray-800">
                        <th class="py-2 pr-4 font-medium">User</th>
                        <th class="py-2 pr-4 font-medium">Role</th>
                        <th class="py-2 pr-4 font-medium">Last Login</th>
                        <th class="py-2 font-medium">IP</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($teamUsers as $tu)
                    <tr class="border-b border-gray-800/60">
                        <td class="py-2 pr-4">
                            <span class="text-white font-medium">{{ $tu->name }}</span>
                            <span class="block text-xs text-gray-500">{{ $tu->email }}</span>
                        </td>
                        <td class="py-2 pr-4 text-gray-300">{{ ucwords(str_replace('_', ' ', $tu->pos_role ?: ($tu->role ?? '—'))) }}</td>
                        <td class="py-2 pr-4">
                            @if($tu->last_login_at)
                            <span class="text-emerald-400">{{ \Carbon\Carbon::parse($tu->last_login_at)->format('d M Y, h:i A') }}</span>
                            <span class="block text-xs text-gray-500">{{ \Carbon\Carbon::parse($tu->last_login_at)->diffForHumans() }}</span>
                            @else
                            <span class="text-gray-500">Never (not tracked before this feature)</span>
                            @endif
                        </td>
                        <td class="py-2 text-gray-400 text-xs font-mono">{{ $tu->last_login_ip ?? '—' }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @endif
    </div>

    <div class="grid grid-cols-1 md:grid-cols-2 gap-6 mb-6">
        <div class="bg-gray-900 border border-gray-800 rounded-xl p-5">
            <h3 class="text-sm font-semibold text-white mb-3">Usage & Revenue</h3>
            <div class="space-y-2 text-sm">
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Total Users</span><span class="text-white font-medium text-right min-w-0">{{ $extraStats['total_users'] }}</span></div>
                @if(!empty($extraStats['erps']))
                {{-- Nest ERPS: billable documents, not invoices and not POS
                     sales — the two tables its verticals never write to. --}}
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Vertical</span><span class="text-teal-400 font-medium text-right min-w-0">{{ $extraStats['erps_vertical_label'] }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Billable Documents</span><span class="text-white font-medium text-right min-w-0">{{ number_format($extraStats['billable_documents'] ?? 0) }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">This Month</span><span class="text-white font-medium text-right min-w-0">{{ number_format($extraStats['billable_this_month'] ?? 0) }}</span></div>
                <a class="text-sm underline" href="{{ route('saas.admin.usage', ['product_scope' => \App\Support\NestErps::PRODUCT_TYPE, 'company_id' => $company->id]) }}">View ERP billing totals</a>
                @elseif($company->product_type === 'di')
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Total Invoices</span><span class="text-white font-medium text-right min-w-0">{{ number_format($extraStats['total_invoices']) }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Locked (FBR)</span><span class="text-emerald-400 font-medium text-right min-w-0">{{ number_format($extraStats['locked_invoices']) }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Drafts</span><span class="text-amber-400 font-medium text-right min-w-0">{{ number_format($extraStats['draft_invoices']) }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Total Revenue</span><span class="text-emerald-400 font-bold text-right min-w-0">PKR {{ number_format($extraStats['total_revenue'], 0) }}</span></div>
                @else
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Transactions</span><span class="text-white font-medium text-right min-w-0">{{ number_format($extraStats['total_transactions']) }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Today's Txns</span><span class="text-white font-medium text-right min-w-0">{{ number_format($extraStats['today_transactions']) }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Today's Revenue</span><span class="text-white font-medium text-right min-w-0">PKR {{ number_format($extraStats['today_revenue'] ?? 0, 0) }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">This Month</span><span class="text-white font-medium text-right min-w-0">PKR {{ number_format($extraStats['month_revenue'] ?? 0, 0) }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Total Revenue</span><span class="text-purple-400 font-bold text-right min-w-0">PKR {{ number_format($extraStats['total_revenue'], 0) }}</span></div>
                <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Last Sale</span><span class="text-white text-right min-w-0">{{ !empty($extraStats['last_sale_at']) ? \Carbon\Carbon::parse($extraStats['last_sale_at'])->format('d M Y, h:i A') : '—' }}</span></div>
                @endif
                @if($extraStats['active_subscription'])
                <div class="pt-2 border-t border-gray-800">
                    <div class="flex justify-between gap-2 min-w-0"><span class="text-gray-400 shrink-0">Plan</span><span class="text-indigo-400 font-medium text-right min-w-0 break-words">{{ $extraStats['active_subscription']->entitlementPlan()?->name ?? 'N/A' }}</span></div>
                    <div class="flex justify-between gap-2 min-w-0 mt-1"><span class="text-gray-400 shrink-0">Billing</span><span class="text-white text-right min-w-0">{{ ucfirst(str_replace('_', ' ', $extraStats['active_subscription']->billing_cycle ?? 'N/A')) }}</span></div>
                </div>
                @else
                <div class="pt-2 border-t border-gray-800">
                    <p class="text-xs text-amber-400">No active subscription</p>
                </div>
                @endif
            </div>
        </div>

        <div class="bg-gray-900 border border-gray-800 rounded-xl p-5">
            <h3 class="text-sm font-semibold text-white mb-3">Limit Overrides</h3>
            <p class="text-xs text-gray-500 dark:text-gray-400 mb-3">Set custom limits. Leave empty to use plan defaults.</p>
            @if($canManageBilling)
            <form method="POST" action="{{ route('saas.admin.companies.limits', $company->id) }}" class="space-y-3">
                @csrf
                <div>
                    <label class="text-xs text-gray-400 mb-1 block">Invoice / Transaction Limit</label>
                    <input type="number" name="invoice_limit_override" value="{{ $company->invoice_limit_override }}" placeholder="Plan default" min="0" class="w-full bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 focus:ring-2 focus:ring-indigo-500 placeholder-gray-600">
                </div>
                <div>
                    <label class="text-xs text-gray-400 mb-1 block">User Limit</label>
                    <input type="number" name="user_limit_override" value="{{ $company->user_limit_override }}" placeholder="Plan default" min="0" class="w-full bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 focus:ring-2 focus:ring-indigo-500 placeholder-gray-600">
                </div>
                <div>
                    <label class="text-xs text-gray-400 mb-1 block">Branch Limit</label>
                    <input type="number" name="branch_limit_override" value="{{ $company->branch_limit_override }}" placeholder="Plan default" min="0" class="w-full bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 focus:ring-2 focus:ring-indigo-500 placeholder-gray-600">
                </div>
                {{-- Paid extra-branch slots (Rs 10,000/branch/year add-on). Sits ON TOP of
                     the package's included branches; the Branch Limit override above,
                     if set, still overrides everything. --}}
                @php
                    // Add-on = NestPOS (PRA) packages only. Show the field where it
                    // can actually do something, plus wherever a stale count is
                    // already stored so an admin can clear it.
                    $ebSupported = \App\Services\BranchAddonService::supportsCompany($company);
                    $ebStored = (int) ($company->extra_branch_slots ?? 0);
                @endphp
                @if(\App\Services\BranchAddonService::slotsColumnExists() && ($ebSupported || $ebStored > 0))
                <div>
                    <label class="text-xs text-gray-400 mb-1 block">Paid Extra Branch Slots</label>
                    <input type="number" name="extra_branch_slots" value="{{ $ebStored }}" min="0" class="w-full bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 focus:ring-2 focus:ring-indigo-500 placeholder-gray-600">
                    @if($ebSupported)
                        <p class="text-[11px] text-gray-500 mt-1">Rs {{ number_format(\App\Services\BranchAddonService::PRICE_PER_YEAR) }}/branch/year, on top of the package's included branches. Renewal price rises automatically.</p>
                    @else
                        <p class="text-[11px] text-amber-400 mt-1">This company's current plan cannot use extra branch slots (NestPOS/PRA packages only) — the stored count is ignored by the branch limit. Set it to 0 to clear it.</p>
                    @endif
                </div>
                @endif
                <button type="submit" class="w-full px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-semibold rounded-lg transition">Update Limits</button>
            </form>
            @else
                <p class="text-sm text-gray-400">Billing limits and grants are read-only for this account.</p>
            @endif

            {{-- AI Reader pages: monthly allowance comes from the package, this
                 adds to the purchased balance (never expires, spent only after
                 the monthly allowance is used up). --}}
            @if(($company->product_type ?? 'di') === 'di' && \Illuminate\Support\Facades\Schema::hasColumn('companies', 'ai_page_balance'))
                @php $aiPages = \App\Services\AiPageCreditService::summary($company); @endphp
                <div class="mt-5 pt-4 border-t border-gray-800">
                    <h4 class="text-sm font-semibold text-white mb-1">AI Reader Pages</h4>
                    <p class="text-xs text-gray-500 dark:text-gray-400 mb-3">
                        Allowance {{ $aiPages['unlimited'] ? 'Unlimited' : number_format($aiPages['allowance_used']) . ' / ' . number_format($aiPages['allowance']) }} used this month ·
                        purchased balance <span class="text-fuchsia-300 font-semibold">{{ number_format($aiPages['purchased']) }}</span> ·
                        resets {{ $aiPages['resets_on'] }}
                    </p>
                    @if($canManageBilling)
                    <form method="POST" action="{{ route('saas.admin.companies.aiPages', $company->id) }}" class="space-y-2">
                        @csrf
                        <div class="flex gap-2">
                            <input type="number" name="pages" min="1" max="100000" placeholder="Pages" required class="w-28 bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 focus:ring-2 focus:ring-fuchsia-500 placeholder-gray-600">
                            <input type="text" name="note" maxlength="200" placeholder="Reason (optional)" class="flex-1 bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 focus:ring-2 focus:ring-fuchsia-500 placeholder-gray-600">
                        </div>
                        <button type="submit" class="w-full px-4 py-2 bg-fuchsia-600 hover:bg-fuchsia-700 text-white text-sm font-semibold rounded-lg transition">Add Pages</button>
                    </form>
                    <p class="text-[11px] text-gray-500 mt-1">Paid top-ups normally arrive through the payment-proof queue. Use this for goodwill pages or money collected outside the panel — every grant is logged.</p>
                    @endif
                </div>
            @endif
        </div>
    </div>

    <div class="bg-gray-900 border border-gray-800 rounded-xl p-5 mb-6">
        <h3 id="company-access-actions" class="text-sm font-semibold text-white mb-3">Quick Actions</h3>
        @if($companyDeletionRequest)
        <div class="mb-3 px-3 py-2 rounded-lg bg-red-950/40 border border-red-800/50">
            <p class="text-xs text-red-200"><span class="font-semibold">Password-verified deletion request #{{ $companyDeletionRequest->id }}</span> &middot; {{ str_replace('_', ' ', $companyDeletionRequest->status) }}</p>
            <p class="text-[11px] text-red-300/80 mt-1">Requested {{ \Illuminate\Support\Carbon::parse($companyDeletionRequest->requested_at)->format('d M Y, h:i A') }}. Moving to Bin starts the recoverable seven-day hold; this request alone deleted nothing.</p>
            @if($companyDeletionRequest->reason)<p class="text-[11px] text-gray-400 mt-1">Reason: {{ $companyDeletionRequest->reason }}</p>@endif
        </div>
        @endif
        {{-- Package picked before signing up — approval activates exactly this
             plan, on the period that product sells (Task 1484). --}}
        @php $requestedPackage = \App\Services\RequestedPackageService::pendingSummary($company); @endphp
        @if($requestedPackage)
        <div class="mb-3 px-3 py-2 rounded-lg bg-indigo-900/20 border border-indigo-800/40">
            <p class="text-xs text-indigo-300"><span class="font-semibold">Requested package:</span> {{ $requestedPackage['badge'] }}. {{ $requestedPackage['note'] }}</p>
        </div>
        @endif
        <div class="flex flex-wrap gap-2">
            @if($canManageCompanyLifecycle)
            @if(!$company->trashed())
                @if($company->status === 'pending')
                <form method="POST" action="{{ route('saas.admin.companies.approve', $company->id) }}">@csrf<button class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm rounded-lg transition font-medium">Approve</button></form>
                <form method="POST" action="{{ route('saas.admin.companies.reject', $company->id) }}">@csrf<button class="px-4 py-2 bg-red-600 hover:bg-red-700 text-white text-sm rounded-lg transition font-medium">Reject</button></form>
                @elseif($company->status === 'approved' || $company->status === 'active')
                @include('saas-admin.companies.partials.state-action', ['activate' => false])
                @elseif($company->status === 'suspended' || $company->status === 'rejected')
                @include('saas-admin.companies.partials.state-action', ['activate' => true])
                @endif

                <button @click="showDeleteModal = true" class="px-4 py-2 bg-red-900/30 hover:bg-red-900/50 text-red-400 text-sm rounded-lg transition font-medium border border-red-800">Move to Bin</button>
            @else
                <p class="text-sm text-red-400">This company is in the bin (deleted on {{ $company->deleted_at->format('d M Y') }}).</p>
                <form method="POST" action="{{ route('saas.admin.companies.restore', $company->id) }}">@csrf<button class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm rounded-lg transition font-medium">Restore</button></form>
            @endif
            @else
                <p class="text-sm text-gray-400">Read-only company access. Company lifecycle actions require an administrator.</p>
            @endif
        </div>
    </div>

    <div class="bg-gray-900 border border-gray-800 rounded-xl p-5">
        <h3 class="text-sm font-semibold text-white mb-3">Change Company Type</h3>
        <p class="text-xs text-gray-500 dark:text-gray-400 mb-3">Switch between Digital Invoice, TaxNest PRA POS, FBR POS and {{ \App\Support\NestErps::LABEL }}.</p>
        @if($canManageCompanyLifecycle)
        <div class="flex flex-wrap items-center gap-3">
            @if($company->product_type !== 'di')
            <form method="POST" action="{{ route('saas.admin.companies.changeType', $company->id) }}">
                @csrf
                <input type="hidden" name="product_type" value="di">
                <button type="submit" onclick="return confirm('Are you sure? This will change the company type to Digital Invoice.')" class="px-4 py-2 bg-emerald-600/20 hover:bg-emerald-600/40 text-emerald-400 text-sm rounded-lg transition font-medium border border-emerald-800">Switch to Digital Invoice</button>
            </form>
            @endif
            @if($company->product_type !== 'pos')
            <form method="POST" action="{{ route('saas.admin.companies.changeType', $company->id) }}">
                @csrf
                <input type="hidden" name="product_type" value="pos">
                <button type="submit" onclick="return confirm('Are you sure? This will change the company type to TaxNest PRA POS.')" class="px-4 py-2 bg-purple-600/20 hover:bg-purple-600/40 text-purple-400 text-sm rounded-lg transition font-medium border border-purple-800">Switch to TaxNest PRA POS</button>
            </form>
            @endif
            @if($company->product_type !== 'fbrpos')
            <form method="POST" action="{{ route('saas.admin.companies.changeType', $company->id) }}">
                @csrf
                <input type="hidden" name="product_type" value="fbrpos">
                <button type="submit" onclick="return confirm('Are you sure? This will change the company type to FBR POS.')" class="px-4 py-2 bg-blue-600/20 hover:bg-blue-600/40 text-blue-400 text-sm rounded-lg transition font-medium border border-blue-800">Switch to FBR POS</button>
            </form>
            @endif
            {{-- Nest ERPS: the vertical rides with the switch, so the company
                 never lands on the umbrella with no vertical recorded. --}}
            @if(!\App\Support\NestErps::isProductType($company->product_type))
            <form method="POST" action="{{ route('saas.admin.companies.changeType', $company->id) }}" class="flex items-center gap-2">
                @csrf
                <input type="hidden" name="product_type" value="{{ \App\Support\NestErps::PRODUCT_TYPE }}">
                <select name="erps_vertical" class="bg-gray-800 border border-gray-700 rounded-lg text-white text-xs px-2 py-2">
                    @foreach(\App\Support\NestErps::verticals() as $vKey => $vMeta)
                    <option value="{{ $vKey }}">{{ $vMeta['label'] }}</option>
                    @endforeach
                </select>
                <button type="submit" onclick="return confirm('Are you sure? This will change the company type to {{ \App\Support\NestErps::LABEL }}.')" class="px-4 py-2 bg-teal-600/20 hover:bg-teal-600/40 text-teal-400 text-sm rounded-lg transition font-medium border border-teal-800">Switch to {{ \App\Support\NestErps::LABEL }}</button>
            </form>
            @endif
        </div>
        @else
            <p class="text-sm text-gray-400">Product assignment is read-only for this account.</p>
        @endif
    </div>

    {{-- ============================================================
         BUSINESS GROUP + CLONE TO ANOTHER PRODUCT (5 Sep 2026)
         One NTN can be registered with both FBR and PRA, so the same
         businessman may run a hotel on PRA POS, a Tier-1 outlet on FBR POS
         and a distribution house on Digital Invoice. Those accounts stay
         completely separate for him — this card is ours.
         ============================================================ --}}
    @if(!$company->trashed())
    <div class="bg-gray-900 border border-gray-800 rounded-xl p-5 mt-6">
        <div class="flex flex-wrap items-center gap-2 mb-3">
            <h3 class="text-sm font-semibold text-white">Same Customer, Other Products</h3>
            @if($groupMember?->group)
            <a href="{{ route('saas.admin.groups.show', $groupMember->company_group_id) }}" class="font-mono text-[11px] text-indigo-400 hover:text-indigo-300">{{ $groupMember->group->code }}</a>
            @endif
            @if($company->account_code ?? null)
            <span class="ml-auto font-mono text-[11px] text-gray-500">{{ $company->account_code }}</span>
            @endif
        </div>

        @if($groupSiblings->isNotEmpty())
        <div class="space-y-2 mb-4">
            @foreach($groupSiblings as $sibling)
            @php $sc2 = $sibling->company; @endphp
            @continue(!$sc2)
            <div class="flex flex-wrap items-center gap-2 text-sm">
                <a href="{{ route('saas.admin.companies.show', $sc2->id) }}" class="text-gray-200 hover:text-indigo-400 transition">{{ $sc2->name }}</a>
                <span class="inline-flex items-center px-2 py-0.5 rounded text-[10px] font-bold uppercase {{ \App\Support\ProductCatalog::chipClass($sc2->product_type) }}">
                    {{ \App\Support\ProductCatalog::label($sc2->product_type, \App\Support\NestErps::verticalOf($sc2)) }}
                </span>
                <span class="text-xs text-gray-500">{{ $sibling->reason() }}</span>
            </div>
            @endforeach
        </div>
        @else
        <p class="text-xs text-gray-500 mb-4">No other product accounts found for this customer.</p>
        @endif

        @php
            $ownProduct = \App\Support\ProductCatalog::normalize($company->product_type);
            $cloneTargets = array_values(array_diff(['pos', 'fbrpos', 'di'], [$ownProduct]));
            // Task 1585: a product the customer ALREADY has is shown as
            // "already created" with a link to that account — never as a
            // tickable option, because ticking it would do nothing (the server
            // skips existing siblings) and unticking never deletes anything.
            $siblingByType = [];
            foreach ($groupSiblings as $m) {
                $sc = $m->company;
                $t = $sc ? \App\Support\ProductCatalog::normalize($sc->product_type) : null;
                if ($t && !isset($siblingByType[$t])) { $siblingByType[$t] = $sc; }
            }
        @endphp

        @if(auth('admin')->user()?->isSuperAdmin() && ($upgradeVertical = \App\Services\ErpUpgradeQuote::targetVertical($company)))
            <a href="{{ route('saas.admin.companies.erpUpgradeQuote', $company) }}" class="block text-sm text-indigo-300 underline mb-3">Preview {{ $upgradeVertical === \App\Support\NestErps::SCHOOL ? 'School' : 'Hospital' }} ERP price difference</a>
        @endif
        @if($canManageCompanyLifecycle)
        <form method="POST" action="{{ route('saas.admin.companies.cloneProduct', $company->id) }}"
              onsubmit="return confirm('Create a separate account for this customer on the selected product(s)? Only the owner login is copied — team accounts are not.');">
            @csrf
            <p class="text-xs text-gray-500 mb-2">Clone to another product — a new, fully separate account with its own 14-day trial. Only the owner login is copied; the owner creates that product&rsquo;s team himself.</p>
            <div class="flex flex-wrap items-center gap-3 mb-3">
                @foreach($cloneTargets as $target)
                @if(isset($siblingByType[$target]))
                <span class="flex items-center gap-2 px-3 py-1.5 bg-gray-900 border border-gray-800 rounded-lg text-xs text-gray-500">
                    {{ \App\Support\ProductCatalog::label($target) }}
                    <span class="text-[10px] text-emerald-500">already created</span>
                    <a href="{{ route('saas.admin.companies.show', $siblingByType[$target]->id) }}" class="text-[10px] text-indigo-400 hover:text-indigo-300 underline">{{ $siblingByType[$target]->account_code ?? $siblingByType[$target]->name }}</a>
                </span>
                @else
                <label class="flex items-center gap-2 px-3 py-1.5 bg-gray-950 border border-gray-800 rounded-lg text-xs text-gray-300 cursor-pointer">
                    <input type="checkbox" name="products[]" value="{{ $target }}" class="rounded bg-gray-900 border-gray-700">
                    {{ \App\Support\ProductCatalog::label($target) }}
                </label>
                @endif
                @endforeach
            </div>
            <p class="text-[11px] text-gray-500 mb-3">Tick lagana = us product par naya account BANEGA. Tick na lagana ka matlab sirf "mat banao" hai — is se koi account delete ya band nahi hota. Kisi account ko hatana sirf Delete &rarr; Bin &rarr; Permanent Delete se hota hai.</p>
            <div class="flex flex-wrap items-end gap-3">
                <div>
                    <label class="block text-[11px] text-gray-500 mb-1">Password for the new account (blank = same as this one)</label>
                    <input type="text" name="admin_password" autocomplete="off" placeholder="same password"
                           class="px-3 py-2 bg-gray-950 border border-gray-800 rounded-lg text-sm text-gray-200 placeholder-gray-600 focus:outline-none focus:border-indigo-600">
                </div>
                <button type="submit" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-semibold rounded-lg transition">Create account(s)</button>
            </div>
        </form>
        @else
            <p class="text-sm text-gray-400">Existing sibling accounts are visible, but creating another product account requires an administrator.</p>
        @endif
    </div>
    @endif

    {{-- ============================================================
         SUBSCRIPTION OVERRIDE + USAGE LIMIT — admin-only controls
         ============================================================ --}}
    @php
        // Eager-load the plan: live runs with lazy loading disabled, so the
        // package name below would throw on a bare relation access.
        $latestSub = \App\Models\Subscription::where('company_id', $company->id)->with('pricingPlan')->orderByDesc('id')->first();
        // Grant display must follow hasAccess. The existing removal handler instead
        // selects the newest row regardless of status, so never offer a mismatched action.
        $activeSub = $latestSub?->active ? $latestSub : \App\Models\Subscription::where('company_id', $company->id)
            ->where('active', true)->with('pricingPlan')->orderByDesc('id')->first();
        $overrideActive = $activeSub?->hasActiveOverride();
        $grantSub = $activeSub ?? $latestSub;
    @endphp
    <div class="bg-gray-900 border border-gray-800 rounded-2xl p-6 mt-6" x-data="{ open: null }">
        <div class="flex items-center justify-between mb-4">
            <div>
                <h3 class="text-lg font-bold text-white">Subscription Override &amp; Usage Limit</h3>
                <p class="text-xs text-gray-500 mt-1">Lifetime (no limits) or Temporary (until a date, optional invoice limit). Always overrides expiry.</p>
            </div>
            @if($overrideActive)
                <span class="px-3 py-1 rounded-full text-xs font-semibold bg-emerald-600/20 text-emerald-400 border border-emerald-700">
                    Active: {{ $activeSub->overrideLabel() }} · Subscription #{{ $activeSub->id }}
                </span>
            @else
                <span class="px-3 py-1 rounded-full text-xs font-semibold bg-gray-800 text-gray-400 border border-gray-700">No Override</span>
            @endif
        </div>

        @if($activeSub && $activeSub->override_reason)
            <div class="mb-4 px-3 py-2 bg-gray-800/60 rounded-lg text-xs text-gray-300">
                <span class="text-gray-500">Reason:</span> {{ $activeSub->override_reason }}
                @if($activeSub->override_by)
                    <span class="text-gray-500"> · by admin #{{ $activeSub->override_by }}</span>
                @endif
            </div>
        @endif

        @if($canManageBilling)
        @if($activeSub?->needsTemporaryDateReview())
            <form method="POST" action="{{ route('saas.admin.companies.override.temporary', $company->id) }}" class="mb-4">
                @csrf
                <input type="hidden" name="review_token" value="{{ $activeSub->temporaryReviewToken(auth('admin')->id()) }}">
                <input type="hidden" name="confirmed_last_day" value="{{ $activeSub->override_until->toDateString() }}">
                <p>Current cutoff: {{ $activeSub->override_until->toDateTimeString() }} PKT.
                    If this was an exact time or you are unsure, leave it unchanged.</p>
                <label><input type="checkbox" name="verified_date_only" value="1" required>
                    I verified the original instruction was for the full day of {{ $activeSub->override_until->toDateString() }}, not an exact time.
                </label>
                <button type="submit" class="text-blue-400">Confirm access through {{ $activeSub->override_until->toDateString() }} PKT</button>
            </form>
        @endif
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2">
            <button type="button" @click="open = open === 'lifetime' ? null : 'lifetime'" class="px-3 py-2 bg-emerald-600/20 hover:bg-emerald-600/40 text-emerald-400 text-xs font-semibold rounded-lg border border-emerald-800 transition">Grant Lifetime</button>
            <button type="button" @click="open = open === 'temporary' ? null : 'temporary'" class="px-3 py-2 bg-blue-600/20 hover:bg-blue-600/40 text-blue-400 text-xs font-semibold rounded-lg border border-blue-800 transition">Grant Temporary</button>
            @if($overrideActive && $activeSub->is($latestSub))
            <form method="POST" action="{{ route('saas.admin.companies.override.remove', $company->id) }}" onsubmit="return confirm('Remove the active override?');">
                @csrf @method('DELETE')
                <button type="submit" class="w-full px-3 py-2 bg-red-600/20 hover:bg-red-600/40 text-red-400 text-xs font-semibold rounded-lg border border-red-800 transition">Remove Override</button>
            </form>
            @elseif($overrideActive)
                <p>Remove unavailable: a newer inactive subscription would be targeted. Contact billing support.</p>
            @endif
        </div>

        {{-- Lifetime form --}}
        <div x-show="open === 'lifetime'" x-cloak class="mt-4 p-4 bg-gray-800/40 rounded-lg border border-gray-700">
            <form method="POST" action="{{ route('saas.admin.companies.override.lifetime', $company->id) }}" class="space-y-3">
                @csrf
                <label class="text-xs text-gray-400 block">Reason (optional)</label>
                <input type="text" name="reason" maxlength="255" placeholder="e.g. Internal account, partner deal, etc." class="w-full bg-gray-900 border border-gray-700 rounded-lg text-white text-sm px-3 py-2">
                <button type="submit" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm rounded-lg font-medium transition">Confirm Lifetime Free</button>
            </form>
        </div>

        {{-- Temporary form --}}
        <div x-show="open === 'temporary'" x-cloak class="mt-4 p-4 bg-gray-800/40 rounded-lg border border-gray-700">
            <form method="POST" action="{{ route('saas.admin.companies.override.temporary', $company->id) }}" class="space-y-3">
                @csrf
                <label class="text-xs text-gray-400 block">Last full day of access (Pakistan time)</label>
                <input type="date" name="until" required min="{{ now()->addDay()->toDateString() }}" class="w-full bg-gray-900 border border-gray-700 rounded-lg text-white text-sm px-3 py-2">
                {{-- Which package the free access runs on. The override opens the
                     feature gates by itself, but team/branch/invoice limits and
                     every "your plan" label still read this. --}}
                <label class="text-xs text-gray-400 block">
                    Package
                    <span class="text-gray-600">— currently
                        {{ $grantSub?->entitlementPlan()?->name ?? 'none' }}</span>
                </label>
                <select name="pricing_plan_id" class="w-full bg-gray-900 border border-gray-700 rounded-lg text-white text-sm px-3 py-2">
                    <option value="">Keep current package{{ $grantSub?->entitlementPlan()?->name ? ' (' . $grantSub->entitlementPlan()->name . ')' : ' (none)' }}</option>
                    @foreach(($grantPlans ?? collect()) as $gp)
                        {{-- live PDO hands ints back as strings — compare as ints --}}
                        <option value="{{ $gp->id }}" @selected((int) ($grantSub?->pricing_plan_id ?? 0) === (int) $gp->id)>
                            {{ $gp->name }} — PKR {{ number_format((float) $gp->price) }}
                        </option>
                    @endforeach
                </select>
                <label class="text-xs text-gray-400 block">Invoice Limit (optional — leave empty for unlimited)</label>
                <input type="number" name="free_invoice_limit" min="1" max="1000000" placeholder="Empty = unlimited" class="w-full bg-gray-900 border border-gray-700 rounded-lg text-white text-sm px-3 py-2">
                <label class="text-xs text-gray-400 block">Reason (optional)</label>
                <input type="text" name="reason" maxlength="255" class="w-full bg-gray-900 border border-gray-700 rounded-lg text-white text-sm px-3 py-2">
                <button type="submit" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white text-sm rounded-lg font-medium transition">Grant Temporary</button>
            </form>
        </div>
        @else
            <p class="text-sm text-gray-400">Subscription override history is visible, but grant and removal controls require an administrator.</p>
        @endif
    </div>

    @if($company->product_type === 'pos' && $isSuperAdmin)
    <div class="bg-gradient-to-br from-amber-950/40 to-slate-900 border border-amber-800/40 rounded-xl p-5 mt-6" x-data="{ showCreate: false, editingId: null }">
        <div class="flex items-center justify-between mb-3">
            <div>
                <h3 class="text-sm font-semibold text-white flex items-center gap-2">
                    <span class="text-amber-400">🗄️</span> Local Bills Archive — Viewer Accounts
                </h3>
                <p class="text-xs text-gray-400 mt-0.5">Dedicated read-only logins for the Local Bills Archive Portal. Login at <code class="text-amber-300">/pos/login</code> (auto-detected). POS admin/cashier ko ye accounts nazar nahi aate.</p>
            </div>
            <button type="button" @click="showCreate = !showCreate" class="px-3 py-1.5 bg-amber-600 hover:bg-amber-700 text-white text-xs font-medium rounded-lg transition">+ New Viewer</button>
        </div>

        <div x-show="showCreate" x-cloak class="bg-gray-900/60 border border-amber-800/30 rounded-lg p-4 mb-3">
            <form method="POST" action="{{ route('saas.admin.companies.archive-viewer.store', $company->id) }}" class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                @csrf
                <input type="text" name="name" placeholder="Full Name" required class="bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 placeholder-gray-500">
                <input type="email" name="email" placeholder="Email (login)" required class="bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 placeholder-gray-500">
                <input type="text" name="password" placeholder="Password (min 8 chars)" required minlength="8" class="bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 placeholder-gray-500">
                <div class="sm:col-span-3 flex justify-end gap-2">
                    <button type="button" @click="showCreate = false" class="px-3 py-1.5 bg-gray-800 text-gray-300 text-xs rounded-lg hover:bg-gray-700">Cancel</button>
                    <button type="submit" class="px-4 py-1.5 bg-amber-600 hover:bg-amber-700 text-white text-xs font-medium rounded-lg">Create Account</button>
                </div>
            </form>
        </div>

        @if($archiveViewers->isEmpty())
            <div class="text-center py-6 text-xs text-gray-500 border border-dashed border-gray-700 rounded-lg">No Archive Viewer accounts yet for this company.</div>
        @else
            <div class="space-y-2">
                @foreach($archiveViewers as $av)
                <div class="bg-gray-900/60 border border-gray-800 rounded-lg p-3" x-data="{ edit: false }">
                    <div x-show="!edit" class="flex items-center justify-between gap-3 flex-wrap">
                        <div class="flex-1 min-w-[180px]">
                            <div class="text-sm font-medium text-white">{{ $av->name }} <span class="text-xs text-gray-500">#{{ $av->id }}</span></div>
                            <div class="text-xs text-gray-400">{{ $av->email }}</div>
                        </div>
                        <div class="flex items-center gap-2">
                            <span class="text-[10px] uppercase tracking-wider px-2 py-0.5 rounded {{ $av->is_active ? 'bg-emerald-900/40 text-emerald-300' : 'bg-gray-800 text-gray-500' }}">{{ $av->is_active ? 'Active' : 'Inactive' }}</span>
                            <button type="button" @click="edit = true" class="text-xs px-2.5 py-1 rounded bg-gray-800 text-gray-300 hover:bg-gray-700">Edit</button>
                            <form method="POST" action="{{ route('saas.admin.companies.archive-viewer.toggle', [$company->id, $av->id]) }}" class="inline">
                                @csrf
                                <button type="submit" class="text-xs px-2.5 py-1 rounded {{ $av->is_active ? 'bg-amber-900/40 text-amber-300' : 'bg-emerald-900/40 text-emerald-300' }} hover:opacity-80">{{ $av->is_active ? 'Disable' : 'Enable' }}</button>
                            </form>
                            <form method="POST" action="{{ route('saas.admin.companies.archive-viewer.delete', [$company->id, $av->id]) }}" class="inline" onsubmit="return confirm('Delete this Archive Viewer account? They will lose access immediately.');">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="text-xs px-2.5 py-1 rounded bg-red-900/40 text-red-300 hover:bg-red-900/60">Delete</button>
                            </form>
                        </div>
                    </div>
                    <form x-show="edit" x-cloak method="POST" action="{{ route('saas.admin.companies.archive-viewer.update', [$company->id, $av->id]) }}" class="grid grid-cols-1 sm:grid-cols-3 gap-2 mt-1">
                        @csrf
                        @method('PUT')
                        <input type="text" name="name" value="{{ $av->name }}" required class="bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2">
                        <input type="email" name="email" value="{{ $av->email }}" required class="bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2">
                        <input type="text" name="password" placeholder="New password (leave blank to keep)" minlength="8" class="bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 placeholder-gray-500">
                        <div class="sm:col-span-3 flex justify-end gap-2">
                            <button type="button" @click="edit = false" class="px-3 py-1.5 bg-gray-800 text-gray-300 text-xs rounded-lg hover:bg-gray-700">Cancel</button>
                            <button type="submit" class="px-4 py-1.5 bg-amber-600 hover:bg-amber-700 text-white text-xs font-medium rounded-lg">Save</button>
                        </div>
                    </form>
                </div>
                @endforeach
            </div>
        @endif
    </div>
    @endif

    @if($company->product_type === 'pos' && $isSuperAdmin && $exemptInternalBills->isNotEmpty())
    <div class="bg-gradient-to-br from-amber-950/30 to-slate-900 border border-amber-800/40 rounded-xl p-5 mt-6">
        <div class="flex items-center justify-between mb-3 flex-wrap gap-2">
            <div>
                <h3 class="text-sm font-semibold text-white flex items-center gap-2">
                    <span class="text-amber-400">⚠️</span> Exempt-Internal Bills — Never Submitted to PRA
                </h3>
                <p class="text-xs text-gray-400 mt-0.5">
                    Ye bills historical hain — Task 760 se pehle all-exempt (bottle) bills submit nahi hoti thin.
                    Ab zero-rated bills PRA ke saath kaam karti hain (TaxRate 0). "Re-queue" karne par Desktop Agent
                    inhe next poll mein submit karega.
                </p>
            </div>
        </div>

        @if(session('success'))
            <div class="mb-3 px-3 py-2 bg-emerald-900/40 border border-emerald-700/40 rounded-lg text-xs text-emerald-300">{{ session('success') }}</div>
        @endif
        @if(session('error'))
            <div class="mb-3 px-3 py-2 bg-red-900/40 border border-red-700/40 rounded-lg text-xs text-red-300">{{ session('error') }}</div>
        @endif

        <div class="overflow-x-auto rounded-lg border border-amber-900/30">
            <table class="w-full text-xs text-left">
                <thead class="bg-amber-950/40 text-amber-300 uppercase tracking-wider">
                    <tr>
                        <th class="px-3 py-2 w-8"><input type="checkbox" id="exempt-check-all" class="accent-amber-500 cursor-pointer"></th>
                        <th class="px-3 py-2">ID</th>
                        <th class="px-3 py-2">Invoice #</th>
                        <th class="px-3 py-2">Total (Rs)</th>
                        <th class="px-3 py-2">Date</th>
                        <th class="px-3 py-2">Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-amber-900/20">
                    @foreach($exemptInternalBills as $bill)
                    <tr class="bg-gray-900/40 hover:bg-amber-950/20 transition">
                        <td class="px-3 py-2">
                            <input type="checkbox" name="exempt_bill_ids[]" value="{{ $bill->id }}" class="exempt-bill-check accent-amber-500 cursor-pointer" checked>
                        </td>
                        <td class="px-3 py-2 text-gray-300 font-mono">{{ $bill->id }}</td>
                        <td class="px-3 py-2 text-white">{{ $bill->invoice_number ?: '—' }}</td>
                        <td class="px-3 py-2 text-white">{{ number_format((float) $bill->total_amount, 2) }}</td>
                        <td class="px-3 py-2 text-gray-400">{{ \Carbon\Carbon::parse($bill->created_at)->format('d M Y, h:i A') }}</td>
                        <td class="px-3 py-2"><span class="px-2 py-0.5 rounded bg-amber-900/40 text-amber-300 text-[10px] uppercase tracking-wider">{{ $bill->pra_status }}</span></td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <form method="POST" action="{{ route('saas.admin.companies.requeueExemptInternal', $company->id) }}" id="exempt-requeue-form" class="mt-3 flex items-center gap-3 flex-wrap">
            @csrf
            {{-- Hidden inputs populated by JS from checked checkboxes --}}
            <div id="exempt-ids-container"></div>
            <button type="button" id="exempt-requeue-btn"
                class="px-4 py-2 bg-amber-600 hover:bg-amber-500 text-white text-xs font-semibold rounded-lg transition disabled:opacity-40 disabled:cursor-not-allowed">
                Re-queue Selected for PRA
            </button>
            <span class="text-xs text-gray-500" id="exempt-selected-count">{{ $exemptInternalBills->count() }} selected</span>
        </form>
    </div>

    <script>
    (function () {
        var checkAll = document.getElementById('exempt-check-all');
        var checks   = document.querySelectorAll('.exempt-bill-check');
        var countEl  = document.getElementById('exempt-selected-count');
        var btn      = document.getElementById('exempt-requeue-btn');
        var form     = document.getElementById('exempt-requeue-form');
        var container = document.getElementById('exempt-ids-container');

        function updateCount() {
            var selected = document.querySelectorAll('.exempt-bill-check:checked');
            countEl.textContent = selected.length + ' selected';
            btn.disabled = selected.length === 0;
        }

        checkAll.addEventListener('change', function () {
            checks.forEach(function (c) { c.checked = checkAll.checked; });
            updateCount();
        });
        checks.forEach(function (c) {
            c.addEventListener('change', function () {
                checkAll.checked = Array.from(checks).every(function (x) { return x.checked; });
                updateCount();
            });
        });

        form.addEventListener('submit', function (e) {
            var selected = Array.from(document.querySelectorAll('.exempt-bill-check:checked'));
            if (selected.length === 0) { e.preventDefault(); return; }
            if (!confirm('Re-queue ' + selected.length + ' bill(s) as pending? The Desktop Agent will submit them to PRA at TaxRate 0 (zero tax charged). This cannot be undone automatically.')) {
                e.preventDefault();
                return;
            }
            container.innerHTML = '';
            selected.forEach(function (c) {
                var inp = document.createElement('input');
                inp.type = 'hidden';
                inp.name = 'ids[]';
                inp.value = c.value;
                container.appendChild(inp);
            });
        });

        updateCount();
    })();
    </script>
    @endif

    @if($company->product_type === 'pos' && $isSuperAdmin)
    @php
        // Cap is company-wide and SHARED with the owner's own section on
        // /pos/local-bills (Task 665) — the service is the single truth.
        $lvCap = \App\Services\LocalViewerService::MAX_PER_COMPANY;
        $lvAtCap = $localViewers->count() >= $lvCap;
    @endphp
    <div class="bg-gradient-to-br from-violet-950/40 to-slate-900 border border-violet-800/40 rounded-xl p-5 mt-6" x-data="{ showCreateLv: false }">
        <div class="flex items-center justify-between mb-3">
            <div>
                <h3 class="text-sm font-semibold text-white flex items-center gap-2">
                    <span class="text-violet-400">🧾</span> Local Bills Portal — Viewer Accounts
                </h3>
                <p class="text-xs text-gray-400 mt-0.5">Dedicated read-only logins for LIVE + archived local (non-PRA) bills — the ONLY jagah jahan local bills nazar aate hain. Login at <code class="text-violet-300">/pos/login</code> (auto-detected). POS admin/cashier ko ye accounts nazar nahi aate. Company owner khud bhi ye accounts bana sakta hai (max {{ $lvCap }} per company, dono panels ka same limit).</p>
            </div>
            @if($lvAtCap)
                <span class="px-3 py-1.5 bg-gray-800 text-gray-500 text-xs font-medium rounded-lg cursor-not-allowed" title="Limit reached">Limit reached ({{ $lvCap }}/{{ $lvCap }})</span>
            @else
                <button type="button" @click="showCreateLv = !showCreateLv" class="px-3 py-1.5 bg-violet-600 hover:bg-violet-700 text-white text-xs font-medium rounded-lg transition">+ New Viewer</button>
            @endif
        </div>

        @unless($lvAtCap)
        <div x-show="showCreateLv" x-cloak class="bg-gray-900/60 border border-violet-800/30 rounded-lg p-4 mb-3">
            <form method="POST" action="{{ route('saas.admin.companies.local-viewer.store', $company->id) }}" class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                @csrf
                <input type="text" name="name" placeholder="Full Name" required class="bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 placeholder-gray-500">
                <input type="email" name="email" placeholder="Email (login)" required class="bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 placeholder-gray-500">
                <input type="text" name="password" placeholder="Password (min 8)" required minlength="8" class="bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 placeholder-gray-500">
                <div class="sm:col-span-3 flex justify-end">
                    <button type="submit" class="px-4 py-2 bg-violet-600 hover:bg-violet-700 text-white text-xs font-medium rounded-lg">Create Local Bills Viewer</button>
                </div>
            </form>
        </div>
        @else
        <p class="text-xs text-amber-300/80 bg-amber-950/30 border border-amber-900/40 rounded-lg px-3 py-2 mb-3">
            This company already has {{ $lvCap }} viewer accounts (owner-created and admin-created share the limit). Delete one below to add another.
        </p>
        @endunless

        @if($localViewers->isEmpty())
            <p class="text-xs text-gray-500">No Local Bills Viewer accounts yet.</p>
        @else
            <div class="space-y-2">
                @foreach($localViewers as $lv)
                <div class="bg-gray-900/60 border border-gray-800 rounded-lg p-3" x-data="{ edit: false }">
                    <div x-show="!edit" class="flex items-center justify-between gap-3 flex-wrap">
                        <div class="flex-1 min-w-[180px]">
                            <div class="text-sm font-medium text-white">{{ $lv->name }} <span class="text-xs text-gray-500">#{{ $lv->id }}</span></div>
                            <div class="text-xs text-gray-400">{{ $lv->email }}</div>
                        </div>
                        <div class="flex items-center gap-2">
                            <span class="text-[10px] uppercase tracking-wider px-2 py-0.5 rounded {{ $lv->is_active ? 'bg-emerald-900/40 text-emerald-300' : 'bg-gray-800 text-gray-500' }}">{{ $lv->is_active ? 'Active' : 'Inactive' }}</span>
                            <button type="button" @click="edit = true" class="text-xs px-2.5 py-1 rounded bg-gray-800 text-gray-300 hover:bg-gray-700">Edit</button>
                            <form method="POST" action="{{ route('saas.admin.companies.local-viewer.toggle', [$company->id, $lv->id]) }}" class="inline">
                                @csrf
                                <button type="submit" class="text-xs px-2.5 py-1 rounded {{ $lv->is_active ? 'bg-amber-900/40 text-amber-300' : 'bg-emerald-900/40 text-emerald-300' }} hover:opacity-80">{{ $lv->is_active ? 'Disable' : 'Enable' }}</button>
                            </form>
                            <form method="POST" action="{{ route('saas.admin.companies.local-viewer.delete', [$company->id, $lv->id]) }}" class="inline" onsubmit="return confirm('Delete this Local Bills Viewer account? They will lose access immediately.');">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="text-xs px-2.5 py-1 rounded bg-red-900/40 text-red-300 hover:bg-red-900/60">Delete</button>
                            </form>
                        </div>
                    </div>
                    <form x-show="edit" x-cloak method="POST" action="{{ route('saas.admin.companies.local-viewer.update', [$company->id, $lv->id]) }}" class="grid grid-cols-1 sm:grid-cols-3 gap-2 mt-1">
                        @csrf
                        @method('PUT')
                        <input type="text" name="name" value="{{ $lv->name }}" required class="bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2">
                        <input type="email" name="email" value="{{ $lv->email }}" required class="bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2">
                        <input type="text" name="password" placeholder="New password (leave blank to keep)" minlength="8" class="bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 placeholder-gray-500">
                        <div class="sm:col-span-3 flex justify-end gap-2">
                            <button type="button" @click="edit = false" class="px-3 py-1.5 bg-gray-800 text-gray-300 text-xs rounded-lg hover:bg-gray-700">Cancel</button>
                            <button type="submit" class="px-4 py-1.5 bg-violet-600 hover:bg-violet-700 text-white text-xs font-medium rounded-lg">Save</button>
                        </div>
                    </form>
                </div>
                @endforeach
            </div>
        @endif
    </div>
    @endif

    @if($canManageCompanyLifecycle)
    <div x-show="showDeleteModal" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-black/60" @click.self="showDeleteModal = false">
        <div class="bg-gray-900 border border-gray-700 rounded-2xl p-6 w-full max-w-md mx-4" @click.stop>
            <h3 class="text-lg font-bold text-white mb-2">Move to Bin</h3>
            <p class="text-sm text-gray-400 mb-4">This will soft-delete "{{ $company->name }}". You can restore it from the Bin later, or permanently delete it there.</p>
            <form method="POST" action="{{ route('saas.admin.companies.delete', $company->id) }}">
                @csrf
                <div class="mb-4">
                    <label class="text-xs text-gray-400 mb-1 block">Reason (optional)</label>
                    <input type="text" name="reason" placeholder="e.g. Inactive, Duplicate, etc." class="w-full bg-gray-800 border border-gray-700 rounded-lg text-white text-sm px-3 py-2 placeholder-gray-600">
                </div>
                <div class="flex gap-2 justify-end">
                    <button type="button" @click="showDeleteModal = false" class="px-4 py-2 bg-gray-800 text-gray-300 text-sm rounded-lg hover:bg-gray-700 transition">Cancel</button>
                    <button type="submit" class="px-4 py-2 bg-red-600 hover:bg-red-700 text-white text-sm rounded-lg font-medium transition">Move to Bin</button>
                </div>
            </form>
        </div>
    </div>
    @endif
</div>
</x-admin-layout>
