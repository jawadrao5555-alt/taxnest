<!DOCTYPE html>
@php
    $tnInvoiceEditor = request()->routeIs('invoice.create') || request()->is('invoice/*/edit');
    $tnInvoiceHeaderInPage = request()->routeIs('invoice.show') || request()->is('invoice/*/edit', 'invoice/*/preview');
    $diUpdateUser = auth('web')->user();
    $diUpdateCompany = $diUpdateUser?->company_id ? \App\Models\Company::find($diUpdateUser->company_id) : null;
    $diUpdateState = null;
    if ($diUpdateCompany?->product_type === 'di' && $diUpdateCompany->status === 'approved'
        && $diUpdateUser->isPosAdmin()
        && \Illuminate\Support\Facades\Schema::hasTable('app_updates')
        && \Illuminate\Support\Facades\Schema::hasTable('app_update_seens')
        && \App\Models\SystemSetting::get('pos_whats_new_enabled', '1') === '1') {
        $diUpdateState = \App\Models\AppUpdate::bellForCompany($diUpdateCompany, 'di', (int) $diUpdateUser->id);
    }
    $diUpdateCanAcknowledge = $diUpdateState !== null
        && (bool) $diUpdateUser?->is_active
        && $diUpdateCompany?->company_status === 'active'
        && ($diUpdateCompany->onboarding_completed || $diUpdateCompany->is_internal_account)
        && !session('impersonation.readonly');
    $isDarkMode = auth()->check() && auth()->user()->dark_mode;
    $isInternal = auth()->check() && auth()->user()->company_id && optional(\App\Models\Company::find(auth()->user()->company_id))->is_internal_account;
    if ($isInternal && is_null(auth()->user()->dark_mode)) {
        auth()->user()->update(['dark_mode' => true]);
        $isDarkMode = true;
    }
@endphp
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="{{ $isDarkMode ? 'dark' : '' }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover{{ $tnInvoiceEditor ? ', interactive-widget=resizes-content' : '' }}">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta http-equiv="Cache-Control" content="no-cache, no-store, must-revalidate">
        <meta name="theme-color" content="#059669">
        <link rel="stylesheet" href="{{ asset('css/mobile.css?v=2.7') }}">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
        <meta name="apple-mobile-web-app-title" content="TaxNest Digital Invoice">
        <link rel="manifest" href="/manifest.json?v=2">
        <link rel="apple-touch-icon" href="/icons/tax-di/icon-192.png">
        <link rel="icon" type="image/png" sizes="192x192" href="/icons/tax-di/icon-192.png">
        <link rel="icon" type="image/png" sizes="512x512" href="/icons/tax-di/icon-512.png">

        <title>{{ config('app.name', 'TaxNest') }}</title>

        {{-- Fonts: non-blocking loader — never link a font stylesheet directly (see partials/font-css). --}}
        @include('partials.font-css', ['fontFamilies' => 'figtree:400,500,600,700|inter:300,400,500,600,700,800,900'])

        @vite(['resources/css/app.css', 'resources/js/app.js'])
        <link rel="stylesheet" href="{{ asset('css/taxnest-ui.css?v=1.1') }}">
        <script>
            setTimeout(function(){
                if(!window.__alpineStarted){
                    window.__alpineStarted=true;
                    var c=document.createElement('script');
                    c.src='https://cdn.jsdelivr.net/npm/@alpinejs/collapse@3.14.8/dist/cdn.min.js';
                    document.head.appendChild(c);
                    c.onload=function(){
                        var s=document.createElement('script');
                        s.src='https://cdn.jsdelivr.net/npm/alpinejs@3.14.8/dist/cdn.min.js';
                        document.head.appendChild(s);
                    };
                }
            }, 2000);
        </script>
        <script src="/vendor/chart.umd.min.js?v=4.4.0"></script>
        <script>if(document.documentElement.classList.contains('dark')){document.documentElement.style.colorScheme='dark';}</script>
        <style>
            :root {
                --card-radius: 14px;
                --card-shadow: 0 1px 3px rgba(0,0,0,0.06), 0 4px 12px rgba(0,0,0,0.04);
                --card-shadow-hover: 0 4px 16px rgba(0,0,0,0.10), 0 8px 24px rgba(0,0,0,0.06);
                --emerald-glow: 0 0 20px rgba(16,185,129,0.15);
            }
            html, body { -webkit-font-smoothing: antialiased; -moz-osx-font-smoothing: grayscale; text-rendering: optimizeLegibility; }
            body { letter-spacing: -0.011em; }
            h1, h2, h3, h4, h5, h6, .font-bold, .font-extrabold, .font-semibold { text-rendering: geometricPrecision; }
            .dark body { color: #f1f5f9; }
            .dark .text-gray-400 { color: #cbd5e1 !important; }
            .dark .text-gray-500 { color: #94a3b8 !important; }
            .dark .text-slate-400 { color: #cbd5e1 !important; }
            .dark .text-slate-500 { color: #94a3b8 !important; }
            /* Light-mode rescue: text-gray-400 on white surfaces reads as ghost text */
            .text-gray-400:not(svg):not(.text-gray-400-keep) { color: #6b7280; }
            .text-gray-300:not(svg):not(.text-gray-300-keep) { color: #9ca3af; }

            @keyframes fadeIn { from { opacity: 0; transform: translateY(6px); } to { opacity: 1; transform: translateY(0); } }
            @keyframes spin { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }
            @keyframes shimmer { 0% { background-position: -200% 0; } 100% { background-position: 200% 0; } }
            @keyframes pulseGlow { 0%, 100% { box-shadow: 0 0 0 0 rgba(16,185,129,0.2); } 50% { box-shadow: 0 0 12px 2px rgba(16,185,129,0.15); } }

            .page-fade { animation: fadeIn 0.2s ease-out; }

            .premium-card {
                background: white;
                border: 1px solid rgba(229,231,235,0.8);
                border-radius: var(--card-radius);
                box-shadow: var(--card-shadow);
                transition: all 0.2s ease;
            }
            .premium-card:hover {
                box-shadow: var(--card-shadow-hover);
                transform: translateY(-1px);
            }
            .dark .premium-card {
                background: rgba(17,24,39,0.7);
                border-color: rgba(55,65,81,0.6);
            }
            .dark .premium-card:hover { border-color: rgba(16,185,129,0.3); }

            .stat-card {
                border-radius: 16px;
                padding: 1.25rem;
                transition: all 0.2s ease;
                position: relative;
                overflow: hidden;
            }
            .stat-card:hover { transform: translateY(-2px); box-shadow: var(--card-shadow-hover); }

            .premium-hover { transition: all 0.2s ease; }
            .premium-hover:hover { transform: translateY(-2px); box-shadow: var(--card-shadow-hover); }

            .btn-premium {
                transition: all 0.2s cubic-bezier(0.4,0,0.2,1);
                box-shadow: 0 1px 3px rgba(0,0,0,0.1);
            }
            .btn-premium:hover { transform: translateY(-1px); box-shadow: 0 4px 12px rgba(0,0,0,0.15); }
            .btn-premium:active { transform: translateY(0); box-shadow: 0 1px 2px rgba(0,0,0,0.1); }

            .btn-loading { position: relative; pointer-events: none; opacity: 0.7; }
            .btn-loading::after { content: ''; position: absolute; right: 8px; top: 50%; width: 14px; height: 14px; margin-top: -7px; border: 2px solid transparent; border-top-color: currentColor; border-radius: 50%; animation: spin 0.6s linear infinite; }

            .sidebar-scroll::-webkit-scrollbar { width: 4px; }
            .sidebar-scroll::-webkit-scrollbar-thumb { background: rgba(156,163,175,0.3); border-radius: 4px; }
            .sidebar-scroll::-webkit-scrollbar-track { background: transparent; }
            .main-scroll::-webkit-scrollbar { width: 6px; }
            .main-scroll::-webkit-scrollbar-thumb { background: rgba(156,163,175,0.25); border-radius: 6px; }
            .main-scroll::-webkit-scrollbar-thumb:hover { background: rgba(156,163,175,0.45); }
            .main-scroll::-webkit-scrollbar-track { background: transparent; }

            .sidebar-link { transition: all 0.2s ease; border-radius: 10px; }
            .sidebar-link:hover { background-color: rgba(249,250,251,0.9); }
            .dark .sidebar-link:hover { background-color: rgba(75,85,99,0.85); color: #f3f4f6; }
            .sidebar-link.active {
                background: linear-gradient(135deg, rgba(16,185,129,0.12) 0%, rgba(20,184,166,0.06) 100%);
                font-weight: 600;
                border-left: 3px solid #10b981;
                padding-left: 13px;
                color: #047857;
            }
            .dark .sidebar-link.active {
                background: linear-gradient(135deg, rgba(16,185,129,0.32) 0%, rgba(20,184,166,0.18) 100%);
                border-left: 3px solid #34d399;
                padding-left: 13px;
                color: #ffffff;
                font-weight: 700;
                box-shadow: inset 0 0 0 1px rgba(52,211,153,0.25);
            }

            .premium-table th {
                font-weight: 700;
                text-transform: uppercase;
                letter-spacing: 0.05em;
                font-size: 0.68rem;
                color: #6b7280;
                padding: 0.6rem 0.75rem;
                border-bottom: 2px solid #e5e7eb;
                white-space: nowrap;
            }
            .dark .premium-table th { color: #9ca3af; border-bottom-color: #374151; }
            .premium-table td { padding: 0.6rem 0.75rem; }
            .premium-table tbody tr { transition: all 0.15s ease; }
            .premium-table tbody tr:hover { background-color: rgba(16,185,129,0.04); }
            .dark .premium-table tbody tr:hover { background-color: rgba(16,185,129,0.08); }

            .premium-badge {
                display: inline-flex;
                align-items: center;
                padding: 0.25rem 0.75rem;
                border-radius: 9999px;
                font-size: 0.7rem;
                font-weight: 700;
                letter-spacing: 0.02em;
            }

            .premium-input {
                border-radius: 10px;
                border: 1.5px solid #e5e7eb;
                transition: all 0.2s ease;
                font-size: 0.875rem;
            }
            .premium-input:focus {
                border-color: #10b981;
                box-shadow: 0 0 0 3px rgba(16,185,129,0.12);
                outline: none;
            }
            .dark .premium-input { border-color: #374151; background: #111827; }
            .dark .premium-input:focus { border-color: #34d399; box-shadow: 0 0 0 3px rgba(52,211,153,0.15); }

            .section-heading {
                font-size: 0.65rem;
                font-weight: 800;
                text-transform: uppercase;
                letter-spacing: 0.1em;
                color: #9ca3af;
            }
            .dark .section-heading { color: #6b7280; }

            [x-cloak] { display: none !important; }
        </style>
        {{-- Urdu-script UI font (Task 1287) — renders only when locale is 'ur'. --}}
        @include('partials.urdu-font')
        @include('partials.premium-ui')
        @if($tnInvoiceEditor)
            @include('partials.mobile-invoice-waiter-style')
        @endif
        <script src="/js/native-app-presentation.js?v=2"></script>
        <link rel="stylesheet" href="/css/native-app-presentation.css?v=2">
</head>
    <body class="tn-premium-shell h-screen overflow-hidden font-sans antialiased">
        @include('partials.consultant-banner')
        <x-pwa-init />
        @auth
        <div id="sidebarOverlay" class="fixed inset-0 bg-black/40 z-40 lg:hidden hidden" onclick="closeSidebar()"></div>

        <div class="flex h-full">
            <nav id="sidebarDrawer" class="fixed left-0 top-0 w-64 h-full overflow-y-auto z-40 bg-white dark:bg-gray-800 border-r border-gray-200 dark:border-gray-700 sidebar-scroll -translate-x-full lg:translate-x-0 transition-transform duration-200">
                <div class="absolute top-3 right-3 z-10 lg:hidden">
                    <button onclick="closeSidebar()" class="p-1.5 rounded-lg text-gray-400 hover:text-gray-600 dark:text-gray-400 hover:bg-gray-100 dark:hover:bg-gray-700 transition">
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>
                @include('layouts.navigation')
            </nav>

            <div class="flex flex-col h-full w-full min-w-0 lg:ml-64">
                <header class="sticky top-0 z-30 bg-white dark:bg-gray-900 border-b border-gray-200 dark:border-gray-800">
                    <div class="flex items-center justify-between h-14 px-4 sm:px-6">
                        <div class="flex items-center gap-3 flex-1 min-w-0">
                            <button onclick="toggleSidebar()" class="lg:hidden p-2 rounded-lg text-gray-500 hover:text-gray-700 hover:bg-gray-100 dark:text-gray-400 dark:hover:text-gray-200 dark:hover:bg-gray-700 transition">
                                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/></svg>
                            </button>
                            @if(!request()->routeIs('dashboard'))
                                <a href="{{ route('dashboard') }}" class="inline-flex items-center text-sm text-gray-500 hover:text-emerald-700 dark:text-gray-400 dark:hover:text-emerald-300 transition">
                                    <svg class="w-4 h-4 mr-1" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
                                    <span class="hidden sm:inline">Dashboard</span>
                                </a>
                            @endif
                            @isset($header)
                                @if($tnInvoiceHeaderInPage)
                                    <span class="text-sm font-semibold text-gray-700 dark:text-gray-200 truncate">Invoice</span>
                                @else
                                    <div class="text-sm flex-1 min-w-0">{{ $header }}</div>
                                @endif
                            @endisset
                        </div>
                        <div class="flex items-center gap-3">
                            {{-- Admin impersonation marker sits IN the bar (26 Aug 2026):
                                 as a floating pill it covered whatever was underneath it. --}}
                            @include('partials.impersonation-banner')
                            <span class="hidden sm:inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium
                                @if(auth()->user()->role === 'super_admin') bg-purple-100 text-purple-800 dark:bg-purple-900/30 dark:text-purple-300
                                @elseif(auth()->user()->role === 'company_admin') bg-blue-100 text-blue-800 dark:bg-blue-900/30 dark:text-blue-300
                                @elseif(auth()->user()->role === 'employee') bg-green-100 text-green-800 dark:bg-green-900/30 dark:text-green-300
                                @else bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-300
                                @endif">
                                {{ ucfirst(str_replace('_', ' ', auth()->user()->role)) }}
                            </span>
                            @if($diUpdateState)
                                @include('partials.di-update-bell', [
                                    'whatsNewList' => $diUpdateState['updates'], 'whatsNewSeenIds' => $diUpdateState['seenIds'],
                                    'whatsNewUnseenIds' => $diUpdateState['unseenIds'], 'whatsNewUnseenCount' => count($diUpdateState['unseenIds']),
                                ])
                            @endif
                            {{-- Prominent nav-level Download App button — native prompt first, instructions fallback, installed state --}}
                            <x-pwa-install-menu-item color="emerald" app-name="TaxNest Digital Invoice" label="Download App" item-class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-emerald-600 text-white text-xs font-bold rounded-lg hover:bg-emerald-700 shadow-sm transition" />
                            {{-- App update / refresh control — always visible, badges when update available --}}
                            <x-pwa-refresh-btn color="emerald" variant="light" />
                            <x-dropdown align="right" width="48">
                                <x-slot name="trigger">
                                    <button class="flex items-center gap-2 px-3 py-1.5 rounded-lg text-sm font-medium text-gray-600 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-700 transition">
                                        <span class="w-7 h-7 rounded-full bg-emerald-100 dark:bg-emerald-900/30 flex items-center justify-center text-emerald-700 dark:text-emerald-400 text-xs font-bold">{{ strtoupper(substr(Auth::user()->name, 0, 1)) }}</span>
                                        <span class="hidden sm:inline">{{ Auth::user()->name }}</span>
                                        <svg class="w-4 h-4 text-gray-400" fill="none" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" fill="currentColor"/></svg>
                                    </button>
                                </x-slot>
                                <x-slot name="content">
                                    <x-dropdown-link :href="route('profile.edit')">Profile</x-dropdown-link>
                                    {{-- PWA install — always visible --}}
                                    <x-pwa-install-menu-item color="emerald" app-name="TaxNest Digital Invoice" label="Install App on this Device" item-class="w-full px-4 py-2 text-start text-sm leading-5 text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-800 focus:outline-none transition duration-150 ease-in-out flex items-center gap-2" />
                                    <form method="POST" action="{{ route('toggle.dark-mode') }}">
                                        @csrf
                                        <x-dropdown-link href="#" onclick="event.preventDefault(); this.closest('form').submit();">
                                            {{ auth()->user()->dark_mode ? 'Light Mode' : 'Dark Mode' }}
                                        </x-dropdown-link>
                                    </form>
                                    <form method="POST" action="{{ route('logout') }}">
                                        @csrf
                                        <x-dropdown-link :href="route('logout')" onclick="event.preventDefault(); this.closest('form').submit();">Log Out</x-dropdown-link>
                                    </form>
                                </x-slot>
                            </x-dropdown>
                        </div>
                    </div>
                    @if($diUpdateCompany?->product_type === 'di')
                        <p class="hidden tn-di-native-brand px-4 py-1 text-sm font-bold text-gray-900 dark:text-white sm:px-6">TaxNest Digital Invoices</p>
                        <div data-di-fbr-environment class="border-t border-gray-100 dark:border-gray-800 px-4 py-1 text-xs font-semibold text-gray-700 dark:text-gray-200 sm:px-6">
                            FBR {{ match ($diUpdateCompany->fbr_environment ?? 'sandbox') {
                                'sandbox' => 'Sandbox', 'production' => 'Production', default => 'environment unknown',
                            } }}
                        </div>
                    @endif
                </header>

                @if(auth()->check() && auth()->user()->company_id)
                    @php $currentCompany = \App\Models\Company::find(auth()->user()->company_id); @endphp
                    @if($currentCompany && $currentCompany->status === 'pending')
                    <div class="bg-amber-500 text-white py-3 px-4">
                        <div class="max-w-7xl mx-auto flex items-center justify-center gap-2 text-sm font-semibold">
                            <svg class="w-5 h-5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                            <span>Account Approval Pending — Aap features dekh sakte hain lekin koi action nahi kar sakte jab tak admin approve na kare.</span>
                        </div>
                    </div>
                    @endif
                    @if($currentCompany && ($currentCompany->status === 'suspended' || $currentCompany->company_status === 'suspended'))
                    <div class="bg-red-600 text-white text-center py-2 px-4 text-sm font-medium">
                        Your company has been suspended. Please contact support.
                    </div>
                    @endif
                @endif

                <x-trial-reminder-banner />
                <x-payment-status-banner />
                <x-domain-move-notice />

                @php
                    // DI Android app banners — both wrapped in try/catch so any failure
                    // never breaks the DI panel. Placement before <main> per top-banner-clipping rule.
                    $diApkBannerShow = false; $diApkLatestVer = '';
                    try {
                        $uaDiApk = request()->userAgent() ?? '';
                        if (preg_match('/TaxNestDIApp\/(\d+(?:\.\d+)*)/', $uaDiApk, $mDiApk)) {
                            $diApkLatestVer = trim((string) \App\Models\SystemSetting::get('di_app_latest_version', ''));
                            if ($diApkLatestVer !== '' && version_compare($mDiApk[1], $diApkLatestVer, '<')) {
                                $diApkBannerShow = true;
                            }
                        }
                    } catch (\Throwable $e) { /* never break the DI panel */ }

                    // Nudge: shown to Android browsers that are NOT the DI shell.
                    // Gated on di_app_latest_version being set — empty = APK not
                    // yet released, nothing shown to anyone.
                    $diApkNudgeShow = false;
                    try {
                        $uaDiNudge = request()->userAgent() ?? '';
                        $diNudgeGateVer = trim((string) \App\Models\SystemSetting::get('di_app_latest_version', ''));
                        $diApkNudgeShow = $diNudgeGateVer !== ''
                            && stripos($uaDiNudge, 'Android') !== false
                            && stripos($uaDiNudge, 'TaxNestDIApp') === false;
                    } catch (\Throwable $e) { /* never break the DI panel */ }
                @endphp

                {{-- Update banner: DI shell users on an older APK version --}}
                @if($diApkBannerShow)
                <div class="bg-emerald-700 text-white py-2.5 px-4">
                    <div class="max-w-7xl mx-auto flex items-center justify-center gap-2 text-sm font-semibold flex-wrap">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                        <span>TaxNest DI app ka naya version ({{ $diApkLatestVer }}) available hai —</span>
                        <a href="{{ url('downloads/taxnest-di.apk') }}" class="underline font-bold hover:no-underline">abhi update karein</a>
                    </div>
                </div>
                @endif

                {{-- Download nudge: Android browsers not already in the DI shell.
                     Dismissed once via localStorage (no POST, safe for any role/state). --}}
                @if($diApkNudgeShow)
                <div id="di-apk-nudge" class="bg-emerald-50 dark:bg-emerald-900/30 border-b border-emerald-200 dark:border-emerald-800 py-2.5 px-4">
                    <div class="max-w-7xl mx-auto flex items-center justify-between gap-3 flex-wrap">
                        <div class="flex items-center gap-2 text-sm text-emerald-800 dark:text-emerald-200">
                            <svg class="w-4 h-4 flex-shrink-0 text-emerald-600" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 18h.01M8 21h8a2 2 0 002-2V5a2 2 0 00-2-2H8a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg>
                            <span>TaxNest DI Android app available hai — better experience ke liye install karein.</span>
                        </div>
                        <div class="flex items-center gap-3 flex-shrink-0">
                            <a href="{{ url('downloads/taxnest-di.apk') }}" class="inline-flex items-center px-3 py-1 bg-emerald-600 text-white text-xs font-bold rounded-lg hover:bg-emerald-700 transition">Download APK</a>
                            <button onclick="localStorage.setItem('di-apk-nudge-dismissed','1');document.getElementById('di-apk-nudge').remove();" class="text-xs text-emerald-600 dark:text-emerald-400 hover:underline">Dismiss</button>
                        </div>
                    </div>
                </div>
                <script>if(localStorage.getItem('di-apk-nudge-dismissed')==='1'){var n=document.getElementById('di-apk-nudge');if(n)n.remove();}</script>
                @endif

                <main class="flex-1 min-w-0 overflow-y-auto p-4 sm:p-6 main-scroll bg-gray-50 dark:bg-gray-950 page-fade" @if($tnInvoiceEditor) data-tn-invoice-editor @endif>
                    @if($tnInvoiceHeaderInPage && isset($header))
                        {{-- Render the single invoice toolbar in page flow, never inside the fixed-height app bar. --}}
                        <div class="max-w-7xl mx-auto w-full min-w-0 mb-6">
                            {{ $header }}
                        </div>
                    @endif
                    @if(session('success'))
                        <div class="max-w-7xl mx-auto mb-4">
                            <div class="bg-green-50 dark:bg-green-900/30 border border-green-200 dark:border-green-800 text-green-700 dark:text-green-300 px-4 py-3 rounded-lg">
                                {{ session('success') }}
                            </div>
                        </div>
                    @endif

                    @if(session('error'))
                        <div class="max-w-7xl mx-auto mb-4">
                            <div class="bg-red-50 dark:bg-red-900/30 border border-red-200 dark:border-red-800 text-red-700 dark:text-red-300 px-4 py-3 rounded-lg">
                                {{ session('error') }}
                            </div>
                        </div>
                    @endif

                    {{ $slot }}
                    <x-software-version />
                </main>
            </div>
        </div>
        @else
        {{ $slot }}
        @endauth

        <div id="pwa-install-popup" class="hidden fixed bottom-6 right-6 z-50 bg-white dark:bg-gray-800 rounded-2xl shadow-md border border-gray-200 dark:border-gray-700 p-5 max-w-sm">
            <div class="flex items-start space-x-4">
                <div class="p-3 bg-gradient-to-br from-emerald-500 to-teal-600 rounded-xl shadow-sm">
                    <svg class="w-6 h-6 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                </div>
                <div class="flex-1">
                    <h4 class="text-sm font-bold text-gray-900 dark:text-white">Install TaxNest App</h4>
                    <p class="text-xs text-gray-500 dark:text-gray-400 mt-1">Get instant access from your home screen with offline support.</p>
                    <div class="flex items-center space-x-2 mt-3">
                        <button onclick="installPwa()" class="px-4 py-1.5 bg-emerald-600 text-white text-xs font-bold rounded-lg hover:bg-emerald-700 transition">Install</button>
                        <button onclick="dismissInstallPopup()" class="px-3 py-1.5 text-gray-500 text-xs font-medium hover:text-gray-700 dark:text-gray-300 transition">Later</button>
                    </div>
                </div>
            </div>
        </div>

        <div id="offline-badge" class="hidden fixed bottom-4 left-4 z-50 bg-amber-500 text-white text-xs font-bold px-3 py-1.5 rounded-full shadow-md">
            <svg class="w-3.5 h-3.5 inline mr-1" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18.364 5.636a9 9 0 010 12.728m-2.829-2.829a5 5 0 010-7.07m-2.828 2.829a1 1 0 010 1.414"/></svg>
            Offline
        </div>

        <script>
            function toggleSidebar() {
                document.getElementById('sidebarDrawer').classList.toggle('-translate-x-full');
                document.getElementById('sidebarOverlay').classList.toggle('hidden');
            }
            function closeSidebar() {
                document.getElementById('sidebarDrawer').classList.add('-translate-x-full');
                document.getElementById('sidebarOverlay').classList.add('hidden');
            }

            document.addEventListener('DOMContentLoaded', function() {
                var firstErr = document.querySelector('.text-red-700, .text-red-600, .border-red-200, [class*="bg-red-"]');
                if (firstErr && firstErr.closest('.max-w-7xl')) { firstErr.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
                document.querySelectorAll('form:not(.no-auto-loading)').forEach(function(form) {
                    form.addEventListener('submit', function() {
                        var btn = form.querySelector('button[type="submit"]');
                        if (btn && !btn.classList.contains('btn-loading')) { btn.classList.add('btn-loading'); }
                    });
                });
            });

            if ('serviceWorker' in navigator) {
                // updateViaCache: 'none' ensures the SW file itself is never browser-cached → instant updates
                navigator.serviceWorker.register('/sw.js', { scope: '/', updateViaCache: 'none' }).catch(() => {});
            }
            // Install UI driven by the centralized PWA initializer (single beforeinstallprompt handler).
            function tnRevealLegacyInstallUi() {
                const btn = document.getElementById('pwa-install-btn');
                if (btn) btn.classList.remove('hidden');
                const popup = document.getElementById('pwa-install-popup');
                if (popup && !localStorage.getItem('pwa-install-dismissed')) {
                    setTimeout(() => popup.classList.remove('hidden'), 2000);
                }
            }
            if (window.tnPwaCanInstall) tnRevealLegacyInstallUi();
            document.addEventListener('tn-pwa-can-install', tnRevealLegacyInstallUi);
            document.addEventListener('tn-pwa-installed', () => {
                const btn = document.getElementById('pwa-install-btn');
                if (btn) btn.classList.add('hidden');
                const popup = document.getElementById('pwa-install-popup');
                if (popup) popup.classList.add('hidden');
            });
            async function installPwa() {
                if (typeof window.tnPwaPromptInstall !== 'function') return;
                await window.tnPwaPromptInstall();
                const popup = document.getElementById('pwa-install-popup');
                if (popup) popup.classList.add('hidden');
            }
            function dismissInstallPopup() {
                const popup = document.getElementById('pwa-install-popup');
                if (popup) popup.classList.add('hidden');
                localStorage.setItem('pwa-install-dismissed', '1');
            }
            window.addEventListener('online', () => {
                const badge = document.getElementById('offline-badge');
                if (badge) badge.classList.add('hidden');
            });
            window.addEventListener('offline', () => {
                const badge = document.getElementById('offline-badge');
                if (badge) badge.classList.remove('hidden');
            });
        </script>

        @if(!empty($companyPendingApproval))
        <style>
            .pending-overlay-wrapper { position: relative; }
            form button[type="submit"],
            a[href*="/store"], a[href*="/create"],
            button.btn-premium,
            a.btn-premium,
            form:not(.no-pending-block) button[type="submit"] {
                opacity: 0.5 !important;
                cursor: not-allowed !important;
                pointer-events: none !important;
            }
        </style>
        <script>
            document.addEventListener('DOMContentLoaded', function() {
                document.querySelectorAll('form:not(.no-pending-block)').forEach(function(form) {
                    form.addEventListener('submit', function(e) {
                        if (form.closest('[data-allow-pending]')) return;
                        if (form.action && (form.action.includes('/logout') || form.action.includes('/toggle-dark-mode') || form.action.includes('/profile'))) return;
                        e.preventDefault();
                        e.stopPropagation();
                        alert('Account Approval Pending — Aap koi action nahi kar sakte jab tak admin approve na kare.');
                        return false;
                    });
                });
            });
        </script>
        @endif

        <script>
            document.addEventListener('alpine:init', () => {
                Alpine.data('toastManager', () => ({
                    toasts: [],
                    init() {
                        const el = this.$el;
                        const msgs = JSON.parse(el.dataset.messages || '[]');
                        msgs.forEach(m => this.addToast(m.msg, m.type));
                    },
                    addToast(msg, type) {
                        let id = Date.now() + Math.random();
                        this.toasts.push({id, msg, type});
                        setTimeout(() => this.toasts = this.toasts.filter(t => t.id !== id), 5000);
                    }
                }));
            });
        </script>
        @php
            $toastMessages = [];
            if(session('success')) $toastMessages[] = ['msg' => session('success'), 'type' => 'success'];
            if(session('error')) $toastMessages[] = ['msg' => session('error'), 'type' => 'error'];
            if(session('warning')) $toastMessages[] = ['msg' => session('warning'), 'type' => 'warning'];
        @endphp
        <div x-data="toastManager" data-messages="{{ json_encode($toastMessages) }}" class="fixed top-4 right-4 z-50 space-y-2" style="pointer-events: none;">
            <template x-for="toast in toasts" :key="toast.id">
                <div x-transition:enter="transition ease-out duration-300" x-transition:enter-start="opacity-0 transform translate-x-8" x-transition:enter-end="opacity-100 transform translate-x-0" x-transition:leave="transition ease-in duration-200" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0 transform translate-x-8"
                    class="px-4 py-3 rounded-xl shadow-lg border text-sm font-medium max-w-sm" style="pointer-events: auto;"
                    :class="toast.type === 'success' ? 'bg-emerald-50 border-emerald-200 text-emerald-800 dark:bg-emerald-900/30 dark:border-emerald-700 dark:text-emerald-300' : toast.type === 'error' ? 'bg-red-50 border-red-200 text-red-800 dark:bg-red-900/30 dark:border-red-700 dark:text-red-300' : 'bg-amber-50 border-amber-200 text-amber-800 dark:bg-amber-900/30 dark:border-amber-700 dark:text-amber-300'">
                    <div class="flex items-center space-x-2">
                        <template x-if="toast.type === 'success'"><svg class="w-4 h-4 text-emerald-500" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg></template>
                        <template x-if="toast.type === 'error'"><svg class="w-4 h-4 text-red-500" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg></template>
                        <template x-if="toast.type === 'warning'"><svg class="w-4 h-4 text-amber-500" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L4.082 16.5c-.77.833.192 2.5 1.732 2.5z"/></svg></template>
                        <span x-text="toast.msg"></span>
                        <button @click="toasts = toasts.filter(t => t.id !== toast.id)" class="ml-auto opacity-50 hover:opacity-100"><svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg></button>
                    </div>
                </div>
            </template>
        </div>
        <x-pwa-update color="emerald" />
        <x-trial-lock-modal />
        <x-subscription-expiry-popup />
        <x-whatsapp-support />
        <script src="{{ asset('js/wheel-scroll.js?v=1') }}" defer></script>
        @if($diUpdateState)
            @include('partials.whats-new-detail-modals', [
                'updates' => $diUpdateState['updates'], 'seenIds' => $diUpdateState['seenIds'],
                'seenEndpoint' => $diUpdateCanAcknowledge ? route('di.whats-new.seen') : null,
                'autoPopupId' => (!$diUpdateCanAcknowledge || \App\Support\SharedServiceNotice::isLive()) ? null
                    : \App\Models\AppUpdate::nextCustomerPopup($diUpdateState['updates'], $diUpdateState['seenIds'])?->id,
            ])
        @endif
        @include('partials.modal-a11y-support')
    @include('partials.internal-survey', ['surveyGuard'=>'web', 'surveyRoute'=>'di'])
</body>
</html>