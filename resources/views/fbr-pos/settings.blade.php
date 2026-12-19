<x-fbr-pos-layout>
<div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-6">
    @include('fbr-pos.partials.back-link')
    @if(\App\Services\TaxNestConnect\ConnectOwner::account(auth('fbrpos')->user(), 'fbrpos') && !\App\Services\TaxNestConnect\ConnectOwner::delegatedSession() && isset($company) && !$company->isLocalCollectionPilot() && app(\App\Services\TaxNestConnect\PartnerBranchConsent::class)->canReview($company))
        <a class="block mb-4 text-blue-600 underline" href="{{ route('fbrpos.connect-partner.consent') }}">TaxNest Connect partner consent</a>
    @endif
    @if(auth('fbrpos')->user()?->role === 'company_admin')<a class="block mb-4 text-blue-600 underline" href="{{ route('fbrpos.identities') }}">Branch / terminal FBR identity</a>@endif
    <h1 class="text-2xl font-bold text-gray-900 dark:text-white mb-6">{{ __('pos.fbr_integration_settings') }}</h1>

    @if(session('success'))
    <div class="mb-4 p-3 rounded-lg bg-blue-50 dark:bg-blue-900/20 text-blue-700 dark:text-blue-400 text-sm">{{ session('success') }}</div>
    @endif
    @if(session('error'))
    <div class="mb-4 p-3 rounded-lg bg-red-50 dark:bg-red-900/20 text-red-700 dark:text-red-400 text-sm">{{ session('error') }}</div>
    @endif
    @if($errors->any())
    <div role="alert" class="mb-4 p-3 rounded-lg bg-red-50 text-red-700 text-sm">{{ $errors->first() }}</div>
    @endif
    {{-- ═══ FBR Integration — optional (Sep 2026) ═══
         Three honest states: off (bills without FBR, simple details QR) / on
         (bills go to FBR) / setup_pending (shop wants FBR, details missing).
         ON refuses while the setup is incomplete; a "connect" shop turns ON by
         itself the moment its POS ID + token (or fiscal-device agent) land. --}}
    @php
        $fiState = $fbrIntegrationState ?? 'off';
        $fiMissing = $fbrIntegrationMissing ?? [];
        $fiConfigured = $fbrIntegrationConfigured ?? empty($fiMissing);
        $fiDecision = $fbrIntegrationDecision ?? null;
        $fiPill = [
            'on'            => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/30 dark:text-emerald-300 border-emerald-200 dark:border-emerald-800',
            'off'           => 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-200 border-slate-200 dark:border-slate-700',
            'setup_pending' => 'bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-200 border-amber-200 dark:border-amber-800',
        ][$fiState];
        $fiBorder = ['on' => 'border-emerald-300 dark:border-emerald-700', 'off' => 'border-gray-200 dark:border-gray-700', 'setup_pending' => 'border-amber-300 dark:border-amber-700'][$fiState];
    @endphp
    <div class="mb-6 bg-white dark:bg-gray-900 rounded-xl border-2 {{ $fiBorder }} shadow-md p-5" data-fbr-integration-state="{{ $fiState }}">
        <div class="flex items-start justify-between gap-3 flex-wrap">
            <div class="min-w-0">
                <h3 class="text-sm font-bold text-gray-900 dark:text-white flex items-center gap-2 flex-wrap">
                    {{ __('pos.fbr_integration_section_title') }}
                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-black border {{ $fiPill }}">{{ __('pos.fbr_integration_state_' . $fiState) }}</span>
                </h3>
                <p class="text-xs text-gray-500 dark:text-gray-400 mt-1">{{ __('pos.fbr_integration_state_' . $fiState . '_desc') }}</p>
            </div>
            <div class="flex items-center gap-2 flex-wrap">
                @if($fiState === 'on')
                <form method="POST" action="{{ route('fbrpos.settings') }}" onsubmit="return confirm(@js(__('pos.fbr_integration_off_confirm')))">
                    @csrf
                    <input type="hidden" name="integration_toggle" value="off">
                    <button type="submit" class="px-4 py-2 rounded-lg text-xs font-bold bg-gray-100 hover:bg-gray-200 text-gray-800 dark:bg-gray-800 dark:hover:bg-gray-700 dark:text-gray-100 transition">{{ __('pos.fbr_integration_turn_off') }}</button>
                </form>
                @elseif($fiConfigured)
                <form method="POST" action="{{ route('fbrpos.settings') }}">
                    @csrf
                    <input type="hidden" name="integration_toggle" value="on">
                    <button type="submit" class="px-4 py-2 rounded-lg text-xs font-bold bg-blue-600 hover:bg-blue-700 text-white transition shadow-sm">{{ __('pos.fbr_integration_turn_on') }}</button>
                </form>
                @elseif($fiDecision !== \App\Models\Company::FBR_DECISION_CONNECT)
                <form method="POST" action="{{ route('fbrpos.settings') }}">
                    @csrf
                    <input type="hidden" name="integration_toggle" value="start">
                    <button type="submit" class="px-4 py-2 rounded-lg text-xs font-bold bg-blue-600 hover:bg-blue-700 text-white transition shadow-sm">{{ __('pos.fbr_integration_start') }}</button>
                </form>
                @endif
            </div>
        </div>

        @if(!$fiConfigured)
        <div class="mt-4 rounded-lg {{ $fiState === 'setup_pending' ? 'bg-amber-50 dark:bg-amber-900/15 border-amber-200 dark:border-amber-800' : 'bg-gray-50 dark:bg-gray-800/60 border-gray-200 dark:border-gray-700' }} border p-3">
            <p class="text-xs font-bold text-gray-800 dark:text-gray-100">{{ __('pos.fbr_integration_missing_title') }}</p>
            <ul class="mt-1.5 space-y-1">
                @foreach($fiMissing as $miss)
                <li class="text-xs text-gray-700 dark:text-gray-200 flex items-center gap-2">
                    <span class="w-1.5 h-1.5 rounded-full bg-amber-500 flex-shrink-0"></span>{{ __('pos.fbr_missing_' . $miss) }}
                </li>
                @endforeach
            </ul>
            <p class="text-[11px] text-gray-500 dark:text-gray-400 mt-2">{{ $fiDecision === \App\Models\Company::FBR_DECISION_CONNECT ? __('pos.fbr_integration_auto_on_hint') : __('pos.fbr_integration_start_hint') }}</p>
        </div>
        @endif

        <div class="mt-3 flex items-center justify-between gap-3 flex-wrap text-[11px] text-gray-400 dark:text-gray-500">
            <span>{{ __('pos.fbr_integration_any_time_note') }}</span>
            @if($fiDecision !== null)
            <form method="POST" action="{{ route('fbrpos.integration.decision') }}">
                @csrf
                <input type="hidden" name="choice" value="reset">
                <button type="submit" class="underline hover:text-gray-600 dark:hover:text-gray-300">{{ __('pos.fbr_decision_show_again') }}</button>
            </form>
            @endif
        </div>
    </div>

    @php
        $fbrMode = $company->fbr_connection_mode ?? 'cloud';
        $isAgentMode = $fbrMode === 'fiscal_device';
        // Canonical liveness check (Task 1062) — one verdict everywhere.
        $agentOnline = $company->agentOnline();
    @endphp

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div class="lg:col-span-2 space-y-6">
            {{-- Submission Mode selector — Direct to FBR vs Fiscal Device (Agent), PRA-style --}}
            <div class="bg-white dark:bg-gray-900 rounded-xl border-2 {{ $isAgentMode ? 'border-blue-300 dark:border-blue-700' : 'border-gray-200 dark:border-gray-700' }} shadow-md p-5">
                <div class="flex items-center justify-between mb-4 flex-wrap gap-2">
                    <div>
                        <h3 class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('pos.submission_mode') }}</h3>
                        <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">{{ __('pos.submission_mode_desc') }}</p>
                    </div>
                    <span class="px-3 py-1 rounded-full text-xs font-bold {{ $isAgentMode ? 'bg-blue-100 text-blue-700 dark:bg-blue-900/40 dark:text-blue-300 border border-blue-300 dark:border-blue-700' : 'bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-300 border border-gray-300 dark:border-gray-700' }}">
                        {{ __('pos.currently_colon') }} {{ $isAgentMode ? __('pos.fiscal_device_agent') : __('pos.direct_to_fbr') }}
                    </span>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    {{-- Direct to FBR --}}
                    <div class="relative p-5 rounded-xl border-2 transition {{ !$isAgentMode ? 'border-blue-500 bg-blue-50 dark:bg-blue-900/20' : 'border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-800/40 opacity-70' }}">
                        @if(!$isAgentMode)
                        <span class="absolute top-2 right-2 text-[10px] font-bold uppercase tracking-wider px-2 py-0.5 rounded bg-blue-600 text-white">{{ __('pos.active_word') }}</span>
                        @endif
                        <div class="font-bold text-gray-900 dark:text-white mb-1">{{ __('pos.direct_to_fbr_cloud') }}</div>
                        <p class="text-xs text-gray-600 dark:text-gray-400 mb-3 leading-relaxed">{{ __('pos.direct_to_fbr_desc') }}</p>
                        <ul class="text-[11px] text-gray-600 dark:text-gray-300 space-y-1 mb-3">
                            <li>✓ {{ __('pos.direct_mode_bullet_1') }}</li>
                            <li>⚠ {{ __('pos.direct_mode_bullet_2') }}</li>
                        </ul>
                        @if($isAgentMode)
                        <form method="POST" action="{{ route('fbrpos.settings') }}" onsubmit="return confirm(@js(__('pos.confirm_switch_direct')));">
                            @csrf
                            <input type="hidden" name="fbr_pos_environment" value="{{ $company->fbr_pos_environment ?? 'sandbox' }}">
                            <input type="hidden" name="fbr_connection_mode" value="cloud">
                            <button type="submit" class="w-full px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white text-sm rounded-lg font-semibold transition">{{ __('pos.switch_to_direct') }}</button>
                        </form>
                        @else
                        <div class="w-full px-4 py-2 bg-blue-600/10 text-blue-700 dark:text-blue-300 text-sm rounded-lg font-semibold text-center border border-blue-300 dark:border-blue-700">✓ {{ __('pos.active_mode') }}</div>
                        @endif
                    </div>

                    {{-- Fiscal Device (Agent) --}}
                    <div class="relative p-5 rounded-xl border-2 transition {{ $isAgentMode ? 'border-blue-500 bg-blue-50 dark:bg-blue-900/20' : 'border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-800/40 opacity-70' }}">
                        @if($isAgentMode)
                        <span class="absolute top-2 right-2 text-[10px] font-bold uppercase tracking-wider px-2 py-0.5 rounded bg-blue-600 text-white">{{ __('pos.active_word') }}</span>
                        @endif
                        <div class="font-bold text-gray-900 dark:text-white mb-1">{{ __('pos.fiscal_device_via_agent') }}</div>
                        <p class="text-xs text-gray-600 dark:text-gray-400 mb-3 leading-relaxed">{{ __('pos.fiscal_device_desc') }}</p>
                        <ul class="text-[11px] text-gray-600 dark:text-gray-300 space-y-1 mb-3">
                            <li>✓ {{ __('pos.fiscal_mode_bullet_1') }}</li>
                            <li>✓ {{ __('pos.fiscal_mode_bullet_2') }}</li>
                            <li>⚠ {{ __('pos.fiscal_mode_bullet_3') }}</li>
                        </ul>
                        @if(!$isAgentMode)
                        <form method="POST" action="{{ route('fbrpos.settings') }}" onsubmit="return confirm(@js(__('pos.confirm_switch_fiscal')));">
                            @csrf
                            <input type="hidden" name="fbr_pos_environment" value="{{ $company->fbr_pos_environment ?? 'sandbox' }}">
                            <input type="hidden" name="fbr_connection_mode" value="fiscal_device">
                            <button type="submit" class="w-full px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white text-sm rounded-lg font-semibold transition">{{ __('pos.switch_to_fiscal_device') }}</button>
                        </form>
                        @else
                        <div class="w-full px-4 py-2 bg-blue-600/10 text-blue-700 dark:text-blue-300 text-sm rounded-lg font-semibold text-center border border-blue-300 dark:border-blue-700 flex items-center justify-center gap-2">
                            ✓ {{ __('pos.active_mode') }}
                            @if($agentOnline)
                            <span class="inline-flex items-center gap-1 text-[10px] px-1.5 py-0.5 rounded bg-emerald-500 text-white">● {{ __('pos.online_caps') }}</span>
                            @else
                            <span class="inline-flex items-center gap-1 text-[10px] px-1.5 py-0.5 rounded bg-red-500 text-white">{{ __('pos.offline_caps') }}</span>
                            @endif
                        </div>
                        @endif
                    </div>
                </div>
            </div>

            <div class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 shadow-md p-5">
                <h3 class="text-sm font-semibold text-gray-900 dark:text-white mb-4">{{ __('pos.fbr_pos_configuration') }}</h3>
                <form method="POST" action="{{ route('fbrpos.settings') }}" class="space-y-4">
                    @csrf
                    <div>
                        <label class="block text-xs font-medium text-gray-600 dark:text-gray-400 mb-1">{{ __('pos.environment_label') }}</label>
                        <select name="fbr_pos_environment" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-white text-sm focus:ring-blue-500 focus:border-blue-500">
                            <option value="sandbox" {{ ($company->fbr_pos_environment ?? 'sandbox') === 'sandbox' ? 'selected' : '' }}>{{ $isAgentMode ? __('pos.sandbox_requested_unverified') : __('pos.sandbox_testing') }}</option>
                            <option value="production" {{ ($company->fbr_pos_environment ?? 'sandbox') === 'production' ? 'selected' : '' }}>{{ $isAgentMode ? __('pos.production_requested_unverified') : __('pos.production_live') }}</option>
                        </select>
                    </div>
                    <div class="text-xs text-gray-500 dark:text-gray-400 bg-gray-50 dark:bg-gray-800/50 rounded-lg p-2.5">
                        {!! __('pos.submission_mode_pick_hint') !!}
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600 dark:text-gray-400 mb-1">{{ __('pos.fbr_pos_registration_id') }} <span class="text-red-500">*</span></label>
                        <label class="block mt-3">Sales Tax Registration Number (STRN)<input class="block w-full rounded text-black" name="fbr_sales_tax_registration_number" maxlength="30" value="{{ $company->fbr_sales_tax_registration_number }}"></label>
                        <label class="block mt-3">Registered tax office / formation<input class="block w-full rounded text-black" name="fbr_tax_office" maxlength="150" value="{{ $company->fbr_tax_office }}"></label>
                        <p class="text-xs mt-2">Use the actual STRN; NTN / CNIC / business registration are separate identifiers. Fiscal receipt details remain visible even when display preferences are off.</p>
                        <input type="text" name="fbr_pos_id" value="{{ $company->fbr_pos_id }}" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-white text-sm focus:ring-blue-500 focus:border-blue-500" placeholder="{{ __('pos.ph_eg_196339') }}">
                        <p class="text-xs text-gray-400 mt-1">{{ __('pos.fbr_pos_registration_id_hint') }}</p>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600 dark:text-gray-400 mb-1">{{ __('pos.fbr_access_code') }}</label>
                        <input type="text" name="fbr_access_code" autocomplete="off" data-lpignore="true" data-form-type="other" data-1p-ignore class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-white text-sm focus:ring-blue-500 focus:border-blue-500" placeholder="{{ $maskedAccessCode ?: __('pos.ph_iris_access_code') }}">
                        @if($maskedAccessCode)
                        <p class="text-xs text-gray-400 mt-1">{{ __('pos.current_access_code_hint', ['code' => $maskedAccessCode]) }}</p>
                        @else
                        <p class="text-xs text-gray-400 mt-1">{!! __('pos.fbr_access_code_hint') !!}</p>
                        @endif
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600 dark:text-gray-400 mb-1">{{ __('pos.fbr_pos_token') }} <span class="text-red-500">*</span></label>
                        <input type="text" name="fbr_pos_token" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-white text-sm focus:ring-blue-500 focus:border-blue-500" placeholder="{{ $maskedPosToken ?: __('pos.ph_enter_fbr_ims_token') }}">
                        @if($maskedPosToken)
                        <p class="text-xs text-gray-400 mt-1">{{ __('pos.current_token_hint', ['token' => $maskedPosToken]) }}</p>
                        @else
                        <p class="text-xs text-gray-400 mt-1">{{ __('pos.fbr_pos_token_hint') }}</p>
                        @endif
                    </div>
                    @if(!$isAgentMode)
                    <div class="bg-blue-50 dark:bg-blue-900/20 border border-blue-200 dark:border-blue-800 rounded-lg p-3">
                        <p class="text-xs text-blue-700 dark:text-blue-400">
                            <strong>{{ __('pos.fbr_ims_pos_endpoints') }}</strong><br>
                            Sandbox: https://esp.fbr.gov.pk:8244/FBR/v1/api/Live/PostData<br>
                            Production: https://gw.fbr.gov.pk/imsp/v1/api/Live/PostData
                        </p>
                    </div>
                    @else
                    <div class="bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 rounded-lg p-3">
                        <p class="text-xs text-amber-800 dark:text-amber-300"><strong>{{ __('pos.fbr_local_ims_endpoint_class') }}</strong><br>{{ __('pos.fbr_local_ims_endpoint_hint') }}</p>
                    </div>
                    @endif
                    <div class="flex items-center gap-3">
                        <button type="submit" class="px-6 py-2 bg-blue-600 text-white text-sm rounded-lg hover:bg-blue-700 transition">{{ __('pos.save_settings') }}</button>
                        <button type="button" onclick="testFbrConnection()" id="testBtn" class="px-6 py-2 bg-gray-600 text-white text-sm rounded-lg hover:bg-gray-700 transition">
                            {{ __('pos.test_connection') }}
                        </button>
                    </div>
                </form>
                <div id="testResult" class="mt-3 hidden">
                    <div id="testResultContent" class="p-3 rounded-lg text-sm"></div>
                </div>
            </div>

            @if($isAgentMode)
            <div class="bg-white dark:bg-gray-900 rounded-xl border border-blue-200 dark:border-blue-800 shadow-md p-5">
                <div class="flex items-center justify-between mb-1 flex-wrap gap-2">
                    <h3 class="text-sm font-semibold text-gray-900 dark:text-white flex items-center gap-2">
                        {{ __('pos.connect_desktop_sync_agent') }}
                        <span class="text-[9px] px-1.5 py-0.5 bg-blue-600 text-white rounded font-bold uppercase tracking-wider">{{ __('pos.fiscal_device_badge') }}</span>
                    </h3>
                    @if($agentOnline)
                    <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full bg-emerald-500 text-white text-[10px] font-bold"><span class="w-1.5 h-1.5 rounded-full bg-white animate-pulse"></span> {{ __('pos.online_caps') }}</span>
                    @else
                    <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full bg-gray-500 text-white text-[10px] font-bold"><span class="w-1.5 h-1.5 rounded-full bg-gray-300"></span> {{ __('pos.offline_caps') }}</span>
                    @endif
                </div>
                <p class="text-xs text-gray-500 dark:text-gray-400 mb-4">
                    {!! __('pos.fiscal_device_mode_blurb') !!}
                </p>

                {{-- 3 fields the agent needs to connect --}}
                <div class="space-y-3 mb-4">
                    <div>
                        <label class="block text-xs font-medium text-gray-600 dark:text-gray-400 mb-1">{{ __('pos.agent_field_server_url') }}</label>
                        <div class="flex gap-2">
                            <input type="text" id="agentServerUrl" readonly value="{{ url('/api/agent') }}" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-white text-xs font-mono focus:ring-blue-500 focus:border-blue-500">
                            <button type="button" onclick="copyField('agentServerUrl', this)" class="px-3 py-2 bg-gray-100 dark:bg-gray-800 hover:bg-gray-200 dark:hover:bg-gray-700 text-gray-700 dark:text-gray-200 text-xs rounded-lg whitespace-nowrap">Copy</button>
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600 dark:text-gray-400 mb-1">{{ __('pos.agent_field_company_id') }}</label>
                        <div class="flex gap-2">
                            <input type="text" id="agentCompanyId" readonly value="{{ $company->id }}" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-white text-xs font-mono focus:ring-blue-500 focus:border-blue-500">
                            <button type="button" onclick="copyField('agentCompanyId', this)" class="px-3 py-2 bg-gray-100 dark:bg-gray-800 hover:bg-gray-200 dark:hover:bg-gray-700 text-gray-700 dark:text-gray-200 text-xs rounded-lg whitespace-nowrap">Copy</button>
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600 dark:text-gray-400 mb-1">{{ __('pos.agent_field_api_key') }}</label>
                        <div class="flex gap-2">
                            <input type="password" id="agentKey" data-password-toggle-exempt="true" readonly value="{{ $company->agent_api_key ?? '' }}" placeholder="{{ __('pos.ph_agent_key_generated') }}" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-white text-xs font-mono focus:ring-blue-500 focus:border-blue-500">
                            <button type="button" onclick="toggleAgentKey()" id="agentKeyToggle" class="px-3 py-2 bg-gray-100 dark:bg-gray-800 hover:bg-gray-200 dark:hover:bg-gray-700 text-gray-700 dark:text-gray-200 text-xs rounded-lg whitespace-nowrap">{{ __('pos.show_word') }}</button>
                            <button type="button" onclick="copyField('agentKey', this)" class="px-3 py-2 bg-blue-600 text-white text-xs rounded-lg hover:bg-blue-700 transition whitespace-nowrap">Copy</button>
                        </div>
                        <p class="text-xs text-gray-400 mt-1">⚠️ {{ __('pos.agent_key_secret_warning') }}</p>
                    </div>
                </div>

                {{-- Download + regenerate --}}
                <div class="mb-4">
                    <label class="block text-xs font-medium text-gray-600 dark:text-gray-400 mb-1">{{ __('pos.download_desktop_sync_agent') }}</label>
                    <div class="flex flex-wrap gap-2">
                        <a href="{{ route('fbrpos.agent.download') }}?type=exe"
                           class="inline-flex items-center gap-1.5 px-3 py-2 bg-blue-600 text-white text-xs font-semibold rounded-lg hover:bg-blue-700 transition">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                            {{ __('pos.download_agent_exe') }}
                        </a>
                        <a href="{{ route('fbrpos.agent.download') }}?type=zip"
                           class="inline-flex items-center gap-1.5 px-3 py-2 border border-blue-300 dark:border-blue-700 text-blue-700 dark:text-blue-400 text-xs font-semibold rounded-lg hover:bg-blue-50 dark:hover:bg-blue-900/20 transition">
                            {{ __('pos.portable_zip') }}
                        </a>
                        @if($company->agent_api_key)
                        <form method="POST" action="{{ route('fbrpos.settings') }}" onsubmit="return confirm(@js(__('pos.confirm_regenerate_agent_key')))" class="inline">
                            @csrf
                            <input type="hidden" name="fbr_pos_environment" value="{{ $company->fbr_pos_environment ?? 'sandbox' }}">
                            <input type="hidden" name="regenerate_agent_key" value="1">
                            <button type="submit" class="inline-flex items-center gap-1.5 px-3 py-2 border border-amber-300 dark:border-amber-700 text-amber-700 dark:text-amber-400 text-xs font-semibold rounded-lg hover:bg-amber-50 dark:hover:bg-amber-900/20 transition">{{ __('pos.regenerate_key') }}</button>
                        </form>
                        @endif
                    </div>
                    <p class="text-xs text-gray-400 mt-1">{!! __('pos.agent_install_hint') !!}</p>
                    {{-- Task 1403: this card only renders in fiscal_device mode, but the agent
                         itself is mode-independent (silent printing needs it either way).
                         Send admins to the dedicated page that is always reachable. --}}
                    <a href="{{ route('fbrpos.agent') }}" class="inline-flex items-center gap-1 mt-2 text-xs font-bold text-blue-600 dark:text-blue-400 hover:underline">
                        <svg class="w-3 h-3 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7l5 5m0 0l-5 5m5-5H6"/></svg>
                        {{ __('pos.fbr_printer_open_agent_page') }}
                    </a>
                </div>

                <div class="grid grid-cols-2 gap-3 text-sm mb-4">
                    <div class="flex flex-col">
                        <span class="text-gray-500 text-xs">{{ __('pos.agent_word') }}</span>
                        <span class="{{ $company->agent_enabled ? 'text-blue-600 font-semibold' : 'text-red-500' }}">{{ $company->agent_enabled ? __('pos.enabled_word') : __('pos.disabled_word') }}</span>
                    </div>
                    <div class="flex flex-col">
                        <span class="text-gray-500 text-xs">{{ __('pos.last_seen') }}</span>
                        <span class="text-gray-900 dark:text-white">{{ $company->agent_last_seen ? \Carbon\Carbon::parse($company->agent_last_seen)->diffForHumans() : __('pos.never_connected') }}</span>
                    </div>
                </div>

                <div class="bg-blue-50 dark:bg-blue-900/20 border border-blue-200 dark:border-blue-800 rounded-lg p-3">
                    <p class="text-xs font-semibold text-blue-700 dark:text-blue-400 mb-1">📖 {{ __('pos.agent_connect_howto_title') }}</p>
                    <ol class="text-xs text-blue-700 dark:text-blue-400 list-decimal list-inside space-y-0.5">
                        <li>{!! __('pos.agent_step_1') !!}</li>
                        <li>{!! __('pos.agent_step_2') !!}</li>
                        <li>{!! __('pos.agent_step_3') !!}</li>
                        <li>{!! __('pos.agent_step_4') !!}</li>
                        <li>{{ __('pos.agent_step_5') }}</li>
                    </ol>
                </div>
            </div>
            @endif

            <div class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 shadow-md p-5">
                <h3 class="text-sm font-semibold text-gray-900 dark:text-white mb-2">{{ __('pos.confidential_pin') }}</h3>
                <p class="text-xs text-gray-500 dark:text-gray-400 mb-4">{{ __('pos.confidential_pin_desc') }}</p>

                @php $hasPinSet = !empty($company->confidential_pin); @endphp
                @if($hasPinSet)
                <div class="flex items-center gap-2 mb-4 p-3 rounded-lg bg-blue-50 dark:bg-blue-900/20">
                    <svg class="w-5 h-5 text-blue-600" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/></svg>
                    <span class="text-sm font-medium text-blue-700 dark:text-blue-400">{{ __('pos.pin_is_set_and_active') }}</span>
                </div>
                @endif

                <form method="POST" action="{{ route('fbrpos.settings') }}" class="space-y-3">
                    @csrf
                    <input type="hidden" name="pin_update" value="1">
                    <input type="hidden" name="fbr_pos_environment" value="{{ $company->fbr_pos_environment ?? 'sandbox' }}">
                    <div>
                        <label class="block text-xs font-medium text-gray-600 dark:text-gray-400 mb-1">{{ $hasPinSet ? __('pos.change_pin') : __('pos.set_pin') }} {{ __('pos.four_to_six_digits') }}</label>
                        <input type="password" name="confidential_pin" maxlength="6" pattern="\d{4,6}" placeholder="{{ __('pos.ph_enter_4_6_digit_pin') }}" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-white text-sm focus:ring-blue-500 focus:border-blue-500">
                    </div>
                    <div class="flex gap-2">
                        <button type="submit" class="px-4 py-2 bg-blue-600 text-white text-sm rounded-lg hover:bg-blue-700 transition">{{ $hasPinSet ? __('pos.update_pin') : __('pos.set_pin') }}</button>
                        @if($hasPinSet)
                        <button type="submit" name="remove_pin" value="1" onclick="return confirm(@js(__('pos.confirm_remove_pin')))" class="px-4 py-2 bg-red-600 text-white text-sm rounded-lg hover:bg-red-700 transition">{{ __('pos.remove_pin') }}</button>
                        @endif
                    </div>
                </form>
            </div>

            @if(!$company->isLocalCollectionPilot())
            {{-- 📦 Peti (Wholesale) Rate (Task 1414): the ONE per-company switch +
                 the single "munafa %". OFF by default. Below the switch is the
                 "reh gaye" list of bulk-selling products that still need pack
                 size or cost — the owner only fixes these few. --}}
            @php $petiOn = (bool) ($company->fbr_peti_rate_enabled ?? false); @endphp
            <div class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 shadow-md p-5"
                 x-data="{ petiOn: {{ $petiOn ? 'true' : 'false' }} }">
                <h3 class="text-sm font-semibold text-gray-900 dark:text-white mb-2">{{ __('pos.fbr_peti_title') }}</h3>
                <p class="text-xs text-gray-500 dark:text-gray-400 mb-4">{{ __('pos.fbr_peti_desc') }}</p>
                <form method="POST" action="{{ route('fbrpos.settings') }}" class="space-y-4">
                    @csrf
                    <input type="hidden" name="peti_rate_update" value="1">
                    <label class="flex items-start gap-3 p-3 rounded-lg border cursor-pointer transition"
                           :class="petiOn ? 'border-emerald-500 bg-emerald-50 dark:bg-emerald-900/20' : 'border-gray-200 dark:border-gray-700'">
                        <input type="checkbox" name="peti_rate_enabled" value="1" x-model="petiOn" class="mt-0.5 text-emerald-600 focus:ring-emerald-500 rounded">
                        <span>
                            <span class="block text-sm font-medium text-gray-900 dark:text-white">{{ __('pos.fbr_peti_switch_label') }}</span>
                            <span class="block text-xs text-gray-500 dark:text-gray-400">{{ __('pos.fbr_peti_switch_hint') }}</span>
                        </span>
                    </label>
                    <div x-show="petiOn" x-cloak>
                        <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('pos.fbr_peti_margin_label') }}</label>
                        <input type="number" name="peti_margin_pct" min="0" max="100" step="0.01"
                               value="{{ old('peti_margin_pct', $company->fbr_peti_margin_pct ?? '3.00') }}"
                               class="w-32 rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-800 dark:text-white shadow-sm focus:ring-emerald-500 focus:border-emerald-500">
                        <p class="text-[11px] text-gray-500 dark:text-gray-400 mt-0.5">{{ __('pos.fbr_peti_margin_hint') }}</p>
                    </div>
                    <button type="submit" class="px-4 py-2 bg-emerald-600 text-white text-sm rounded-lg hover:bg-emerald-700 transition">{{ __('pos.save_btn') }}</button>
                </form>

                @if($petiOn)
                <div class="mt-5 pt-4 border-t border-gray-100 dark:border-gray-800">
                    <h4 class="text-sm font-semibold text-gray-900 dark:text-white mb-1">{{ __('pos.fbr_peti_gaps_title') }}</h4>
                    <p class="text-xs text-gray-500 dark:text-gray-400 mb-3">{{ __('pos.fbr_peti_gaps_desc') }}</p>
                    @if(empty($petiGaps))
                        <p class="text-xs text-emerald-600 dark:text-emerald-400 font-medium">{{ __('pos.fbr_peti_gaps_empty') }}</p>
                    @else
                        <ul class="space-y-2">
                            @foreach($petiGaps as $gap)
                            <li class="flex items-center justify-between gap-2 text-sm">
                                <span class="text-gray-800 dark:text-gray-100 truncate">{{ $gap['name'] }}</span>
                                <span class="flex items-center gap-2 shrink-0">
                                    @if($gap['missing_pack'])
                                        <span class="text-[10px] font-semibold text-amber-700 bg-amber-100 dark:bg-amber-900/30 dark:text-amber-300 px-1.5 py-0.5 rounded">{{ __('pos.fbr_peti_gaps_missing_pack') }}</span>
                                    @endif
                                    @if($gap['missing_cost'])
                                        <span class="text-[10px] font-semibold text-rose-700 bg-rose-100 dark:bg-rose-900/30 dark:text-rose-300 px-1.5 py-0.5 rounded">{{ __('pos.fbr_peti_gaps_missing_cost') }}</span>
                                    @endif
                                    <a href="{{ route('fbrpos.products.edit', $gap['id']) }}" class="text-xs text-blue-600 dark:text-blue-400 hover:underline font-semibold">{{ __('pos.fbr_peti_gaps_fix') }}</a>
                                </span>
                            </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
                @endif
            </div>

            @endif

            <div class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 shadow-md p-5">
                <h3 class="text-sm font-semibold text-gray-900 dark:text-white mb-2">{{ __('pos.fbr_registration_details') }}</h3>
                <p class="text-xs text-gray-500 dark:text-gray-400 mb-4">{{ __('pos.fbr_registration_details_desc') }}</p>
                <div class="space-y-3 text-sm">
                    <div class="flex justify-between">
                        <span class="text-gray-500">{{ __('pos.seller_ntn_cnic') }}</span>
                        <span class="text-gray-900 dark:text-white font-mono">{{ $company->fbr_registration_no ?: ($company->ntn ?? __('pos.not_set')) }}</span>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-gray-500">{{ __('pos.fbr_business_name') }}</span>
                        <span class="text-gray-900 dark:text-white">{{ $company->fbr_business_name ?: ($company->name ?? __('pos.not_set')) }}</span>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-gray-500">{{ __('pos.province') }}</span>
                        <span class="text-gray-900 dark:text-white">{{ $company->province ?? __('pos.not_set') }}</span>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-gray-500">{{ __('pos.address_label') }}</span>
                        <span class="text-gray-900 dark:text-white text-right max-w-[60%]">{{ $company->address ?? __('pos.not_set') }}</span>
                    </div>
                </div>
            </div>
        </div>

        <div class="space-y-6">
            <div class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 shadow-md p-5">
                <h3 class="text-sm font-semibold text-gray-900 dark:text-white mb-4">{{ __('pos.th_status') }}</h3>
                <div class="space-y-3 text-sm">
                    <div class="flex justify-between">
                        <span class="text-gray-500">{{ __('pos.fbr_pos') }}</span>
                        <span class="{{ $company->fbr_pos_enabled ? 'text-blue-600 font-semibold' : 'text-red-500' }}">
                            {{ $company->fbr_pos_enabled ? __('pos.enabled_word') : __('pos.disabled_word') }}
                        </span>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-gray-500">{{ __('pos.environment_label') }}</span>
                        <span class="text-gray-900 dark:text-white">{{ \App\Services\FbrPosSubmissionEvidenceService::requestedEnvironmentLabel($company) }}</span>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-gray-500">{{ __('pos.pos_id') }}</span>
                        <span class="text-gray-900 dark:text-white">{{ $company->fbr_pos_id ?? __('pos.not_set') }}</span>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-gray-500">{{ __('pos.pos_token') }}</span>
                        <span class="{{ $maskedPosToken ? 'text-blue-600 font-semibold' : 'text-red-500' }}">
                            {{ $maskedPosToken ? __('pos.configured') : __('pos.not_set') }}
                        </span>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-gray-500">{{ __('pos.connection') }}</span>
                        <span class="text-blue-600 font-semibold">{{ ($company->fbr_connection_mode ?? 'cloud') === 'fiscal_device' ? __('pos.fiscal_device_local') : __('pos.ims_pos_direct_cloud') }}</span>
                    </div>
                </div>
            </div>

            @if($isAgentMode)
            @php
                $fbrDiag = $fbrSubmissionDiagnostics ?? [
                    'requested_environment' => $company->fbr_pos_environment ?? 'sandbox',
                    'local_environment_proof' => 'unknown',
                    'pos_id_state' => 'unknown',
                    'pos_id_mask' => null,
                    'local_acceptance_state' => 'unknown',
                    'central_verification_state' => 'unknown',
                    'last_evidence_at' => null,
                ];
            @endphp
            <div class="bg-white dark:bg-gray-900 rounded-xl border border-amber-200 dark:border-amber-800 shadow-md p-5"
                 data-fbr-environment-proof="{{ $fbrDiag['local_environment_proof'] }}"
                 data-fbr-posid-state="{{ $fbrDiag['pos_id_state'] }}"
                 data-fbr-central-state="{{ $fbrDiag['central_verification_state'] }}">
                <h3 class="text-sm font-semibold text-gray-900 dark:text-white mb-2">{{ __('pos.fbr_submission_evidence_title') }}</h3>
                <p class="text-xs text-amber-700 dark:text-amber-300 mb-4">{{ __('pos.fbr_submission_evidence_hint') }}</p>
                <div class="space-y-3 text-sm">
                    <div class="flex justify-between gap-4"><span class="text-gray-500">{{ __('pos.fbr_requested_environment') }}</span><span class="text-right text-gray-900 dark:text-white">{{ \App\Services\FbrPosSubmissionEvidenceService::requestedEnvironmentLabel($company) }}</span></div>
                    <div class="flex justify-between gap-4"><span class="text-gray-500">{{ __('pos.fbr_local_environment_proof') }}</span><span class="text-right font-semibold text-amber-600">{{ __('pos.fbr_evidence_' . $fbrDiag['local_environment_proof']) }}</span></div>
                    <div class="flex justify-between gap-4"><span class="text-gray-500">{{ __('pos.fbr_posid_evidence') }}</span><span class="text-right {{ $fbrDiag['pos_id_state'] === 'drift' ? 'text-red-600 font-semibold' : 'text-gray-900 dark:text-white' }}">{{ __('pos.fbr_posid_' . $fbrDiag['pos_id_state']) }}{{ $fbrDiag['pos_id_mask'] ? ' · ' . $fbrDiag['pos_id_mask'] : '' }}</span></div>
                    <div class="flex justify-between gap-4"><span class="text-gray-500">{{ __('pos.fbr_local_acceptance') }}</span><span class="text-right text-gray-900 dark:text-white">{{ __('pos.fbr_evidence_' . $fbrDiag['local_acceptance_state']) }}</span></div>
                    <div class="flex justify-between gap-4"><span class="text-gray-500">{{ __('pos.fbr_central_verification') }}</span><span class="text-right font-semibold text-amber-600">{{ __('pos.fbr_evidence_' . $fbrDiag['central_verification_state']) }}</span></div>
                </div>
                <p class="mt-4 pt-3 border-t border-gray-100 dark:border-gray-800 text-[11px] text-gray-500 dark:text-gray-400">{{ __('pos.fbr_local_vs_central_hint') }}</p>
            </div>
            @endif

            <div class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 shadow-md p-5">
                <h3 class="text-sm font-semibold text-gray-900 dark:text-white mb-4">{{ __('pos.recent_fbr_logs') }}</h3>
                @forelse($fbrLogs as $log)
                <div class="border-b border-gray-100 dark:border-gray-800 last:border-0 py-2">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-medium {{ $log->status === 'success' ? 'text-blue-600' : ($log->status === 'failed' ? 'text-red-600' : 'text-amber-600') }}">
                            {{ strtoupper($log->status) }}
                        </span>
                        <span class="text-xs text-gray-400">{{ $log->created_at->diffForHumans() }}</span>
                    </div>
                    <p class="text-xs text-gray-500 mt-0.5">{{ __('pos.code_colon') }} {{ $log->response_code ?? 'N/A' }}</p>
                    @if($log->error_message)
                    <p class="text-xs text-red-400 mt-0.5 truncate">{{ Str::limit($log->error_message, 80) }}</p>
                    @endif
                </div>
                @empty
                <p class="text-xs text-gray-400">{{ __('pos.no_fbr_logs_yet') }}</p>
                @endforelse
            </div>
        </div>
    </div>
</div>

<script>
function copyField(id, btn) {
    const input = document.getElementById(id);
    if (!input || input.value === '') return;
    const wasPassword = input.type === 'password';
    navigator.clipboard.writeText(input.value).then(() => {
        const orig = btn.textContent;
        btn.textContent = @js(__('pos.copied_tick'));
        setTimeout(() => { btn.textContent = orig; }, 1500);
    }).catch(() => {
        input.type = 'text';
        input.select();
        input.setSelectionRange(0, 99999);
        document.execCommand('copy');
        if (wasPassword) input.type = 'password';
    });
}

function toggleAgentKey() {
    const input = document.getElementById('agentKey');
    const btn = document.getElementById('agentKeyToggle');
    if (!input) return;
    if (input.type === 'password') { input.type = 'text'; if (btn) btn.textContent = @js(__('pos.hide_word')); }
    else { input.type = 'password'; if (btn) btn.textContent = @js(__('pos.show_word')); }
}

function testFbrConnection() {
    const btn = document.getElementById('testBtn');
    const resultDiv = document.getElementById('testResult');
    const resultContent = document.getElementById('testResultContent');

    btn.disabled = true;
    btn.textContent = @js(__('pos.testing_ellipsis'));
    btn.classList.add('opacity-50');
    resultDiv.classList.add('hidden');

    fetch('{{ route("fbrpos.testConnection") }}', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            'Accept': 'application/json',
        },
    })
    .then(r => r.json())
    .then(data => {
        resultDiv.classList.remove('hidden');
        if (data.success) {
            resultContent.className = 'p-3 rounded-lg text-sm bg-blue-50 dark:bg-blue-900/20 text-blue-700 dark:text-blue-400 border border-blue-200 dark:border-blue-800';
        } else {
            resultContent.className = 'p-3 rounded-lg text-sm bg-red-50 dark:bg-red-900/20 text-red-700 dark:text-red-400 border border-red-200 dark:border-red-800';
        }
        resultContent.textContent = data.message;
    })
    .catch(err => {
        resultDiv.classList.remove('hidden');
        resultContent.className = 'p-3 rounded-lg text-sm bg-red-50 dark:bg-red-900/20 text-red-700 dark:text-red-400 border border-red-200 dark:border-red-800';
        resultContent.textContent = @js(__('pos.connection_test_failed_prefix')) + err.message;
    })
    .finally(() => {
        btn.disabled = false;
        btn.textContent = @js(__('pos.test_connection'));
        btn.classList.remove('opacity-50');
    });
}
</script>
</x-fbr-pos-layout>
