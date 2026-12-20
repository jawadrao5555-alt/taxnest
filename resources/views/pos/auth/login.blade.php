<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <link rel="stylesheet" href="{{ asset('css/mobile.css?v=2.6') }}">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="robots" content="noindex, follow">
        <title>TaxNest PRA POS — {{ __('pos.auth_login_title') }}</title>
        {{-- Fonts: non-blocking loader — never link a font stylesheet directly (see partials/font-css). --}}
        @include('partials.font-css', ['fontFamilies' => 'figtree:400,500,600,700'])
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        {{-- Urdu-script UI font — self-renders ONLY for locale 'ur' (Task 1287).
             This page has its own <html> head (it does not use a layout), so it
             needs the include of its own or اردو users see the system Naskh on
             the very first screen they open. --}}
        @include('partials.urdu-font')
        <style>
            @keyframes float { 0%, 100% { transform: translateY(0px); } 50% { transform: translateY(-8px); } }
            @keyframes pulse-glow { 0%, 100% { opacity: 0.4; } 50% { opacity: 0.7; } }
            .animate-float { animation: float 6s ease-in-out infinite; }
        </style>
    </head>
    <body class="font-sans text-gray-900 antialiased">
        <div class="min-h-screen flex flex-col items-center justify-center relative overflow-hidden" style="background: linear-gradient(135deg, #1e1b4b 0%, #312e81 25%, #4c1d95 50%, #581c87 75%, #3b0764 100%);">
            <div class="absolute inset-0 overflow-hidden">
                <div class="absolute top-1/4 left-1/4 w-96 h-96 bg-purple-500/20 rounded-full blur-3xl" style="animation: pulse-glow 4s ease-in-out infinite;"></div>
                <div class="absolute bottom-1/4 right-1/4 w-80 h-80 bg-violet-400/15 rounded-full blur-3xl" style="animation: pulse-glow 6s ease-in-out infinite 1s;"></div>
                <div class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2 w-[600px] h-[600px] bg-purple-600/10 rounded-full blur-3xl"></div>
            </div>

            <div class="relative z-10">
                <div class="text-center mb-6">
                    <a href="/pos" class="inline-block">
                        <img src="/icons/nest-pra/icon-192.png" alt="Nest Pra Pos" class="w-20 h-20 mx-auto rounded-2xl shadow-2xl shadow-purple-500/40 ring-1 ring-white/10">
                    </a>
                    <h1 class="mt-4 text-2xl font-extrabold text-white tracking-tight">Nest Pra Pos</h1>
                    <p class="text-purple-200/60 text-sm mt-1">{{ __('pos.auth_pra_tagline') }}</p>
                    <div class="mt-3 flex justify-center">
                        <x-pwa-install color="purple" label="{{ __('pos.auth_install_pra') }}" />
                    </div>
                    <div class="mt-3">
                        <x-guest-language-picker :action="route('pos.guest-language')" theme="purple" />
                    </div>
                </div>

                <div class="w-full max-w-md mx-auto px-4">
                    <div class="rounded-2xl overflow-hidden" style="background: rgba(255,255,255,0.07); backdrop-filter: blur(24px); border: 1px solid rgba(255,255,255,0.12); box-shadow: 0 25px 60px -12px rgba(0,0,0,0.5), 0 0 0 1px rgba(139, 92, 246, 0.1);">
                        @if(session('status'))
                        <div class="px-6 pt-5">
                            <div class="font-medium text-sm text-green-400 bg-green-500/10 border border-green-500/20 rounded-lg px-3 py-2">{{ session('status') }}</div>
                        </div>
                        @endif
                        @if(session('error'))
                        <div class="px-6 pt-5">
                            <div class="font-medium text-sm text-red-400 bg-red-500/10 border border-red-500/20 rounded-lg px-3 py-2">{{ session('error') }}</div>
                        </div>
                        @endif

                        <div class="px-6 pt-6 pb-2 text-center">
                            <h2 class="text-lg font-bold text-white">{{ __('pos.auth_welcome_back') }}</h2>
                            <p class="text-sm text-purple-200/50 mt-1">{{ __('pos.auth_sign_in_sub') }}</p>
                        </div>

                        <form method="POST" action="/pos/login" class="px-6 pb-6 pt-4 space-y-4">
                            @csrf
                            <div>
                                <label for="login" class="block text-sm font-medium text-purple-100/70 mb-1.5">{{ __('pos.auth_login_field') }}</label>
                                <input id="login" type="text" name="login" value="{{ old('login') }}" required autofocus autocomplete="username" placeholder="{{ __('pos.auth_ph_credential') }}" class="w-full rounded-xl text-sm text-white placeholder-purple-300/30 transition" style="background: rgba(255,255,255,0.06); border: 1px solid rgba(255,255,255,0.12); padding: 11px 14px; outline: none;" onfocus="this.style.borderColor='rgba(139,92,246,0.5)'; this.style.boxShadow='0 0 0 3px rgba(139,92,246,0.15)';" onblur="this.style.borderColor='rgba(255,255,255,0.12)'; this.style.boxShadow='none';">
                                <p class="text-[11px] text-purple-200/40 mt-1.5 leading-snug">{{ __('pos.auth_login_id_hint') }}</p>
                                @error('login')
                                <p class="text-sm text-red-400 mt-1.5">{{ $message }}</p>
                                @enderror
                            </div>

                            <div>
                                <label for="password" class="block text-sm font-medium text-purple-100/70 mb-1.5">{{ __('pos.auth_password') }}</label>
                                <input id="password" type="password" name="password" required autocomplete="current-password" placeholder="{{ __('pos.auth_ph_password') }}" class="w-full rounded-xl text-sm text-white placeholder-purple-300/30 transition" style="background: rgba(255,255,255,0.06); border: 1px solid rgba(255,255,255,0.12); padding: 11px 14px; outline: none;" onfocus="this.style.borderColor='rgba(139,92,246,0.5)'; this.style.boxShadow='0 0 0 3px rgba(139,92,246,0.15)';" onblur="this.style.borderColor='rgba(255,255,255,0.12)'; this.style.boxShadow='none';">
                                @error('password')
                                <p class="text-sm text-red-400 mt-1.5">{{ $message }}</p>
                                @enderror
                            </div>

                            <div class="flex items-center justify-between">
                                <label class="flex items-center">
                                    <input id="remember_me" type="checkbox" name="remember" @if(str_contains(request()->userAgent() ?? '', 'NestPOSDesktop')) checked @endif class="rounded border-purple-300/30 bg-white/5 text-purple-500 focus:ring-purple-500 focus:ring-offset-0 w-4 h-4">
                                    <span class="ml-2 text-sm text-purple-200/50">{{ __('pos.auth_remember_me') }}</span>
                                </label>
                                <a href="{{ route('password.request', ['panel' => 'pos']) }}" class="text-sm text-purple-300/70 hover:text-purple-200 transition">{{ __('pos.auth_forgot_password') }}</a>
                            </div>

                            <button type="submit" class="w-full py-3 rounded-xl text-sm font-bold text-white transition-all duration-200" style="background: linear-gradient(135deg, #7c3aed, #a855f7); box-shadow: 0 4px 20px rgba(124, 58, 237, 0.4);" onmouseover="this.style.boxShadow='0 6px 28px rgba(124, 58, 237, 0.55)'; this.style.transform='translateY(-1px)';" onmouseout="this.style.boxShadow='0 4px 20px rgba(124, 58, 237, 0.4)'; this.style.transform='translateY(0)';">
                                {{ __('pos.auth_sign_in') }}
                            </button>

                            <div class="pt-3 border-t border-white/10 text-center">
                                <p class="text-sm text-purple-200/40">
                                    {{ __('pos.auth_no_account') }}
                                    <a href="/pos/register" class="font-semibold text-purple-300 hover:text-white transition">{{ __('pos.auth_sign_up') }}</a>
                                </p>
                            </div>
                        </form>
                    </div>
                </div>

                <div class="mt-5 text-center">
                    <a href="/digital-invoice" class="text-xs text-purple-300/30 hover:text-purple-200/60 transition">{{ __('pos.auth_di_portal') }}</a>
                </div>
            </div>
        </div>
        <x-whatsapp-support />
    </body>
</html>
