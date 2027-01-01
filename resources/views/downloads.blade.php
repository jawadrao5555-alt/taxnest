@php
    // A release listing without a canonical manifest is deliberately not a
    // downloadable release. Do not recreate the old "largest asset" fallback:
    // customers need an honest unavailable message, not unverified Windows
    // bytes or a silent self-update outage.
    $release = \App\Http\Controllers\AgentManagementController::latestReleaseInfo();
    $agentAvailable = (bool) ($release['available'] ?? false);
    $agentTag = $agentAvailable ? ($release['tag'] ?? null) : null;
    $exeAsset = $agentAvailable ? ($release['exe'] ?? null) : null;
    $zipAsset = $agentAvailable ? ($release['zip'] ?? null) : null;
    $fmtMb = fn($bytes) => $bytes ? number_format($bytes / 1048576, 1) . ' MB' : null;

    // One generation per page. Before first publication use the same APK-backed
    // version as the updater, and preserve the original per-product visibility.
    $android = app(\App\Services\AndroidWebsiteRelease::class);
    $androidSnapshot = $android->snapshot();
    $androidDownloadSuffix = $androidSnapshot === null ? '' : '?batch='.$androidSnapshot['batch'];
    $cards = [];
    foreach (array_keys(\App\Support\TaxNestDownloads::ANDROID) as $appKey) {
        $cards[$appKey] = $android->resolved($appKey, $androidSnapshot);
    }

    // POS and Rider have always been public when the file is available.
    $posApkVisible = is_file($cards['pos']['path']);
    $riderApkVisible = is_file($cards['rider']['path']);
    $fbrPosApkPath = $cards['fbrpos']['path'];
    $fbrPosApkVersion = $cards['fbrpos']['version'];
    $fbrPosApkVisible = $fbrPosApkVersion !== '' && is_file($fbrPosApkPath);
    $diApkVisible = $cards['di']['visible'];
    $waiterApkVisible = $cards['waiter']['visible'];
    $callerApkVisible = $cards['caller']['visible'];
    $callerPlusApkVisible = $cards['caller_plus']['visible'];
@endphp
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#052730">
    <link rel="icon" type="image/svg+xml" href="/images/brand/taxnest-mark.svg">
    <link rel="icon" type="image/x-icon" href="/favicon.ico">
    <title>Downloads — TaxNest</title>
    <meta name="description" content="Download TaxNest PRA POS Desktop Agent for Windows and Android apps for PRA POS, FBR POS, Digital Invoices, Waiter, Rider, Caller and Caller+.">
    @include('partials.meta-og', [
        'ogTitle'       => 'Downloads — TaxNest',
        'ogDescription' => 'Download TaxNest PRA POS Desktop Agent for Windows and Android apps for PRA POS, FBR POS, Digital Invoices, Waiter, Rider, Caller and Caller+.',
        'ogUrl'         => 'https://taxnest.pk/download',
    ])
    <link rel="canonical" href="https://taxnest.pk/download">
    {{-- Fonts: non-blocking loader — never link a font stylesheet directly (see partials/font-css). --}}
    @include('partials.font-css', ['fontFamilies' => 'playfair-display:400,600,700|inter:400,500,600,700,800'])
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>
        :root { --teal-dark:#052730; --teal-main:#0A4D5C; --gold:#E7BF3B; --paper:#FDFBF7; --ink:#1F2937; }
        body { font-family:'Inter',system-ui,-apple-system,sans-serif; background:var(--paper); color:var(--ink); -webkit-font-smoothing:antialiased; }
        h1,h2,h3,.font-serif { font-family:'Playfair Display',serif; }
        [x-cloak]{display:none!important;}
        [data-download-app] { display:flex; align-items:center; gap:10px; min-width:0; line-height:1.3; overflow-wrap:anywhere; }
        [data-download-app] svg { box-sizing:border-box; width:34px; height:34px; flex:none; padding:7px; border-radius:10px; background:#edf5f5; }
        [data-download-app="pos"] svg, [data-download-app="waiter"] svg { background:#fff5da; color:#926211; }
        [data-download-app="di"] svg, [data-download-app="fbrpos"] svg { background:#e8f7f0; color:#127452; }
        [data-download-app="caller"] svg, [data-download-app="caller_plus"] svg { background:#eaf6ff; color:#03689b; }
        [data-download-meta] { margin:8px 0 12px; color:#526473; letter-spacing:.04em; line-height:1.5; overflow-wrap:anywhere; }
        [data-phone-name] { display:block; font-size:13px; line-height:1.5; color:#365865; margin-bottom:10px; }
        .grid-dark { background-image:linear-gradient(rgba(255,255,255,0.03) 1px,transparent 1px),linear-gradient(90deg,rgba(255,255,255,0.03) 1px,transparent 1px); background-size:40px 40px; }
    </style>
</head>
<body class="min-h-screen flex flex-col">

    <!-- Nav -->
    <nav class="bg-[#052730] border-b border-[#0A4D5C]">
        <div class="max-w-[1100px] mx-auto px-4 sm:px-6 lg:px-8 flex items-center justify-between h-20">
            <a href="/"><img src="{{ asset('images/brand/taxnest-logo-white.svg') }}" alt="TaxNest" class="h-8 w-auto"></a>
            <div class="flex items-center gap-6 text-sm font-medium text-white/70">
                <a href="/digital-invoice" class="hover:text-white transition-colors hidden sm:inline">TaxNest Digital Invoice</a>
                <a href="/pos" class="hover:text-white transition-colors hidden sm:inline">TaxNest PRA POS</a>
                <a href="/fbr-pos-landing" class="hover:text-white transition-colors hidden md:inline">TaxNest FBR POS</a>
                <a href="/contact" class="hover:text-white transition-colors hidden md:inline">Contact</a>
                <a href="/login" class="text-white bg-white/10 hover:bg-white/20 px-4 py-2 rounded-md transition-colors">Log In</a>
            </div>
        </div>
    </nav>

    <!-- Header -->
    <header class="bg-[#052730] border-b border-[#0A4D5C] relative overflow-hidden">
        <div class="absolute inset-0 grid-dark opacity-60"></div>
        <div class="max-w-2xl mx-auto px-4 text-center py-20 relative z-10">
            <div class="inline-flex items-center px-3 py-1 bg-white/5 border border-white/10 rounded-full text-xs font-medium text-white/80 tracking-wide uppercase mb-6">
                <span class="w-1.5 h-1.5 rounded-full bg-[#E7BF3B] mr-2"></span> Apps &amp; Tools
            </div>
            <h1 class="text-4xl sm:text-5xl font-serif text-white mb-4">Downloads</h1>
            <p class="text-white/70 text-lg font-light">Everything you need to run TaxNest on your counter, in your pocket, and on the road — free with your subscription.</p>
        </div>
    </header>

    <main class="flex-1">
        <section class="max-w-[1100px] mx-auto px-4 sm:px-6 lg:px-8 -mt-10 relative z-20 pb-20">
            <div class="grid grid-cols-1 md:grid-cols-3 gap-5">

                <!-- Desktop Agent (Windows) -->
                <div class="bg-white rounded-xl border border-gray-200 shadow-sm p-6 flex flex-col">
                    <div class="flex items-center gap-2 mb-1">
                        <h3 data-download-app="windows" class="font-serif text-lg text-[#052730]">
                            <svg aria-hidden="true" focusable="false" class="w-6 h-6 text-[#0A4D5C]" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                            <span>TaxNest PRA POS Desktop Agent</span>
                        </h3>
                    </div>
                    <p data-download-meta class="text-xs font-semibold uppercase tracking-widest text-gray-400 mb-3">Windows 10 / 11 · 64-bit (x64){{ $agentTag ? ' · ' . $agentTag : '' }}</p>
                    <p class="text-sm text-gray-500 leading-relaxed flex-1">Install TaxNest PRA Agent on your counter PC for silent receipt and KOT printing, offline billing, PRA fiscal devices and full-screen POS.</p>
                    <div class="mt-5 space-y-2">
                        @if($agentAvailable && $exeAsset)
                        <a href="{{ route('public.agent.download', ['type' => 'exe']) }}" class="block text-center bg-[#0A4D5C] hover:bg-[#083D49] text-white text-sm font-semibold px-4 py-3 rounded-lg transition-colors">
                            Download 64-bit EXE{{ $exeAsset ? ' (' . $fmtMb($exeAsset['size']) . ')' : '' }}
                        </a>
                        @else
                        <div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900" data-agent-release-unavailable>
                            Windows download is temporarily unavailable because its release authenticity information could not be verified. Existing agents remain supported and will not self-update until a verified release is available.
                        </div>
                        @endif
                        @if($zipAsset)
                        <a href="{{ route('public.agent.download', ['type' => 'zip']) }}" class="block text-center text-xs text-gray-500 hover:text-[#0A4D5C] transition-colors">64-bit ZIP ({{ $fmtMb($zipAsset['size']) }})</a>
                        @endif
                    </div>
                </div>

                @if($legacyAgent = \App\Support\LegacyPraAgentDownload::current())
                <div id="pra-agent-legacy" class="bg-white rounded-xl border border-gray-200 shadow-sm p-6 flex flex-col">
                    <h3 data-download-app="legacy" class="font-serif text-lg text-[#052730] mb-1">
                        <svg aria-hidden="true" focusable="false" class="w-6 h-6 text-[#0A4D5C]" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M3 4h18v14H3zM8 21h8M12 18v3M6 15h12M16 7h2"/></svg>
                        <span>TaxNest PRA POS Desktop Agent (Legacy 32-bit)</span>
                    </h3>
                    <p data-download-meta class="text-xs font-semibold text-gray-600 mb-3">Windows 7 SP1 / 8 / 8.1 · v{{ $legacyAgent['version'] }}</p>
                    <p class="text-sm text-gray-500 leading-relaxed flex-1">Online billing and silent thermal printing for older Windows counters.</p>
                    <a href="{{ route('public.agent.download', ['type' => 'legacy-x86']) }}" class="mt-5 block text-center bg-[#0A4D5C] hover:bg-[#083D49] text-white text-sm font-semibold px-4 py-3 rounded-lg">Download 32-bit installer</a>
                </div>
                @endif

                @if($posApkVisible)
                <div class="bg-white rounded-xl border border-gray-200 shadow-sm p-6 flex flex-col">
                    <h3 data-download-app="pos" class="font-serif text-lg text-[#052730] mb-1">
                        <svg aria-hidden="true" focusable="false" class="w-6 h-6 text-[#B8912A]" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M12 18h.01M8 21h8a2 2 0 002-2V5a2 2 0 00-2-2H8a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg>
                        <span>TaxNest PRA POS</span>
                    </h3>
                    <p data-download-meta class="text-xs font-semibold uppercase tracking-widest text-gray-400 mb-3">Android 7+ · APK{{ $cards['pos']['version'] ? ' · v' . $cards['pos']['version'] : '' }} · {{ $fmtMb(filesize($cards['pos']['path'])) }}</p>
                    @if($cards['pos']['version'] === '1.2.0')
                        <span data-phone-name>On your phone: <strong>TaxNest POS</strong></span>
                    @endif
                    <p class="text-sm text-gray-500 leading-relaxed flex-1">Your complete POS panel on mobile — every team member signs in with their normal login (owner, admin, cashier, waiter, rider) and sees exactly their own screens.</p>
                    <div class="mt-5">
                        <a href="{{ \App\Support\TaxNestDownloads::apk('downloads/taxnest-pos.apk').$androidDownloadSuffix }}" class="block text-center bg-[#0A4D5C] hover:bg-[#083D49] text-white text-sm font-semibold px-4 py-3 rounded-lg transition-colors">Download APK</a>
                    </div>
                </div>

                @endif
                @if($fbrPosApkVisible)
            <div class="bg-white rounded-xl border border-gray-200 shadow-sm p-6 flex flex-col">
                <h3 data-download-app="fbrpos" class="font-serif text-lg text-[#052730] mb-1">
                    <svg aria-hidden="true" focusable="false" class="w-6 h-6 text-emerald-600" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M5 21V3l3 2 4-2 4 2 3-2v18l-3-2-4 2-4-2-3 2ZM9 9h6m-6 4h3m3 0h.1"/></svg>
                    <span>TaxNest FBR POS</span>
                </h3>
                <p data-download-meta class="text-xs font-semibold uppercase tracking-widest text-gray-400 mb-3">Android 7+ · APK{{ $fbrPosApkVersion ? ' · v' . $fbrPosApkVersion : '' }} · {{ $fmtMb(filesize($fbrPosApkPath)) }}</p>
                <p class="text-sm text-gray-500 leading-relaxed flex-1">Standalone FBR POS for retail billing, stock and sales reports.</p>
                <div class="mt-4">
                    <a href="{{ \App\Support\TaxNestDownloads::apk('downloads/taxnest-fbr-pos.apk').$androidDownloadSuffix }}" class="block text-center bg-[#0A4D5C] hover:bg-[#083D49] text-white text-sm font-semibold px-4 py-3 rounded-lg transition-colors">Download APK</a>
                </div>
            </div>
            @endif

            @if($diApkVisible)
                <div class="bg-white rounded-xl border border-gray-200 shadow-sm p-6 flex flex-col">
                    <h3 data-download-app="di" class="font-serif text-lg text-[#052730] mb-1">
                        <svg aria-hidden="true" focusable="false" class="w-6 h-6 text-emerald-600" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                        <span>TaxNest Digital Invoices</span>
                    </h3>
                    <p data-download-meta class="text-xs font-semibold uppercase tracking-widest text-gray-400 mb-3">Android 7+ · APK{{ $cards['di']['version'] ? ' · v' . $cards['di']['version'] : '' }} · {{ $fmtMb(filesize($cards['di']['path'])) }}</p>
                    @if($cards['di']['version'] === '1.0.3')
                        <span data-phone-name>On your phone: <strong>TaxNest DI</strong></span>
                    @endif
                    <p class="text-sm text-gray-500 leading-relaxed flex-1">Your complete Digital Invoicing panel on mobile — create FBR invoices, track compliance, manage customers and download PDFs, all from your phone. </p>
                    <div class="mt-5">
                        <a href="{{ \App\Support\TaxNestDownloads::apk('downloads/taxnest-di.apk').$androidDownloadSuffix }}" class="block text-center bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-semibold px-4 py-3 rounded-lg transition-colors">Download APK</a>
                    </div>
                </div>
                @endif

                <!-- Waiter App (Android) — only shown when waiter_app_latest_version is set + APK exists (Task #463) -->
                @if($waiterApkVisible)
                <div class="bg-white rounded-xl border border-gray-200 shadow-sm p-6 flex flex-col">
                    <h3 data-download-app="waiter" class="font-serif text-lg text-[#052730] mb-1">
                        <svg aria-hidden="true" focusable="false" class="w-6 h-6 text-amber-600" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"/></svg>
                        <span>TaxNest Waiter</span>
                    </h3>
                    <p data-download-meta class="text-xs font-semibold uppercase tracking-widest text-gray-400 mb-3">Android 7+ · APK{{ $cards['waiter']['version'] ? ' · v' . $cards['waiter']['version'] : '' }} · {{ $fmtMb(filesize($cards['waiter']['path'])) }}</p>
                    <span data-phone-name>Also known as <bdi lang="ur" dir="rtl">ٹیکس نیسٹ ویٹر</bdi></span>
                    <p class="text-sm text-gray-500 leading-relaxed flex-1">For restaurant waiters — take table orders on the phone, send them straight to the kitchen and keep an eye on order status without leaving the floor.</p>
                    <div class="mt-5">
                        <a href="{{ \App\Support\TaxNestDownloads::apk('downloads/taxnest-waiter.apk').$androidDownloadSuffix }}" class="block text-center bg-amber-600 hover:bg-amber-700 text-white text-sm font-semibold px-4 py-3 rounded-lg transition-colors">Download APK</a>
                    </div>
                </div>
                @endif

                <!-- TaxNest Caller ID App (Android) — only shown when caller_app_latest_version is set in admin settings -->
                @if($callerApkVisible)
                <div class="bg-white rounded-xl border border-gray-200 shadow-sm p-6 flex flex-col">
                    <h3 data-download-app="caller" class="font-serif text-lg text-[#052730] mb-1">
                        <svg aria-hidden="true" focusable="false" class="w-6 h-6 text-sky-600" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/></svg>
                        <span>TaxNest Caller</span>
                    </h3>
                    <p data-download-meta class="text-xs font-semibold uppercase tracking-widest text-gray-400 mb-3">Android 8+ · APK{{ $cards['caller']['version'] ? ' · v' . $cards['caller']['version'] : '' }} · {{ $fmtMb(filesize($cards['caller']['path'])) }}</p>
                    @if($cards['caller']['version'] === '1.7.1')
                        <span data-phone-name>On your phone: <strong>TaxNest Caller ID</strong></span>
                    @endif
                    <p class="text-sm text-gray-500 leading-relaxed flex-1">For the shop phone — when a customer rings the shop SIM, the POS sale screen instantly shows who is calling with their purchase history, ready to start their bill. </p>
                    @if($callerPlusApkVisible)
                    <p class="text-sm text-gray-600 mt-3">Choose one version per phone. Caller handles SIM calls only. For SIM and WhatsApp calls, <a href="#caller-whatsapp" class="text-sky-700 underline hover:no-underline">see Caller+ below</a>.</p>
                    @else
                    <p class="text-xs text-gray-400 mt-3">Catches normal SIM calls. WhatsApp calls are not detected by this build.</p>
                    @endif
                    <div class="mt-5">
                        <a href="{{ \App\Support\TaxNestDownloads::apk('downloads/taxnest-caller.apk').$androidDownloadSuffix }}" class="block text-center bg-sky-700 hover:bg-sky-800 text-white text-sm font-semibold px-4 py-3 rounded-lg transition-colors">Download APK</a>
                    </div>
                </div>
                @endif

                @if($riderApkVisible)
                <div class="bg-white rounded-xl border border-gray-200 shadow-sm p-6 flex flex-col">
                    <h3 data-download-app="rider" class="font-serif text-lg text-[#052730] mb-1">
                        <svg aria-hidden="true" focusable="false" class="w-6 h-6 text-[#0A4D5C]" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M17.657 16.657L13.414 20.9a2 2 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                        <span>TaxNest Rider</span>
                    </h3>
                    <p data-download-meta class="text-xs font-semibold uppercase tracking-widest text-gray-400 mb-3">Android 7+ · APK{{ $cards['rider']['version'] ? ' · v' . $cards['rider']['version'] : '' }} · {{ $fmtMb(filesize($cards['rider']['path'])) }}</p>
                    <p class="text-sm text-gray-500 leading-relaxed flex-1">For delivery riders — duty on/off, assigned orders and live location sharing while on duty, so the shop can track deliveries on the map in real time.</p>
                    <div class="mt-5">
                        <a href="{{ \App\Support\TaxNestDownloads::apk('downloads/taxnest-rider.apk').$androidDownloadSuffix }}" class="block text-center bg-[#0A4D5C] hover:bg-[#083D49] text-white text-sm font-semibold px-4 py-3 rounded-lg transition-colors">Download APK</a>
                    </div>
                </div>
                @endif
            </div>

            @if($callerPlusApkVisible)
            <div id="caller-whatsapp" class="mt-8 bg-white rounded-xl border border-sky-200 p-6 scroll-mt-24">
                <h4 data-download-app="caller_plus" class="font-serif text-lg text-[#052730]">
                    <svg aria-hidden="true" focusable="false" class="w-6 h-6 text-sky-600" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/><path stroke-width="2" stroke-linecap="round" d="M14 6h7m-3.5-3.5v7"/></svg>
                    <span>TaxNest Caller+</span>
                </h4>
                <p data-download-meta class="mt-1 text-xs font-semibold uppercase tracking-widest text-gray-400">Android 8+ · APK{{ $cards['caller_plus']['version'] ? ' · v' . $cards['caller_plus']['version'] : '' }} · {{ $fmtMb(filesize($cards['caller_plus']['path'])) }}</p>
                @if($cards['caller_plus']['version'] === '1.7.1')
                    <span data-phone-name>On your phone: <strong>TaxNest Caller ID</strong></span>
                @endif
                <p class="mt-2 text-sm text-gray-600">Caller+ handles SIM and WhatsApp calls. WhatsApp call detection requires Android notification access.</p>
                <p class="mt-2 text-sm text-gray-600">If Play Protect blocks the installation, keep it on and <a href="/contact" class="text-sky-700 underline hover:no-underline">contact TaxNest support</a>.</p>
                @if($callerApkVisible)
                <p class="mt-2 text-sm text-gray-600">Choose one version per phone. For SIM calls only, choose TaxNest Caller above.</p>
                @endif
                <a href="{{ \App\Support\TaxNestDownloads::apk('downloads/taxnest-caller-plus.apk').$androidDownloadSuffix }}" class="mt-4 inline-block rounded-lg bg-sky-700 px-5 py-3 text-center text-sm font-semibold text-white transition-colors hover:bg-sky-800">Download TaxNest Caller+ APK</a>
            </div>
            @endif

            <!-- Install help -->
            <div class="mt-8 bg-white rounded-xl border border-gray-200 shadow-sm p-6">
                <h4 class="font-serif text-lg text-[#052730] mb-3">Installing an APK on Android</h4>
                <ol class="list-decimal pl-5 space-y-1.5 text-sm text-gray-600 leading-relaxed">
                    <li>Download the APK on your phone and tap the file in your notifications or Downloads folder.</li>
                    <li>If Android asks about "unknown apps", tap <strong>Settings → Allow from this source</strong>, then go back and tap <strong>Install</strong>. This appears because the app is installed directly from our website instead of the Play Store — it is signed by TaxNest and safe.</li>
                    <li>Open the app and sign in with the same login you use on the website.</li>
                </ol>
                <p class="text-xs text-gray-500 mt-4">The Desktop Agent pairs with your shop from inside your POS panel (Settings → Desktop App). Apps are free — features follow your TaxNest package.</p>
                <p class="text-sm text-gray-600 mt-3 font-medium">Koi bhi issue aaye — install, login ya printing ka — to <a href="/contact" class="text-[#0A4D5C] underline hover:no-underline">support ko message bhejein</a>, hum foran madad karenge.</p>
            </div>
        </section>
    </main>

    <x-site-footer />
    <x-whatsapp-support />
</body>
</html>
