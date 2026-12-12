<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#6366f1">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="stylesheet" href="{{ asset('css/mobile.css?v=2.7') }}">
    <title>{{ $title ?? 'Admin Panel' }} - TaxNest Admin</title>
    {{-- Same-origin, locked assets: admin must stay usable without public CDNs. --}}
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <link rel="stylesheet" href="{{ asset('css/taxnest-ui.css?v=1.1') }}">
    <script src="/vendor/chart.umd.min.js?v=4.4.0"></script>
    <script>
        var adminThemes = {
            indigo:  { accent: '#6366f1', accentHover: '#4f46e5', accentBg: 'rgba(99,102,241,0.15)', accentText: '#818cf8', sidebar: '#111827', sidebarBorder: '#1f2937', body: '#030712', label: 'Indigo' },
            emerald: { accent: '#059669', accentHover: '#047857', accentBg: 'rgba(5,150,105,0.15)', accentText: '#34d399', sidebar: '#022c22', sidebarBorder: '#064e3b', body: '#011e18', label: 'Emerald' },
            cyan:    { accent: '#0891b2', accentHover: '#0e7490', accentBg: 'rgba(8,145,178,0.15)', accentText: '#22d3ee', sidebar: '#082f49', sidebarBorder: '#0c4a6e', body: '#051e2f', label: 'Cyan' },
            rose:    { accent: '#e11d48', accentHover: '#be123c', accentBg: 'rgba(225,29,72,0.15)', accentText: '#fb7185', sidebar: '#1c0a10', sidebarBorder: '#3b0817', body: '#0f0508', label: 'Rose' },
            amber:   { accent: '#d97706', accentHover: '#b45309', accentBg: 'rgba(217,119,6,0.15)', accentText: '#fbbf24', sidebar: '#1c1304', sidebarBorder: '#3b2506', body: '#120d03', label: 'Amber' },
            purple:  { accent: '#7c3aed', accentHover: '#6d28d9', accentBg: 'rgba(124,58,237,0.15)', accentText: '#a78bfa', sidebar: '#1e1033', sidebarBorder: '#2e1065', body: '#0f0820', label: 'Purple' }
        };
        function getAdminTheme() { try { return localStorage.getItem('admin_theme') || 'indigo'; } catch (_) { return 'indigo'; } }
        function applyAdminTheme(name) {
            name = Object.prototype.hasOwnProperty.call(adminThemes, name) ? name : 'indigo';
            var t = adminThemes[name];
            var canvases = { indigo: '#eef2ff', emerald: '#ecfdf5', cyan: '#ecfeff', rose: '#fff1f2', amber: '#fffbeb', purple: '#faf5ff' };
            document.documentElement.dataset.adminTheme = name;
            document.documentElement.style.setProperty('--admin-canvas', canvases[name]);
            document.documentElement.style.setProperty('--admin-surface', '#ffffff');
            document.documentElement.style.setProperty('--admin-accent', t.accent);
            document.documentElement.style.setProperty('--admin-accent-hover', t.accentHover);
            document.documentElement.style.setProperty('--admin-accent-bg', t.accentBg);
            document.documentElement.style.setProperty('--admin-accent-text', t.accentText);
            document.documentElement.style.setProperty('--admin-sidebar', t.sidebar);
            document.documentElement.style.setProperty('--admin-sidebar-border', t.sidebarBorder);
            document.documentElement.style.setProperty('--admin-body', t.body);
            try { localStorage.setItem('admin_theme', name); } catch (_) { /* Apply the palette even when browser storage is unavailable. */ }
        }
        applyAdminTheme(getAdminTheme());
    </script>
    {{-- Fonts: non-blocking loader — never link a font stylesheet directly (see partials/font-css). --}}
    @include('partials.font-css', ['fontFamilies' => 'inter:300,400,500,600,700,800,900'])
    <style>
        *, *::before, *::after { font-family: 'Inter', system-ui, -apple-system, sans-serif; }
        html, body { -webkit-font-smoothing: antialiased; -moz-osx-font-smoothing: grayscale; text-rendering: optimizeLegibility; }
        body { letter-spacing: -0.011em; }
        h1, h2, h3, h4, h5, h6, .font-bold, .font-extrabold, .font-semibold { text-rendering: geometricPrecision; }
        body.admin-themed { background-color: var(--admin-body) !important; }
        .admin-sidebar { background-color: var(--admin-sidebar) !important; border-color: var(--admin-sidebar-border) !important; }
        .admin-sidebar-border { border-color: var(--admin-sidebar-border) !important; }
        .admin-accent-text { color: var(--admin-accent-text) !important; }
        .admin-active-link { background-color: var(--admin-accent-bg) !important; color: var(--admin-accent-text) !important; }
        .admin-header-border { border-color: var(--admin-sidebar-border) !important; background-color: var(--admin-sidebar) !important; }
        .admin-btn { background-color: var(--admin-accent) !important; }
        .admin-btn:hover { background-color: var(--admin-accent-hover) !important; }

        /* Functional metadata needs a deliberate AA-safe token; decorative muted
           text should keep its component-level treatment instead of being brightened globally. */
        :root { --admin-text-muted-functional: #9ca3af; }
        .admin-text-muted-functional { color: var(--admin-text-muted-functional) !important; }
        /* Light-mode safety: opacity-50/60 on body text inside content cards reads as faded ghost */
        .premium-card .opacity-50, .stat-card .opacity-50 { opacity: 0.7; }
    </style>
    {{-- Urdu-script UI font (Task 1287) — renders only when locale is 'ur'. --}}
    @include('partials.urdu-font')
    @include('partials.premium-ui')
    <link rel="stylesheet" href="{{ asset('css/premium-admin.css') }}?v={{ @filemtime(public_path('css/premium-admin.css')) }}">
</head>
<body class="h-full bg-gray-950 text-gray-100 admin-themed tn-premium-shell" x-data="{ sidebarOpen: false, themeOpen: false }">
    <div class="flex h-full tn-admin-shell">
        <div x-show="sidebarOpen" @click="sidebarOpen = false" class="fixed inset-0 bg-black/50 z-30 lg:hidden" x-transition.opacity></div>

        <aside :class="sidebarOpen ? 'translate-x-0' : '-translate-x-full'" class="fixed lg:static lg:translate-x-0 z-40 h-full admin-sidebar tn-admin-sidebar flex flex-col transition-transform duration-200">
            <div class="px-5 py-5 admin-sidebar-border tn-admin-brand border-b">
                <div class="flex items-center gap-3">
                    <div class="tn-admin-brand-mark" aria-hidden="true">TN</div>
                    <div>
                        <h1 class="tn-admin-brand-title">TaxNest Admin</h1>
                        <p class="tn-admin-brand-subtitle text-xs mt-0.5">SaaS Management Panel</p>
                    </div>
                </div>
            </div>

            <nav class="flex-1 overflow-y-auto py-4 px-3 space-y-1">
                @php $current = request()->route()->getName() ?? ''; @endphp

                <a href="{{ route('saas.admin.dashboard') }}" @if(str_starts_with($current, 'saas.admin.dashboard')) aria-current="page" @endif class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm {{ str_starts_with($current, 'saas.admin.dashboard') ? 'admin-active-link font-medium' : 'text-gray-400 hover:bg-gray-800 hover:text-gray-200' }} transition">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"/></svg>
                    Dashboard
                </a>

                <p class="text-[10px] font-bold uppercase tracking-widest text-gray-600 dark:text-gray-400 pt-4 pb-1 px-3">Management</p>

                <a href="{{ route('saas.admin.companies') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm {{ str_starts_with($current, 'saas.admin.companies') && $current !== 'saas.admin.companies.bin' ? 'admin-active-link font-medium' : 'text-gray-400 hover:bg-gray-800 hover:text-gray-200' }} transition">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"/></svg>
                    Companies
                </a>

                @if(auth('admin')->user()?->isSuperAdmin())
                    <a href="{{ route('admin.hr.index') }}" @if(request()->routeIs('admin.hr.*')) aria-current="page" @endif class="block rounded-lg px-3 py-2.5 text-sm transition {{ request()->routeIs('admin.hr.*') ? 'admin-active-link font-medium' : 'text-gray-300 hover:bg-gray-800 hover:text-gray-200' }}">
                        HR Workspaces
                    </a>
                @endif

                <a href="{{ route('saas.admin.companies.bin') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm {{ $current === 'saas.admin.companies.bin' ? 'admin-active-link font-medium' : 'text-gray-400 hover:bg-gray-800 hover:text-gray-200' }} transition">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                    Bin
                </a>

                <a href="{{ route('saas.admin.groups') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm {{ str_starts_with($current, 'saas.admin.groups') ? 'admin-active-link font-medium' : 'text-gray-400 hover:bg-gray-800 hover:text-gray-200' }} transition">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"/></svg>
                    Business Groups
                </a>

                <a href="{{ route('saas.admin.plans') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm {{ $current === 'saas.admin.plans' ? 'admin-active-link font-medium' : 'text-gray-400 hover:bg-gray-800 hover:text-gray-200' }} transition">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/></svg>
                    Plans
                </a>

                <a href="{{ route('saas.admin.sales') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm {{ str_starts_with($current ?? '', 'saas.admin.sales') ? 'admin-active-link font-medium' : 'text-gray-400 hover:bg-gray-800 hover:text-gray-200' }} transition">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M7 7h.01M7 3h5a1.99 1.99 0 011.414.586l7 7a2 2 0 010 2.828l-5 5a2 2 0 01-2.828 0l-7-7A1.99 1.99 0 013 8V3a2 2 0 012-2z"/></svg>
                    Sales
                </a>

                <a href="{{ route('saas.admin.subscriptions') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm {{ $current === 'saas.admin.subscriptions' ? 'admin-active-link font-medium' : 'text-gray-400 hover:bg-gray-800 hover:text-gray-200' }} transition">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"/></svg>
                    Subscriptions
                </a>
                @if(auth('admin')->user()?->canManageBilling())
                <a href="{{ route('saas.admin.package-requests.index') }}" class="block px-3 py-2 text-sm {{ request()->routeIs('saas.admin.package-requests.*') ? 'admin-active-link' : 'text-gray-300' }}">Signup package requests</a>
                @endif

                @if(auth('admin')->user()?->isSuperAdmin())
                @if(\App\Services\TaxNestConnect\ProductionGrant::enabled() && !\App\Services\TaxNestConnect\ConnectOwner::delegatedSession())
                <a href="{{ route('connect.developer.production.admin.queue') }}" class="block px-3 py-2.5 text-sm text-gray-300">Connect production key review</a>
                @endif
                <a href="{{ route('saas.admin.platform-expenses') }}" class="block px-3 py-2.5 text-sm text-gray-300">Platform expense records</a>
                <a href="{{ route('saas.admin.upcoming-products.index') }}" class="block px-3 py-2.5 text-sm {{ request()->routeIs('saas.admin.upcoming-products.*') ? 'admin-active-link' : 'text-gray-300' }}">Upcoming Products</a>
                @endif

                <a href="{{ route('saas.admin.franchises') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm {{ $current === 'saas.admin.franchises' ? 'admin-active-link font-medium' : 'text-gray-400 hover:bg-gray-800 hover:text-gray-200' }} transition">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"/></svg>
                    Franchises
                </a>

                <a href="{{ route('saas.admin.consultants') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm {{ $current === 'saas.admin.consultants' ? 'admin-active-link font-medium' : 'text-gray-400 hover:bg-gray-800 hover:text-gray-200' }} transition">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z"/></svg>
                    Consultants
                </a>

                @php
                    $pendingProofCount = \Illuminate\Support\Facades\Schema::hasTable('payment_proofs')
                        ? \App\Models\PaymentProof::where('status', 'pending')->count() : 0;
                    // Red (not amber) badge when any pending proof's auto-granted
                    // temporary access runs out within 2 days — verify before the
                    // reconciler locks the customer out.
                    $expiringProofCount = ($pendingProofCount > 0 && \Illuminate\Support\Facades\Schema::hasColumn('payment_proofs', 'auto_access_until'))
                        ? \App\Models\PaymentProof::where('status', 'pending')
                            ->whereNotNull('auto_access_until')
                            ->where('auto_access_until', '<=', now()->addDays(2)->endOfDay())
                            ->count()
                        : 0;
                @endphp
                <a href="{{ route('saas.admin.payment-proofs') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm {{ str_starts_with($current, 'saas.admin.payment-proofs') ? 'admin-active-link font-medium' : 'text-gray-400 hover:bg-gray-800 hover:text-gray-200' }} transition">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 14l6-6m-5.5.5h.01m4.99 5h.01M19 21l-7-3-7 3V5a2 2 0 012-2h10a2 2 0 012 2v16z"/></svg>
                    Payment Proofs
                    @if($pendingProofCount > 0)
                        <span class="ml-auto inline-flex items-center justify-center min-w-[20px] h-5 px-1.5 rounded-full {{ $expiringProofCount > 0 ? 'bg-red-600' : 'bg-amber-500' }} text-white text-[11px] font-bold"
                              @if($expiringProofCount > 0) title="{{ $expiringProofCount }} pending proof(s) with temporary access ending within 2 days" @endif>{{ $pendingProofCount }}</span>
                    @endif
                </a>

                <p class="text-[10px] font-bold uppercase tracking-widest text-gray-600 dark:text-gray-400 pt-4 pb-1 px-3">POS Engagement</p>

                <a href="{{ route('admin.app-updates') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm {{ str_starts_with($current, 'admin.app-updates') ? 'admin-active-link font-medium' : 'text-gray-400 hover:bg-gray-800 hover:text-gray-200' }} transition">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/></svg>
                    POS What's New
                </a>

                <a href="{{ route('admin.surveys') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm {{ str_starts_with($current, 'admin.surveys') ? 'admin-active-link font-medium' : 'text-gray-400 hover:bg-gray-800 hover:text-gray-200' }} transition">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"/></svg>
                    POS Surveys
                </a>

                <a href="{{ route('admin.tutorial-videos') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm {{ str_starts_with($current, 'admin.tutorial-videos') ? 'admin-active-link font-medium' : 'text-gray-400 hover:bg-gray-800 hover:text-gray-200' }} transition">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M15 10l4.553-2.276A1 1 0 0121 8.618v6.764a1 1 0 01-1.447.894L15 14M5 18h8a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z"/></svg>
                    Tutorial Videos
                </a>

                @php
                    $pendingSuggCount = \Illuminate\Support\Facades\Schema::hasTable('feature_suggestions')
                        ? \App\Models\FeatureSuggestion::where('status', 'pending')->count() : 0;
                @endphp
                <a href="{{ route('admin.feature-suggestions') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm {{ str_starts_with($current, 'admin.feature-suggestions') ? 'admin-active-link font-medium' : 'text-gray-400 hover:bg-gray-800 hover:text-gray-200' }} transition">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9.663 17h4.673M12 3v1m6.364 1.636l-.707.707M21 12h-1M4 12H3m3.343-5.657l-.707-.707m2.828 9.9a5 5 0 117.072 0l-.548.547A3.374 3.374 0 0014 18.469V19a2 2 0 11-4 0v-.531c0-.895-.356-1.754-.988-2.386l-.548-.547z"/></svg>
                    Feature Suggestions
                    @if($pendingSuggCount > 0)
                        <span class="ml-auto inline-flex items-center justify-center min-w-[20px] h-5 px-1.5 rounded-full bg-amber-500 text-white text-[11px] font-bold">{{ $pendingSuggCount }}</span>
                    @endif
                </a>

                @if(\Illuminate\Support\Facades\Route::has('admin.medicine-catalogue'))
                <a href="{{ route('admin.medicine-catalogue') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm {{ str_starts_with($current, 'admin.medicine-catalogue') ? 'admin-active-link font-medium' : 'text-gray-400 hover:bg-gray-800 hover:text-gray-200' }} transition">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M19.428 15.428a2 2 0 00-1.022-.547l-2.387-.477a6 6 0 00-3.86.517l-.318.158a6 6 0 01-3.86.517L6.05 15.21a2 2 0 00-1.806.547M8 4h8l-1 1v5.172a2 2 0 00.586 1.414l5 5c1.26 1.26.367 3.414-1.415 3.414H4.828c-1.782 0-2.674-2.154-1.414-3.414l5-5A2 2 0 009 10.172V5L8 4z"/></svg>
                    Medicine Catalogue
                </a>
                @endif

                <a href="{{ route('admin.madadgar-chats') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm {{ str_starts_with($current, 'admin.madadgar-chats') ? 'admin-active-link font-medium' : 'text-gray-400 hover:bg-gray-800 hover:text-gray-200' }} transition">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M8 10h.01M12 10h.01M16 10h.01M21 12c0 4.418-4.03 8-9 8a9.86 9.86 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"/></svg>
                    Madadgar Chats
                </a>

                <p class="text-[10px] font-bold uppercase tracking-widest text-gray-600 dark:text-gray-400 pt-4 pb-1 px-3">Monitoring</p>

                <a href="{{ route('saas.admin.usage') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm {{ $current === 'saas.admin.usage' ? 'admin-active-link font-medium' : 'text-gray-400 hover:bg-gray-800 hover:text-gray-200' }} transition">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
                    Company Usage
                </a>

                <a href="{{ route('saas.admin.system') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm {{ $current === 'saas.admin.system' ? 'admin-active-link font-medium' : 'text-gray-400 hover:bg-gray-800 hover:text-gray-200' }} transition">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.066 2.573c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.573 1.066c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.066-2.573c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                    System Control
                </a>

                <a href="{{ route('saas.admin.settings') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm {{ $current === 'saas.admin.settings' ? 'admin-active-link font-medium' : 'text-gray-400 hover:bg-gray-800 hover:text-gray-200' }} transition">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M3 5h12M9 3v2m1.048 9.5A18.022 18.022 0 016.412 9m6.088 9h7M11 21l5-10 5 10M12.751 5C11.783 10.77 8.07 15.61 3 18.129"/></svg>
                    Support &amp; Payment
                </a>

                @if((auth('admin')->user()->role ?? null) === 'super_admin')
                <a href="{{ route('saas.admin.live-activity') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm {{ $current === 'saas.admin.live-activity' ? 'admin-active-link font-medium' : 'text-gray-400 hover:bg-gray-800 hover:text-gray-200' }} transition">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg>
                    Live Activity
                </a>
                <a href="{{ url('/admin/reporting/connections') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm text-gray-400 hover:bg-gray-800 hover:text-gray-200 transition">Read-only Reports</a>
                <a href="{{ route('saas.admin.live-ops') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm {{ str_starts_with($current, 'saas.admin.live-ops') ? 'admin-active-link font-medium' : 'text-gray-400 hover:bg-gray-800 hover:text-gray-200' }} transition">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                    Live Ops
                </a>
                <a href="{{ route('saas.admin.deployment-approval') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm {{ str_starts_with($current, 'saas.admin.deployment-approval') ? 'admin-active-link font-medium' : 'text-gray-400 hover:bg-gray-800 hover:text-gray-200' }} transition">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.031 9-11.622 0-1.042-.133-2.052-.382-3.016z"/></svg>
                    Deploy Approvals
                </a>
                <a href="{{ route('saas.admin.agents') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm {{ str_starts_with($current, 'saas.admin.agents') ? 'admin-active-link font-medium' : 'text-gray-400 hover:bg-gray-800 hover:text-gray-200' }} transition">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/></svg>
                    Agents / Partners
                </a>
                <a href="{{ route('saas.admin.support-inbox') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm {{ str_starts_with($current, 'saas.admin.support-inbox') ? 'admin-active-link font-medium' : 'text-gray-400 hover:bg-gray-800 hover:text-gray-200' }} transition">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                    Support Inbox
                    @php $siUnread = \App\Services\SupportMailService::cachedUnreadCount(); @endphp
                    <span id="si-unread-badge" class="ml-auto inline-flex items-center justify-center min-w-[18px] h-[18px] px-1 rounded-full bg-red-500 text-white text-[10px] font-bold" @if($siUnread <= 0) style="display:none" @endif>{{ $siUnread > 0 ? $siUnread : '' }}</span>
                    <button type="button" id="si-sound-toggle" title="Nayi email ki awaaz on/off" style="flex:none;background:none;border:none;cursor:pointer;font-size:14px;padding:2px;line-height:1;color:#9ca3af;">&#128277;</button>
                </a>
                <script>
                (function () {
                    var badge = document.getElementById('si-unread-badge');
                    if (!badge) return;
                    var url = @json(route('saas.admin.support-inbox.unread', [], false));
                    var inboxUrl = @json(route('saas.admin.support-inbox', [], false));
                    var lastCount = parseInt(badge.textContent, 10) || 0;
                    var SOUND_KEY = 'si-toast-sound'; // 'on' = chime enabled; muted by default

                    function soundOn() {
                        try { return localStorage.getItem(SOUND_KEY) === 'on'; } catch (e) { return false; }
                    }
                    function setSound(v) {
                        try { localStorage.setItem(SOUND_KEY, v ? 'on' : 'off'); } catch (e) {}
                    }
                    function playChime(force) {
                        if (!force && !soundOn()) return;
                        try {
                            var Ctx = window.AudioContext || window.webkitAudioContext;
                            if (!Ctx) return;
                            var ctx = new Ctx();
                            var play = function () {
                                var o = ctx.createOscillator();
                                var g = ctx.createGain();
                                o.type = 'sine';
                                o.frequency.setValueAtTime(880, ctx.currentTime);
                                o.frequency.setValueAtTime(1174, ctx.currentTime + 0.12);
                                g.gain.setValueAtTime(0.0001, ctx.currentTime);
                                g.gain.exponentialRampToValueAtTime(0.08, ctx.currentTime + 0.02);
                                g.gain.exponentialRampToValueAtTime(0.0001, ctx.currentTime + 0.45);
                                o.connect(g); g.connect(ctx.destination);
                                o.start(); o.stop(ctx.currentTime + 0.5);
                                setTimeout(function () { try { ctx.close(); } catch (e) {} }, 700);
                            };
                            if (ctx.state === 'suspended') {
                                ctx.resume().then(play).catch(function () { try { ctx.close(); } catch (e) {} });
                            } else {
                                play();
                            }
                        } catch (e) {}
                    }

                    var sideBtn = document.getElementById('si-sound-toggle');
                    function syncSideBtn() {
                        if (!sideBtn) return;
                        var on = soundOn();
                        sideBtn.textContent = on ? '\uD83D\uDD14' : '\uD83D\uDD15';
                        sideBtn.style.color = on ? '#fbbf24' : '#9ca3af';
                        sideBtn.title = on ? @js(__('pos.admin_sound_on_hint')) : @js(__('pos.admin_sound_off_hint'));
                    }
                    if (sideBtn) {
                        syncSideBtn();
                        sideBtn.addEventListener('click', function (e) {
                            e.preventDefault();
                            e.stopPropagation();
                            var next = !soundOn();
                            setSound(next);
                            syncSideBtn();
                            if (next) playChime(true);
                        });
                    }

                    function showToast() {
                        var old = document.getElementById('si-new-mail-toast');
                        if (old) old.remove();
                        var t = document.createElement('div');
                        t.id = 'si-new-mail-toast';
                        t.setAttribute('role', 'status');
                        t.style.cssText = 'position:fixed;bottom:20px;right:20px;z-index:9999;display:flex;align-items:center;gap:10px;background:#111827;color:#f9fafb;border:1px solid #374151;border-radius:10px;padding:12px 14px;box-shadow:0 10px 25px rgba(0,0,0,.35);font-size:13px;max-width:320px;cursor:pointer;opacity:0;transform:translateY(8px);transition:opacity .25s,transform .25s;';
                        t.innerHTML =
                            '<svg style="width:20px;height:20px;flex:none;color:#f87171" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>' +
                            '<span style="flex:1;">New support email received</span>' +
                            '<button type="button" data-si-sound title="Sound on/off" style="flex:none;background:none;border:none;color:#9ca3af;cursor:pointer;font-size:15px;padding:2px;line-height:1;">' + (soundOn() ? '\uD83D\uDD14' : '\uD83D\uDD15') + '</button>' +
                            '<button type="button" data-si-close aria-label="Close" style="flex:none;background:none;border:none;color:#9ca3af;cursor:pointer;font-size:16px;padding:2px;line-height:1;">&times;</button>';
                        t.addEventListener('click', function (e) {
                            var btn = e.target.closest ? e.target.closest('button') : null;
                            if (btn && btn.hasAttribute('data-si-close')) { e.stopPropagation(); t.remove(); return; }
                            if (btn && btn.hasAttribute('data-si-sound')) {
                                e.stopPropagation();
                                var next = !soundOn();
                                setSound(next);
                                btn.textContent = next ? '\uD83D\uDD14' : '\uD83D\uDD15';
                                syncSideBtn();
                                if (next) playChime(true);
                                return;
                            }
                            window.location.href = inboxUrl;
                        });
                        document.body.appendChild(t);
                        requestAnimationFrame(function () { t.style.opacity = '1'; t.style.transform = 'translateY(0)'; });
                        setTimeout(function () {
                            if (!t.isConnected) return;
                            t.style.opacity = '0'; t.style.transform = 'translateY(8px)';
                            setTimeout(function () { t.remove(); }, 300);
                        }, 8000);
                    }

                    function refresh() {
                        fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                            .then(function (r) { return r.ok ? r.json() : null; })
                            .then(function (d) {
                                if (!d || typeof d.unread === 'undefined') return;
                                var n = parseInt(d.unread, 10) || 0;
                                if (n > 0) { badge.textContent = n; badge.style.display = ''; }
                                else { badge.textContent = ''; badge.style.display = 'none'; }
                                if (n > lastCount && window.location.pathname.indexOf(inboxUrl) !== 0) {
                                    showToast();
                                    playChime();
                                }
                                lastCount = n;
                            })
                            .catch(function () {});
                    }
                    setInterval(function () {
                        if (document.hidden) return;
                        refresh();
                    }, 60000);
                })();
                </script>
                @endif

                <a href="{{ route('saas.admin.audit') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm {{ $current === 'saas.admin.audit' ? 'admin-active-link font-medium' : 'text-gray-400 hover:bg-gray-800 hover:text-gray-200' }} transition">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                    Audit Logs
                </a>
            </nav>

            <div class="admin-sidebar-border border-t px-4 py-2">
                <div class="relative" x-data="{ tp: false }">
                    <button @click="tp = !tp" class="flex items-center gap-2 w-full px-2 py-1.5 rounded-lg text-xs text-gray-400 hover:text-gray-200 hover:bg-gray-800/50 transition">
                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21a4 4 0 01-4-4V5a2 2 0 012-2h4a2 2 0 012 2v12a4 4 0 01-4 4zm0 0h12a2 2 0 002-2v-4a2 2 0 00-2-2h-2.343M11 7.343l1.657-1.657a2 2 0 012.828 0l2.829 2.829a2 2 0 010 2.828l-8.486 8.485M7 17h.01"/></svg>
                        Theme
                        <svg class="w-3 h-3 ml-auto transition-transform" :class="tp ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 15l7-7 7 7"/></svg>
                    </button>
                    <div x-show="tp" x-transition @click.away="tp = false" class="absolute bottom-full left-0 mb-1 w-full bg-gray-900 border border-gray-700 rounded-lg shadow-xl p-2 space-y-1 z-50">
                        <button onclick="applyAdminTheme('indigo'); location.reload();" class="flex items-center gap-2 w-full px-2 py-1.5 rounded text-xs text-gray-300 hover:bg-gray-800 transition">
                            <span class="w-3 h-3 rounded-full" style="background:#6366f1;"></span> Indigo
                        </button>
                        <button onclick="applyAdminTheme('emerald'); location.reload();" class="flex items-center gap-2 w-full px-2 py-1.5 rounded text-xs text-gray-300 hover:bg-gray-800 transition">
                            <span class="w-3 h-3 rounded-full" style="background:#059669;"></span> Emerald
                        </button>
                        <button onclick="applyAdminTheme('cyan'); location.reload();" class="flex items-center gap-2 w-full px-2 py-1.5 rounded text-xs text-gray-300 hover:bg-gray-800 transition">
                            <span class="w-3 h-3 rounded-full" style="background:#0891b2;"></span> Cyan
                        </button>
                        <button onclick="applyAdminTheme('rose'); location.reload();" class="flex items-center gap-2 w-full px-2 py-1.5 rounded text-xs text-gray-300 hover:bg-gray-800 transition">
                            <span class="w-3 h-3 rounded-full" style="background:#e11d48;"></span> Rose
                        </button>
                        <button onclick="applyAdminTheme('amber'); location.reload();" class="flex items-center gap-2 w-full px-2 py-1.5 rounded text-xs text-gray-300 hover:bg-gray-800 transition">
                            <span class="w-3 h-3 rounded-full" style="background:#d97706;"></span> Amber
                        </button>
                        <button onclick="applyAdminTheme('purple'); location.reload();" class="flex items-center gap-2 w-full px-2 py-1.5 rounded text-xs text-gray-300 hover:bg-gray-800 transition">
                            <span class="w-3 h-3 rounded-full" style="background:#7c3aed;"></span> Purple
                        </button>
                    </div>
                </div>
            </div>
            <div class="admin-sidebar-border border-t px-4 py-3">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-sm font-medium text-gray-300">{{ auth('admin')->user()->name ?? auth()->user()->name ?? 'Admin' }}</p>
                        <p class="text-xs admin-text-muted-functional">{{ auth('admin')->user()->email ?? auth()->user()->email ?? '' }}</p>
                    </div>
                    <a href="{{ route('two-step.settings',['panel'=>'admin']) }}" class="block px-4 py-2 text-sm">Two-step login</a>
                    <form method="POST" action="{{ route('admin.logout') }}">
                        @csrf
                        <button type="submit" class="text-gray-500 dark:text-gray-400 hover:text-red-400 transition" aria-label="Log out">
                            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/></svg>
                        </button>
                    </form>
                </div>
            </div>
        </aside>

        <div class="flex-1 flex flex-col min-h-0 tn-admin-workspace">
            <header class="admin-header-border tn-admin-workspace-header border-b px-4 py-3 lg:hidden flex items-center gap-3">
                <button @click="sidebarOpen = !sidebarOpen" class="text-gray-400 hover:text-white" type="button" aria-label="Open navigation">
                    <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/></svg>
                </button>
                <div>
                    <p class="text-[10px] uppercase tracking-widest text-gray-500">TaxNest</p>
                    <h1 class="text-sm font-bold admin-accent-text">Administration</h1>
                </div>
            </header>

            <main class="flex-1 overflow-y-auto overflow-x-hidden tn-fab-pad">
                @if(isset($header))
                <div class="tn-admin-workspace-header border-b px-6 py-4 hidden lg:block">
                    {{ $header }}
                </div>
                @endif
                @if(session('success'))
                <div role="status" class="tn-admin-notice tn-admin-notice--success mx-4 mt-4 rounded-lg px-4 py-3 text-sm font-medium break-words">{{ session('success') }}</div>
                @endif
                @if(session('error'))
                <div role="alert" class="tn-admin-notice tn-admin-notice--error mx-4 mt-4 rounded-lg px-4 py-3 text-sm font-medium break-words">{{ session('error') }}</div>
                @endif
                @if($errors->any())
                <div role="alert" class="tn-admin-notice tn-admin-notice--error mx-4 mt-4 rounded-lg px-4 py-3 text-sm">
                    <ul class="list-disc list-inside space-y-0.5">
                        @foreach($errors->all() as $err)
                        <li>{{ $err }}</li>
                        @endforeach
                    </ul>
                </div>
                @endif
                {{-- NOTE: never use the inline paren form of the php directive in this file —
                     a LATER php/endphp block makes Blade's storePhpBlocks regex swallow
                     everything between as raw PHP (white-screens the whole admin panel). --}}
                @php $tnMailFailure = \App\Services\MailHealth::current(); @endphp
                @if($tnMailFailure)
                <div role="alert" class="tn-admin-notice tn-admin-notice--error mx-4 mt-4 rounded-lg px-4 py-3 text-sm">
                    <div class="flex items-start gap-3">
                        <svg class="w-5 h-5 text-red-400 flex-shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>
                        <div class="min-w-0">
                            <p class="font-semibold text-red-300">
                                Outgoing email is failing — {{ $tnMailFailure['count'] }} failed {{ $tnMailFailure['count'] === 1 ? 'send' : 'sends' }} since the last successful delivery.
                            </p>
                            <p class="text-red-300 mt-1">
                                Last failure: {{ $tnMailFailure['context'] }}@if($tnMailFailure['ago']) ({{ $tnMailFailure['ago'] }})@endif
                            </p>
                            @if($tnMailFailure['error'] !== '')
                            <p class="text-red-400 mt-1 break-words">{{ $tnMailFailure['error'] }}</p>
                            @endif
                            <p class="text-red-300 mt-2">
                                Check the SMTP settings on the server, then
                                <a href="{{ route('saas.admin.settings') }}#email-test" class="underline font-semibold hover:text-red-200">send a test email</a>
                                — this warning clears automatically after the next successful send.
                            </p>
                        </div>
                    </div>
                </div>
                @endif
                @php $tnSupportMailFailure = \App\Services\SupportMailHealth::current(); @endphp
                @if($tnSupportMailFailure)
                <div role="alert" class="tn-admin-notice tn-admin-notice--error mx-4 mt-4 rounded-lg px-4 py-3 text-sm">
                    <div class="flex items-start gap-3">
                        <svg class="w-5 h-5 text-red-400 flex-shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>
                        <div class="min-w-0">
                            <p class="font-semibold text-red-300">
                                Support mailbox (support@) is unreachable — {{ $tnSupportMailFailure['count'] }} failed IMAP {{ $tnSupportMailFailure['count'] === 1 ? 'connection' : 'connections' }}@if($tnSupportMailFailure['ago']), last {{ $tnSupportMailFailure['ago'] }}@endif.
                            </p>
                            @if($tnSupportMailFailure['error'] !== '')
                            <p class="text-red-400 mt-1 break-words">{{ $tnSupportMailFailure['error'] }}</p>
                            @endif
                            <p class="text-red-300 mt-2">
                                Check the support@ mailbox password / IMAP on the mail server, then open the
                                <a href="{{ route('saas.admin.support-inbox') }}" class="underline font-semibold hover:text-red-200">Support Inbox</a>
                                — this warning clears automatically once the mailbox connects again.
                            </p>
                        </div>
                    </div>
                </div>
                @endif
                @php $tnLogHealthFailure = \App\Services\LogHealth::current(); @endphp
                @if($tnLogHealthFailure)
                <div role="alert" class="tn-admin-notice tn-admin-notice--error mx-4 mt-4 rounded-lg px-4 py-3 text-sm">
                    <div class="flex items-start gap-3">
                        <svg class="w-5 h-5 text-red-400 flex-shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>
                        <div class="min-w-0">
                            <p class="font-semibold text-red-300">
                                Live logging has gone silent — the daily log health check has failed {{ $tnLogHealthFailure['count'] }} {{ $tnLogHealthFailure['count'] === 1 ? 'time' : 'times' }}@if($tnLogHealthFailure['ago']), failing since {{ $tnLogHealthFailure['ago'] }}@endif.
                            </p>
                            @if(!empty($tnLogHealthFailure['issues']))
                            <ul class="text-red-400 mt-1 list-disc list-inside break-words">
                                @foreach($tnLogHealthFailure['issues'] as $tnLogIssue)
                                <li>{{ $tnLogIssue }}</li>
                                @endforeach
                            </ul>
                            @endif
                            <p class="text-red-300 mt-2">
                                While logging is muted, scheduler/guard warnings vanish silently. Fix on live: set <code class="text-red-200">LOG_LEVEL=warning</code> (or lower) in the .env, run <code class="text-red-200">php artisan config:cache</code>, and verify <code class="text-red-200">storage/logs/laravel.log</code> is writable — this warning clears automatically once the daily check passes.
                            </p>
                        </div>
                    </div>
                </div>
                @endif
                @php $tnHeartbeatWarn = \App\Services\HeartbeatHealth::warning(); @endphp
                @if($tnHeartbeatWarn)
                <div role="alert" class="tn-admin-notice tn-admin-notice--error mx-4 mt-4 rounded-lg px-4 py-3 text-sm">
                    <div class="flex items-start gap-3">
                        <svg class="w-5 h-5 text-red-400 flex-shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>
                        <div class="min-w-0">
                            @if($tnHeartbeatWarn['scheduler_stale'])
                            <p class="font-semibold text-red-300">
                                Background scheduler (cron) has stopped — last heartbeat {{ $tnHeartbeatWarn['scheduler_at'] ? $tnHeartbeatWarn['scheduler_at']->diffForHumans() : 'never' }}. Trial reminders, FBR token checks and offline sync are NOT running.
                            </p>
                            @endif
                            @if($tnHeartbeatWarn['queue_stale'])
                            <p class="font-semibold text-red-300 {{ $tnHeartbeatWarn['scheduler_stale'] ? 'mt-1' : '' }}">
                                Email queue worker has stopped — last heartbeat {{ $tnHeartbeatWarn['queue_at'] ? $tnHeartbeatWarn['queue_at']->diffForHumans() : 'never recorded' }}. Queued emails (consultant alerts etc.) are silently piling up in the jobs table.
                            </p>
                            @endif
                            <p class="text-red-300 mt-2">
                                Check the crontab on the live server (cPanel → Cron Jobs): both the every-minute <code class="text-red-200">schedule:run</code> and the queue-worker entries must exist.
                                <a href="{{ route('saas.admin.system') }}" class="underline font-semibold hover:text-red-200">View system status</a>
                                — this warning clears automatically once heartbeats resume.
                            </p>
                        </div>
                    </div>
                </div>
                @endif
                {{-- NOTE: must stay in the inline parenthesized at-php form (like the health
                     banners above). Using the block form here (with the closing directive)
                     makes Blade's raw-block regex pair that closing token with the FIRST
                     inline at-php above (MailHealth banner), swallowing ~100 lines into one
                     raw PHP block and 500-ing every admin page. This applies even to the
                     literal token inside a Blade comment — raw blocks are extracted first. --}}
                @php($tnMysqlBreachAt = \App\Models\SystemSetting::get('mysql_conn_last_breach_at'))
                @php($tnMysqlBreachPct = \App\Models\SystemSetting::get('mysql_conn_last_breach_pct'))
                @php($tnMysqlBreach = $tnMysqlBreachAt && \Illuminate\Support\Carbon::parse($tnMysqlBreachAt)->diffInMinutes(now()) <= 10)
                @if($tnMysqlBreach)
                <div role="alert" class="tn-admin-notice tn-admin-notice--warning mx-4 mt-4 rounded-lg px-4 py-3 text-sm">
                    <div class="flex items-start gap-3">
                        <svg class="w-5 h-5 text-yellow-400 flex-shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>
                        <div class="min-w-0">
                            <p class="font-semibold text-yellow-300">
                                MySQL connections critically high — {{ $tnMysqlBreachPct }}% of max_connections in use (last checked {{ \Illuminate\Support\Carbon::parse($tnMysqlBreachAt)->diffForHumans() }}).
                            </p>
                            <p class="text-yellow-400 mt-1">
                                If usage keeps climbing, live shops will get "Too many connections" errors. Check WHM → SQL Services → MySQL/MariaDB Configuration to raise <code class="text-yellow-200">max_connections</code>, or run <code class="text-yellow-200">SHOW PROCESSLIST;</code> to identify long-lived connections.
                                <a href="{{ route('saas.admin.system') }}" class="underline font-semibold hover:text-yellow-200">View system status</a>
                                — this banner clears automatically once the ratio drops below 70%.
                            </p>
                        </div>
                    </div>
                </div>
                @endif
                {{ $slot }}
                <x-software-version />
            </main>
        </div>
    </div>
    <x-whatsapp-support message="Hello, I am a TaxNest admin and need assistance." />
<script src="{{ asset('js/wheel-scroll.js?v=1') }}" defer></script>
</body>
</html>
