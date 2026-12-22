<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#052730">
    <link rel="icon" type="image/svg+xml" href="/images/brand/taxnest-mark.svg">
    <link rel="icon" type="image/x-icon" href="/favicon.ico">
    <title>FBR POS Software for Retailers in Pakistan | TaxNest</title>
    <meta name="description" content="FBR POS software for Pakistani retailers: counter billing, sales returns, inventory and fiscal acknowledgements through your configured FBR integration.">
    <link rel="canonical" href="https://taxnest.pk/fbr-pos-landing">
    @include('partials.meta-og', [
        'ogTitle' => 'FBR POS Software for Retailers in Pakistan | TaxNest',
        'ogDescription' => 'Manage counter billing, sales returns, stock and FBR fiscal acknowledgements in one retail workspace.',
        'ogUrl' => 'https://taxnest.pk/fbr-pos-landing',
    ])
    <script type="application/ld+json">
    {
        "@@context": "https://schema.org",
        "@@type": "SoftwareApplication",
        "@@id": "https://taxnest.pk/fbr-pos-landing#software",
        "name": "TaxNest FBR POS",
        "applicationCategory": "BusinessApplication",
        "operatingSystem": "Web",
        "description": "FBR POS software for Pakistani retailers with sales, returns, stock and fiscal acknowledgement workflows.",
        "url": "https://taxnest.pk/fbr-pos-landing",
        "publisher": { "@@id": "https://taxnest.pk/#organization" }
    }
    </script>
    {{-- Fonts: non-blocking loader — never link a font stylesheet directly (see partials/font-css). --}}
    @include('partials.font-css', ['fontFamilies' => 'playfair-display:400,600,700|inter:400,500,600,700,800'])
    @include('partials.fast-first-paint')
    <style>
        :root {
            --teal-dark: #052730;
            --teal-main: #0A4D5C;
            --teal-light: #1B7C8C;
            --gold: #E7BF3B;
            --paper: #FDFBF7;
            --ink: #1F2937;
            --fbr-blue: #1d4ed8;
            --fbr-blue-hover: #1e40af;
        }
        body { 
            font-family: 'Inter', system-ui, -apple-system, sans-serif; 
            background-color: var(--paper);
            color: var(--ink);
            -webkit-font-smoothing: antialiased;
        }
        h1, h2, h3, h4, h5, h6, .font-serif {
            font-family: 'Playfair Display', serif;
        }
        [x-cloak] { display: none !important; }
        
        .fade-in-up {
            opacity: 0;
            transform: translateY(20px);
            transition: opacity 0.8s ease-out, transform 0.8s ease-out;
        }
        .fade-in-up.is-visible {
            opacity: 1;
            transform: translateY(0);
        }

        .btn-solid {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0.75rem 1.5rem;
            font-weight: 600;
            font-size: 0.875rem;
            border-radius: 0.375rem;
            transition: all 0.2s ease;
        }
        .btn-primary {
            background-color: var(--teal-dark);
            color: #FFFFFF;
            border: 1px solid transparent;
        }
        .btn-primary:hover {
            background-color: var(--teal-main);
        }
        .btn-gold {
            background-color: var(--gold);
            color: #062A33;
            border: 1px solid transparent;
        }
        .btn-gold:hover {
            background-color: #F2D06B;
        }
        .btn-fbr {
            background-color: var(--fbr-blue);
            color: #FFFFFF;
            border: 1px solid transparent;
        }
        .btn-fbr:hover {
            background-color: var(--fbr-blue-hover);
        }

        .bg-grid-pattern {
            background-image: linear-gradient(rgba(0,0,0,0.03) 1px, transparent 1px),
                              linear-gradient(90deg, rgba(0,0,0,0.03) 1px, transparent 1px);
            background-size: 40px 40px;
        }
        
        .receipt-edge-top {
            background-image: radial-gradient(circle at 10px 0, transparent 10px, #ffffff 11px);
            background-size: 20px 20px;
            background-repeat: repeat-x;
            height: 20px;
            width: 100%;
            margin-top: -20px;
        }

        .receipt-edge-bottom {
            background-image: radial-gradient(circle at 10px 20px, transparent 10px, #ffffff 11px);
            background-size: 20px 20px;
            background-repeat: repeat-x;
            height: 20px;
            width: 100%;
            margin-bottom: -20px;
        }

        .nav-scrolled {
            background-color: rgba(253, 251, 247, 0.98);
            border-bottom: 1px solid rgba(0,0,0,0.08);
        }
        .nav-transparent {
            background-color: transparent;
            border-bottom: 1px solid transparent;
        }
    </style>
    {{-- Urdu-script font (Task 1287) — inert unless the app locale is ever 'ur'. --}}
    @include('partials.urdu-font')
    <link rel="stylesheet" href="{{ asset('css/public-controls.css') }}?v={{ @filemtime(public_path('css/public-controls.css')) }}">
</head>
<body x-data="{ scrolled: false, mobileOpen: false, showLoginModal: {{ ($errors->any() || old('login')) ? 'true' : 'false' }} }" @scroll.window="scrolled = (window.pageYOffset > 20)">
    <div id="tn-boot" aria-hidden="true"><span>FBR&nbsp;<b>POS</b></span></div>

    <!-- Login Modal -->
    <div x-show="showLoginModal" x-cloak 
         x-transition.opacity.duration.200ms
         class="fixed inset-0 z-[100] flex items-center justify-center bg-black/60 backdrop-blur-sm px-4" 
         @click.self="showLoginModal = false" @keydown.escape.window="showLoginModal = false">
        
        <div x-show="showLoginModal" 
             x-transition:enter="transition ease-out duration-200" 
             x-transition:enter-start="opacity-0 scale-95" 
             x-transition:enter-end="opacity-100 scale-100" 
             x-transition:leave="transition ease-in duration-150" 
             x-transition:leave-start="opacity-100 scale-100" 
             x-transition:leave-end="opacity-0 scale-95" 
             class="w-full max-w-md bg-[#FDFBF7] border border-gray-200 rounded-lg shadow-xl overflow-hidden">

            <div class="px-6 py-5 border-b border-gray-200 flex justify-between items-center bg-white">
                <div class="flex items-center space-x-3">
                    <div class="w-8 h-8 rounded bg-[#0A4D5C] flex items-center justify-center">
                        <svg class="w-4 h-4 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 7h6m0 10v-3m-3 3h.01M9 17h.01M9 14h.01M12 14h.01M15 11h.01M12 11h.01M9 11h.01M7 21h10a2 2 0 002-2V5a2 2 0 00-2-2H7a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg>
                    </div>
                    <div>
                        <h3 class="text-lg font-serif text-[#052730] font-bold">FBR POS Login</h3>
                    </div>
                </div>
                <button type="button" aria-label="Close login" @click="showLoginModal = false" class="tn-public-control tn-public-close transition p-2">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>
            
            <form method="POST" action="/fbr-pos/login" class="tn-public-login p-6 space-y-5 bg-white">
                @csrf
                <div>
                    <label class="block text-sm font-semibold text-[#052730] mb-1.5">Email, Phone, Username, CNIC or NTN</label>
                    <input type="text" name="login" required autofocus 
                           class="w-full px-4 py-2 border border-gray-300 rounded-md text-sm focus:ring-1 focus:ring-[#0A4D5C] focus:border-[#0A4D5C] outline-none transition-colors" 
                           placeholder="Enter your credential">
                </div>
                <div>
                    <label class="block text-sm font-semibold text-[#052730] mb-1.5">Password</label>
                    <input type="password" name="password" required autocomplete="current-password" 
                           class="w-full px-4 py-2 border border-gray-300 rounded-md text-sm focus:ring-1 focus:ring-[#0A4D5C] focus:border-[#0A4D5C] outline-none transition-colors" 
                           placeholder="Enter your password">
                </div>
                
                <div class="flex items-center justify-between pt-1">
                    <label class="flex items-center cursor-pointer">
                        <input type="checkbox" name="remember" class="rounded border-gray-300 text-[#0A4D5C] focus:ring-[#0A4D5C] w-4 h-4">
                        <span class="ml-2 text-sm text-gray-600 font-medium">Remember me</span>
                    </label>
                    <a href="{{ route('password.request', ['panel' => 'fbrpos']) }}" class="text-sm font-semibold text-[#0A4D5C] hover:text-[#052730] transition">Forgot Password?</a>
                </div>
                
                @if($errors->any())
                <div class="bg-red-50 border border-red-200 rounded-md p-3">
                    @foreach($errors->all() as $error)
                    <p class="text-sm font-medium text-red-600">{{ $error }}</p>
                    @endforeach
                </div>
                @endif
                
                <div class="pt-2">
                    <button type="submit" class="w-full py-2.5 bg-[#052730] hover:bg-[#0A4D5C] text-white rounded-md text-sm font-bold transition-colors">
                        Sign In to POS
                    </button>
                </div>
                
                <div class="text-center pt-3 border-t border-gray-100 mt-5">
                    <span class="text-sm text-gray-500">New retailer?</span>
                    <a href="/fbr-pos/register" class="text-sm font-bold text-[#0A4D5C] hover:text-[#052730] transition ml-1">Create an account</a>
                </div>
            </form>
        </div>
    </div>

    <!-- Navigation -->
    <nav :class="(scrolled || mobileOpen) ? 'nav-scrolled' : 'nav-transparent'" class="fixed top-0 w-full z-50 transition-colors duration-200">
        <div class="max-w-[1200px] mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex items-center justify-between h-20">
                <div class="flex items-center">
                    <a href="/" class="flex-shrink-0 flex items-center">
                        <img src="{{ asset('images/brand/taxnest-logo.svg') }}" x-show="scrolled || mobileOpen" alt="TaxNest" class="h-8 w-auto">
                        <img src="{{ asset('images/brand/taxnest-logo-white.svg') }}" x-show="!scrolled && !mobileOpen" alt="TaxNest" class="h-8 w-auto">
                        <div class="hidden sm:block w-px h-5 mx-4" :class="scrolled ? 'bg-gray-300' : 'bg-white/20'"></div>
                        <span class="hidden sm:block text-xs font-bold tracking-widest uppercase" :class="scrolled ? 'text-gray-500' : 'text-white/70'">TaxNest FBR POS</span>
                    </a>
                </div>
                
                <div class="hidden md:flex items-center space-x-8">
                    <a href="#architecture" class="text-sm font-semibold transition-colors" :class="scrolled ? 'text-[#052730] hover:text-[#0A4D5C]' : 'text-white/90 hover:text-white'">Architecture</a>
                    <a href="#features" class="text-sm font-semibold transition-colors" :class="scrolled ? 'text-[#052730] hover:text-[#0A4D5C]' : 'text-white/90 hover:text-white'">Features</a>
                    <a href="#pricing" class="text-sm font-semibold transition-colors" :class="scrolled ? 'text-[#052730] hover:text-[#0A4D5C]' : 'text-white/90 hover:text-white'">Pricing</a>
                    
                    <div class="w-px h-5" :class="scrolled ? 'bg-gray-300' : 'bg-white/20'"></div>
                    
                    <button @click="showLoginModal = true" class="text-sm font-semibold transition-colors" :class="scrolled ? 'text-[#052730] hover:text-[#0A4D5C]' : 'text-white hover:text-white/80'">Sign In</button>
                    <a href="/fbr-pos/register" class="btn-solid" :class="scrolled ? 'bg-[#052730] text-white hover:bg-[#0A4D5C]' : 'bg-white text-[#052730] hover:bg-gray-100'">Sign up</a>
                </div>

                <div class="flex items-center md:hidden">
                    <button @click="mobileOpen = !mobileOpen" class="p-2 -mr-2 focus:outline-none" aria-label="Menu">
                        <svg x-show="!mobileOpen" class="w-6 h-6" :class="scrolled ? 'text-gray-800' : 'text-white'" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/></svg>
                        <svg x-show="mobileOpen" x-cloak class="w-6 h-6 text-gray-800" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>
            </div>
        </div>

        <div x-show="mobileOpen" x-cloak @click.away="mobileOpen = false" class="md:hidden border-t border-gray-200 bg-[#FDFBF7]">
            <div class="px-4 py-4 space-y-1">
                <a href="#architecture" class="block px-3 py-2.5 rounded text-sm font-semibold text-gray-700 hover:bg-gray-100" @click="mobileOpen = false">Architecture</a>
                <a href="#features" class="block px-3 py-2.5 rounded text-sm font-semibold text-gray-700 hover:bg-gray-100" @click="mobileOpen = false">Features</a>
                <a href="#pricing" class="block px-3 py-2.5 rounded text-sm font-semibold text-gray-700 hover:bg-gray-100" @click="mobileOpen = false">Pricing</a>
                <div class="border-t border-gray-200 my-2 pt-2"></div>
                <button @click="showLoginModal = true; mobileOpen = false" class="w-full text-left block px-3 py-2.5 rounded text-sm font-semibold text-gray-700 hover:bg-gray-100">Sign In to POS</button>
                <a href="/fbr-pos/register" class="block px-3 py-2.5 mt-2 rounded text-sm font-semibold text-white bg-[#052730] text-center" @click="mobileOpen = false">Sign up</a>
            </div>
        </div>
    </nav>

    <!-- Hero: Editorial Center -->
    <section class="relative bg-[#052730] pt-32 pb-48 lg:pt-48 lg:pb-64 overflow-hidden border-b border-[#0A4D5C]">
        <div class="absolute inset-0 bg-[url('data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSI0IiBoZWlnaHQ9IjQiPjxyZWN0IHdpZHRoPSI0IiBoZWlnaHQ9IjQiIGZpbGw9IiNmZmZmZmYiIGZpbGwtb3BhY2l0eT0iMC4wNSIvPjwvc3ZnPg==')]"></div>
        <div class="max-w-[1000px] mx-auto px-4 sm:px-6 lg:px-8 relative z-10 text-center">
            
            <div class="fade-in-up">
                <h1 class="text-5xl sm:text-6xl lg:text-7xl font-serif text-white leading-[1.1] mb-8">
                    FBR POS software<br>for Pakistani retailers.
                </h1>
                
                <p class="text-xl text-white/80 mb-12 max-w-2xl mx-auto font-light leading-relaxed">
                    Scan items, record returns and check the FBR response for each retail sale. Compare monthly bill limits, team accounts and counters before choosing a package.
                </p>
                
                <div class="flex flex-col sm:flex-row justify-center gap-4">
                    <a href="/fbr-pos/register" class="btn-solid btn-gold px-8 py-4 text-base">
                        Sign up for FBR POS
                    </a>
                    <button @click="showLoginModal = true" class="btn-solid bg-[#07333E] text-white hover:bg-[#0A4D5C] px-8 py-4 text-base border border-white/10">
                        Sign In
                    </button>
                </div>
            </div>
            
        </div>
    </section>

    <!-- HTML Artifact Overlapping Hero -->
    <div class="relative z-20 max-w-[1200px] mx-auto px-4 sm:px-6 lg:px-8 -mt-32 lg:-mt-48 mb-24 flex justify-center fade-in-up" style="transition-delay: 200ms;">
        <div class="w-full max-w-sm bg-white shadow-2xl relative border border-gray-200 transform rotate-1">
            <div class="receipt-edge-top"></div>
            <div class="p-6 font-mono text-xs text-gray-900 leading-snug">
                <!-- Receipt Header -->
                <div class="text-center mb-6">
                    <h2 class="font-bold text-lg leading-none mb-1">BISMILLAH SUPER STORE</h2>
                    <div class="text-gray-600">Main Boulevard, Gulberg III, Lahore</div>
                    <div class="mt-2 font-bold">NTN: 8943211-8</div>
                    <div class="font-bold">STRN: 3277876113944</div>
                </div>

                <div class="border-b border-dashed border-gray-400 pb-3 mb-3 flex justify-between">
                    <div>
                        <div>Date: 14-Aug-2026</div>
                        <div>Time: 18:45:22</div>
                    </div>
                    <div class="text-right">
                        <div>Till: 03</div>
                        <div>User: Usman</div>
                    </div>
                </div>
                
                <table class="w-full mb-3">
                    <thead class="border-b border-dashed border-gray-400">
                        <tr>
                            <th class="text-left font-normal py-1">Item</th>
                            <th class="text-right font-normal py-1">Qty</th>
                            <th class="text-right font-normal py-1">Amount</th>
                        </tr>
                    </thead>
                    <tbody class="border-b border-dashed border-gray-400">
                        <tr>
                            <td class="py-1">Nestle Milkpak 1L</td>
                            <td class="text-right py-1">2</td>
                            <td class="text-right py-1">560.00</td>
                        </tr>
                        <tr>
                            <td class="py-1">Lipton Yellow 390g</td>
                            <td class="text-right py-1">1</td>
                            <td class="text-right py-1">1,450.00</td>
                        </tr>
                        <tr>
                            <td class="py-1">Tapal Danedar 400g</td>
                            <td class="text-right py-1">1</td>
                            <td class="text-right py-1">1,380.00</td>
                        </tr>
                        <tr>
                            <td class="py-2" colspan="3"></td>
                        </tr>
                    </tbody>
                </table>
                
                <div class="flex justify-between mb-1">
                    <span>Subtotal:</span>
                    <span>3,390.00</span>
                </div>
                <div class="flex justify-between mb-2">
                    <span>Sales Tax (18%):</span>
                    <span>610.20</span>
                </div>
                <div class="flex justify-between font-bold text-sm pt-2 border-t border-dashed border-gray-400 mb-6">
                    <span>TOTAL PKR:</span>
                    <span>4,000.20</span>
                </div>
                
                <div class="bg-gray-50 border border-gray-200 p-4 text-center">
                    <div class="text-[10px] uppercase font-bold tracking-widest text-[#1d4ed8] mb-3">Sample FBR fiscal receipt</div>
                    
                    <!-- CSS QR Code Placeholder -->
                    <div class="inline-block p-1 bg-white border border-gray-300 mb-3">
                        <div class="w-20 h-20 bg-grid-pattern opacity-60"></div>
                    </div>
                    
                    <div class="font-bold text-sm tracking-wider">FBR-INV-2026-0034</div>
                    <div class="text-[10px] mt-1 text-gray-500">Example only</div>
                </div>
            </div>
            <div class="receipt-edge-bottom"></div>
        </div>
    </div>

    <!-- Editorial Variety: Wide Stat Band -->
    <section class="py-16 bg-[#FDFBF7] border-y border-gray-200">
        <div class="max-w-[1200px] mx-auto px-4 sm:px-6 lg:px-8">
            <div class="grid grid-cols-1 md:grid-cols-3 gap-12 text-center md:text-left divide-y md:divide-y-0 md:divide-x divide-gray-200">
                <div class="fade-in-up py-4 md:py-0 md:pr-12">
                    <div class="text-5xl font-serif font-bold text-[#052730] mb-2">Submission status</div>
                    <div class="text-gray-600 font-medium">Track queued, accepted and failed submissions. Review the saved FBR response before taking action.</div>
                </div>
                <div class="fade-in-up py-4 md:py-0 md:px-12" style="transition-delay: 100ms;">
                    <div class="text-5xl font-serif font-bold text-[#052730] mb-2">Checkout</div>
                    <div class="text-gray-600 font-medium">Scan an item, adjust the quantity and record payment from the keyboard.</div>
                </div>
                <div class="fade-in-up py-4 md:py-0 md:pl-12" style="transition-delay: 200ms;">
                    <div class="text-5xl font-serif font-bold text-[#052730] mb-2">Branches</div>
                    <div class="text-gray-600 font-medium">Check the branch and counter limits in your package before setting up another shop.</div>
                </div>
            </div>
        </div>
    </section>

    <!-- Pricing -->
    <section id="pricing" class="py-24 bg-white border-b border-gray-200">
        <div class="max-w-[1200px] mx-auto px-4 sm:px-6 lg:px-8">
            <div class="text-center max-w-2xl mx-auto mb-16 fade-in-up">
                <h2 class="text-4xl font-serif text-[#052730] mb-4">FBR POS pricing and package limits</h2>
                <p class="text-gray-600 text-lg">Compare annual prices in PKR. Check the Products row for catalogue size and the Excel row for bulk imports. Choose a package to review the available billing periods at signup.</p>
            </div>

            @if(isset($plans) && $plans->count())
            {{-- Task 1483 — the comparison table IS the package block now: the
                 card stack that used to sit here repeated the table in prose and
                 its buttons carried no package. Every column heads with its own
                 yearly price and a button that starts signup on that exact
                 package. Generated by FbrPosPlanComparisonService from the same
                 pricing_plans columns the FBR gates read. --}}
            <x-fbr-plan-comparison :plans="$plans" surface="landing" />
            @endif
        </div>
    </section>

    <!-- Concrete Features: Asymmetrical Left-Aligned -->
    <section id="architecture" class="py-24 bg-white">
        <div class="max-w-[1200px] mx-auto px-4 sm:px-6 lg:px-8">
            <div class="mb-16 max-w-3xl fade-in-up">
                <h2 class="text-4xl font-serif text-[#052730] mb-6">How FBR POS integration works at the counter</h2>
                <p class="text-xl text-gray-600 leading-relaxed">
                    Your shop’s setup determines how TaxNest sends a sale to FBR. Before your first live sale, confirm the reporting route for each POS ID and test your receipt printer.
                </p>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-12 gap-12">
                <!-- Main Feature -->
                <div class="lg:col-span-7 bg-[#FDFBF7] border border-gray-200 p-10 fade-in-up">
                    <h3 class="text-2xl font-serif font-bold text-[#052730] mb-4">Cloud and local fiscal reporting</h3>
                    <p class="text-gray-700 leading-relaxed mb-6">
                        Track fiscal sales through the configured cloud or device route. Check local device acceptance and central confirmation separately before retrying an uncertain submission.
                    </p>
                    <ul class="space-y-3">
                        <li class="flex items-center text-sm font-medium text-gray-800">
                            <span class="w-1.5 h-1.5 bg-[#0A4D5C] rounded-full mr-3"></span> Review queued sales after a connection problem
                        </li>
                        <li class="flex items-center text-sm font-medium text-gray-800">
                            <span class="w-1.5 h-1.5 bg-[#0A4D5C] rounded-full mr-3"></span> Check the reason for a failed submission
                        </li>
                        <li class="flex items-center text-sm font-medium text-gray-800">
                            <span class="w-1.5 h-1.5 bg-[#0A4D5C] rounded-full mr-3"></span> Test receipt layout on your thermal printer
                        </li>
                    </ul>
                </div>

                <!-- Secondary Features -->
                <div class="lg:col-span-5 space-y-12">
                    <div class="fade-in-up" style="transition-delay: 100ms;">
                        <div class="w-10 h-1px bg-gray-300 mb-4"></div>
                        <h4 class="text-lg font-bold text-[#052730] mb-2">Manager PIN Overrides</h4>
                        <p class="text-gray-600 text-sm leading-relaxed">
                            Set staff permissions for each role and check which actions require a manager PIN before handing over a till.
                        </p>
                    </div>

                    <div class="fade-in-up" style="transition-delay: 200ms;">
                        <div class="w-10 h-1px bg-gray-300 mb-4"></div>
                        <h4 class="text-lg font-bold text-[#052730] mb-2">Provisional Bills</h4>
                        <p class="text-gray-600 text-sm leading-relaxed">
                            Print a draft for the customer to check quantities and prices before you complete the sale. A draft does not confirm FBR acceptance.
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Full Feature Grid -->
    <section id="features" class="py-24 bg-[#FDFBF7] border-t border-gray-200">
        <div class="max-w-[1200px] mx-auto px-4 sm:px-6 lg:px-8">
            <div class="mb-16 max-w-3xl fade-in-up">
                <span class="text-xs font-bold tracking-widest uppercase text-[#0A4D5C]">Everything at the counter</span>
                <h2 class="text-4xl font-serif text-[#052730] mt-3 mb-6">Retail billing, inventory and reports</h2>
                <p class="text-xl text-gray-600 leading-relaxed">
                    Choose the features your shop needs. Check the <a href="#pricing" class="font-semibold text-[#0A4D5C] underline">FBR POS package comparison</a> for offline billing, customer credit, kitchen slips and analytics.
                </p>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-6">
                <!-- Returns / Credit Notes -->
                <div class="bg-white border border-gray-200 p-8 fade-in-up">
                    <div class="w-10 h-10 rounded bg-[#0F6171]/10 flex items-center justify-center mb-5">
                        <svg class="w-5 h-5 text-[#0A4D5C]" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 15v-1a4 4 0 00-4-4H8m0 0l3 3m-3-3l3-3m9 14V5a2 2 0 00-2-2H6a2 2 0 00-2 2v16l4-2 4 2 4-2 4 2z"/></svg>
                    </div>
                    <h4 class="text-lg font-bold text-[#052730] mb-2">Returns &amp; Credit Notes</h4>
                    <p class="text-gray-600 text-sm leading-relaxed">Find the original sale, review the items being returned and check the credit note and stock adjustment against that sale.</p>
                </div>

                <!-- Loyalty -->
                <div class="bg-white border border-gray-200 p-8 fade-in-up" style="transition-delay: 50ms;">
                    <div class="w-10 h-10 rounded bg-[#0F6171]/10 flex items-center justify-center mb-5">
                        <svg class="w-5 h-5 text-[#0A4D5C]" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11.049 2.927c.3-.921 1.603-.921 1.902 0l1.519 4.674a1 1 0 00.95.69h4.915c.969 0 1.371 1.24.588 1.81l-3.976 2.888a1 1 0 00-.363 1.118l1.518 4.674c.3.922-.755 1.688-1.538 1.118l-3.976-2.888a1 1 0 00-1.176 0l-3.976 2.888c-.783.57-1.838-.196-1.538-1.118l1.518-4.674a1 1 0 00-.363-1.118l-3.976-2.888c-.783-.57-.38-1.81.588-1.81h4.914a1 1 0 00.951-.69l1.519-4.674z"/></svg>
                    </div>
                    <h4 class="text-lg font-bold text-[#052730] mb-2">Loyalty Points</h4>
                    <p class="text-gray-600 text-sm leading-relaxed">On eligible plans, set earning and redemption rates and check the points ledger for each customer.</p>
                </div>

                <!-- Promotions -->
                <div class="bg-white border border-gray-200 p-8 fade-in-up" style="transition-delay: 100ms;">
                    <div class="w-10 h-10 rounded bg-[#0F6171]/10 flex items-center justify-center mb-5">
                        <svg class="w-5 h-5 text-[#0A4D5C]" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-7 7a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 12V7a4 4 0 014-4z"/></svg>
                    </div>
                    <h4 class="text-lg font-bold text-[#052730] mb-2">Deals &amp; Combos</h4>
                    <p class="text-gray-600 text-sm leading-relaxed">Use deals and combos on eligible plans to sell a bundle at a set price while tracking stock for its individual items.</p>
                </div>

                <!-- Khata -->
                <div class="bg-white border border-gray-200 p-8 fade-in-up">
                    <div class="w-10 h-10 rounded bg-[#0F6171]/10 flex items-center justify-center mb-5">
                        <svg class="w-5 h-5 text-[#0A4D5C]" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"/></svg>
                    </div>
                    <h4 class="text-lg font-bold text-[#052730] mb-2">Customer Khata Ledger</h4>
                    <p class="text-gray-600 text-sm leading-relaxed">On eligible plans, track credit sales (udhaar), collections (wasooli) and the remaining balance for each customer.</p>
                </div>

                <!-- Day-close / shifts -->
                <div class="bg-white border border-gray-200 p-8 fade-in-up" style="transition-delay: 50ms;">
                    <div class="w-10 h-10 rounded bg-[#0F6171]/10 flex items-center justify-center mb-5">
                        <svg class="w-5 h-5 text-[#0A4D5C]" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                    </div>
                    <h4 class="text-lg font-bold text-[#052730] mb-2">Z-Reports, Shifts &amp; Terminals</h4>
                    <p class="text-gray-600 text-sm leading-relaxed">Check your package’s counter allowance and day-close features. Reconcile shift totals against cash, card and credit sales before closing the day.</p>
                </div>

                <!-- Fiscal Device local mode -->
                <div class="bg-white border border-gray-200 p-8 fade-in-up" style="transition-delay: 100ms;">
                    <div class="w-10 h-10 rounded bg-[#0F6171]/10 flex items-center justify-center mb-5">
                        <svg class="w-5 h-5 text-[#0A4D5C]" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                    </div>
                    <h4 class="text-lg font-bold text-[#052730] mb-2">Fiscal Device Local Mode</h4>
                    <p class="text-gray-600 text-sm leading-relaxed">If your POS ID uses local IMS reporting, the Windows Desktop Agent connects TaxNest to the IMS service on your counter PC. Confirm the setup with support before going live.</p>
                </div>

                <!-- Delivery riders -->
                <div class="bg-white border border-gray-200 p-8 fade-in-up">
                    <div class="w-10 h-10 rounded bg-[#0F6171]/10 flex items-center justify-center mb-5">
                        <svg class="w-5 h-5 text-[#0A4D5C]" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16V6a1 1 0 00-1-1H4a1 1 0 00-1 1v10a1 1 0 001 1h1m8-1a1 1 0 01-1 1H9m4-1V8a1 1 0 011-1h2.586a1 1 0 01.707.293l3.414 3.414a1 1 0 01.293.707V16a1 1 0 01-1 1h-1m-6-1a2 2 0 104 0m-4 0a2 2 0 114 0m6 0a2 2 0 104 0 2 2 0 00-4 0z"/></svg>
                    </div>
                    <h4 class="text-lg font-bold text-[#052730] mb-2">Delivery Riders</h4>
                    <p class="text-gray-600 text-sm leading-relaxed">Assign home-delivery bills to riders, track what's out for delivery, and settle each rider's cash at day end so nothing goes missing between the shop and the doorstep.</p>
                </div>

                <!-- Receipt themes -->
                <div class="bg-white border border-gray-200 p-8 fade-in-up" style="transition-delay: 50ms;">
                    <div class="w-10 h-10 rounded bg-[#0F6171]/10 flex items-center justify-center mb-5">
                        <svg class="w-5 h-5 text-[#0A4D5C]" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21a4 4 0 01-4-4V5a2 2 0 012-2h4a2 2 0 012 2v12a4 4 0 01-4 4zm0 0h12a2 2 0 002-2v-4a2 2 0 00-2-2h-2.343M11 7.343l1.657-1.657a2 2 0 012.828 0l2.829 2.829a2 2 0 010 2.828l-8.486 8.485M7 17h.01"/></svg>
                    </div>
                    <h4 class="text-lg font-bold text-[#052730] mb-2">Receipt Themes</h4>
                    <p class="text-gray-600 text-sm leading-relaxed">Choose a receipt layout for your 80mm or 58mm thermal printer. Test paper width, alignment and the fiscal details on an accepted receipt.</p>
                </div>

                <!-- Urdu -->
                <div class="bg-white border border-gray-200 p-8 fade-in-up" style="transition-delay: 100ms;">
                    <div class="w-10 h-10 rounded bg-[#0F6171]/10 flex items-center justify-center mb-5">
                        <svg class="w-5 h-5 text-[#0A4D5C]" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 5h12M9 3v2m1.048 9.5A18.022 18.022 0 016.412 9m6.088 9h7M11 21l5-10 5 10M12.751 5C11.783 10.77 8.07 15.61 3 18.129"/></svg>
                    </div>
                    <h4 class="text-lg font-bold text-[#052730] mb-2">Urdu &amp; Roman Urdu</h4>
                    <p class="text-gray-600 text-sm leading-relaxed">Switch the whole panel to Urdu or Roman Urdu so every cashier is comfortable from day one — and print customer invoices with proper Urdu text where needed.</p>
                </div>

                <!-- Restaurant module -->
                <div class="bg-white border border-gray-200 p-8 fade-in-up">
                    <div class="w-10 h-10 rounded bg-[#0F6171]/10 flex items-center justify-center mb-5">
                        <svg class="w-5 h-5 text-[#0A4D5C]" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 3h18v4H3V3zm2 8h14m-9 4h4m-7 4h10a2 2 0 002-2v-6H5v6a2 2 0 002 2z"/></svg>
                    </div>
                    <h4 class="text-lg font-bold text-[#052730] mb-2">Restaurant Orders &amp; Kitchen</h4>
                    <p class="text-gray-600 text-sm leading-relaxed">Print kitchen order tickets for held orders on eligible packages. For table service or QR menus, review <a href="/pos" class="font-semibold text-[#0A4D5C] underline">PRA POS for restaurants</a> and confirm your reporting requirements with support.</p>
                </div>

                <!-- Inventory -->
                <div class="bg-white border border-gray-200 p-8 fade-in-up" style="transition-delay: 50ms;">
                    <div class="w-10 h-10 rounded bg-[#0F6171]/10 flex items-center justify-center mb-5">
                        <svg class="w-5 h-5 text-[#0A4D5C]" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/></svg>
                    </div>
                    <h4 class="text-lg font-bold text-[#052730] mb-2">Inventory &amp; Stock</h4>
                    <p class="text-gray-600 text-sm leading-relaxed">Every sale deducts stock automatically. Record purchases and suppliers, adjust counts, set minimum levels for low-stock alerts, and see stock movements and profit per product.</p>
                </div>

                <!-- Excel import/export -->
                <div class="bg-white border border-gray-200 p-8 fade-in-up" style="transition-delay: 100ms;">
                    <div class="w-10 h-10 rounded bg-[#0F6171]/10 flex items-center justify-center mb-5">
                        <svg class="w-5 h-5 text-[#0A4D5C]" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                    </div>
                    <h4 class="text-lg font-bold text-[#052730] mb-2">Product Excel Import / Export</h4>
                    <p class="text-gray-600 text-sm leading-relaxed">Check that Excel import and export are included in your package. Review barcodes, prices and tax rates on a small batch before importing your catalogue.</p>
                </div>

                <!-- Offline billing -->
                <div class="bg-white border border-gray-200 p-8 fade-in-up">
                    <div class="w-10 h-10 rounded bg-[#0F6171]/10 flex items-center justify-center mb-5">
                        <svg class="w-5 h-5 text-[#0A4D5C]" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                    </div>
                    <h4 class="text-lg font-bold text-[#052730] mb-2">Offline Billing</h4>
                    <p class="text-gray-600 text-sm leading-relaxed">On eligible packages, save sales offline at a prepared counter. When the connection returns, sync pending bills and check the submission status of each sale before retrying.</p>
                </div>

                <!-- Analytics -->
                <div class="bg-white border border-gray-200 p-8 fade-in-up" style="transition-delay: 50ms;">
                    <div class="w-10 h-10 rounded bg-[#0F6171]/10 flex items-center justify-center mb-5">
                        <svg class="w-5 h-5 text-[#0A4D5C]" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 8v8m-4-5v5m-4-2v2m-2 4h12a2 2 0 002-2V5a2 2 0 00-2-2H6a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg>
                    </div>
                    <h4 class="text-lg font-bold text-[#052730] mb-2">Reports &amp; Analytics</h4>
                    <p class="text-gray-600 text-sm leading-relaxed">Check the sales reports and analytics rows separately when choosing a plan. Use the reports available to your shop to review sales and tax totals.</p>
                </div>

                <!-- Mobile app -->
                <div class="bg-white border border-gray-200 p-8 fade-in-up" style="transition-delay: 100ms;">
                    <div class="w-10 h-10 rounded bg-[#0F6171]/10 flex items-center justify-center mb-5">
                        <svg class="w-5 h-5 text-[#0A4D5C]" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 18h.01M8 21h8a2 2 0 002-2V5a2 2 0 00-2-2H8a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg>
                    </div>
                    <h4 class="text-lg font-bold text-[#052730] mb-2">Android Mobile App</h4>
                    <p class="text-gray-600 text-sm leading-relaxed">See <a href="/download" class="font-semibold text-[#0A4D5C] underline">TaxNest downloads</a> for the FBR POS Android app. Confirm device and printer support before using a phone as your till.</p>
                </div>
            </div>
        </div>
    </section>

    <!-- Real product screenshots -->
    <section class="py-24 bg-white border-t border-gray-200">
        <div class="max-w-[1200px] mx-auto px-4 sm:px-6 lg:px-8">
            <div class="mb-16 max-w-3xl fade-in-up">
                <span class="text-xs font-bold tracking-widest uppercase text-[#0A4D5C]">Straight from the terminal</span>
                <h2 class="text-4xl font-serif text-[#052730] mt-3 mb-6">This is the actual software, <span class="text-[#B8951F]">not a mock-up.</span></h2>
                <p class="text-xl text-gray-600 leading-relaxed">
                    The product catalog your manager maintains, the stock page they check every morning, and the analytics your accountant signs off — captured from the running product.
                </p>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-8">
                <div class="lg:col-span-2 fade-in-up">
                    <div class="bg-[#FDFBF7] border border-gray-200 p-3 sm:p-4">
                        <img src="{{ asset('images/screenshots/fbr-reports.jpg') }}?v=1" alt="FBR POS sales reports and analytics dashboard — revenue, tax, FBR submitted counts and profit estimate" loading="lazy" class="w-full h-auto border border-gray-300 shadow-sm">
                    </div>
                    <div class="flex items-baseline justify-between mt-3 px-1">
                        <div class="text-sm font-bold text-[#052730]">Reports &amp; Analytics</div>
                        <div class="text-xs text-gray-500">Revenue, tax, FBR submission counts and profit margin in one view.</div>
                    </div>
                </div>

                <div class="fade-in-up" style="transition-delay: 100ms;">
                    <div class="bg-[#FDFBF7] border border-gray-200 p-3 sm:p-4">
                        <img src="{{ asset('images/screenshots/fbr-products.jpg') }}?v=1" alt="FBR POS products page with tax configuration per product and bulk Excel import" loading="lazy" class="w-full h-auto border border-gray-300 shadow-sm">
                    </div>
                    <div class="flex items-baseline justify-between mt-3 px-1 gap-4">
                        <div class="text-sm font-bold text-[#052730] whitespace-nowrap">Products &amp; Excel Import</div>
                        <div class="text-xs text-gray-500 text-right">Check product tax rates and review Excel import options for your plan.</div>
                    </div>
                </div>

                <div class="fade-in-up" style="transition-delay: 200ms;">
                    <div class="bg-[#FDFBF7] border border-gray-200 p-3 sm:p-4">
                        <img src="{{ asset('images/screenshots/fbr-stock.jpg') }}?v=1" alt="Stock and purchase page with low-stock alerts, supplier entry and stock list" loading="lazy" class="w-full h-auto border border-gray-300 shadow-sm">
                    </div>
                    <div class="flex items-baseline justify-between mt-3 px-1 gap-4">
                        <div class="text-sm font-bold text-[#052730] whitespace-nowrap">Stock &amp; Purchase</div>
                        <div class="text-xs text-gray-500 text-right">Low-stock alerts, suppliers and purchase entry beside the counter.</div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <x-website-clients product="fbrpos" />

    <!-- Testimonial -->
    <section class="py-24 bg-[#052730] border-y border-[#0A4D5C]">
        <div class="max-w-[1000px] mx-auto px-4 sm:px-6 lg:px-8 text-center fade-in-up">
            <svg class="w-12 h-12 text-[#E7BF3B] mx-auto mb-8 opacity-80" fill="currentColor" viewBox="0 0 24 24"><path d="M14.017 21v-7.391c0-5.704 3.731-9.57 8.983-10.609l.995 2.151c-2.432.917-3.995 3.638-3.995 5.849h4v10h-9.983zm-14.017 0v-7.391c0-5.704 3.748-9.57 9-10.609l.996 2.151c-2.433.917-3.996 3.638-3.996 5.849h3.983v10h-9.983z"/></svg>
            <p class="text-2xl md:text-3xl font-serif text-white leading-relaxed mb-8">
                "We used to dread evening reconciliation. Now, the shift closes, the cash matches the FBR portal, and we go home. It's built like a tank and never slows down the counter."
            </p>
            <div>
                <div class="font-bold text-white tracking-wide">Tariq Mehmood</div>
                <div class="text-white/60 text-sm mt-1">Chief Accountant, Al-Madina Electronics, Lahore</div>
            </div>
        </div>
    </section>

    <!-- FAQ -->
    <section class="py-24 bg-[#FDFBF7] border-b border-gray-200">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="text-center mb-16 fade-in-up">
                <h2 class="text-3xl font-serif text-[#052730]">FBR POS questions for retailers</h2>
            </div>
            <div class="space-y-4" x-data="{ open: null }">
                <div class="bg-white border border-gray-200 fade-in-up">
                    <button type="button" @click="open = (open === 1 ? null : 1)" :aria-expanded="open === 1" aria-controls="fbr-pos-faq-answer-1" class="tn-public-control w-full flex items-center justify-between p-6 text-left hover:bg-gray-50 transition-colors">
                        <span class="font-bold text-[#052730]">How do I know FBR accepted a retail sale?</span>
                        <span aria-hidden="true" class="tn-disclosure-indicator text-xl font-light" x-text="open === 1 ? '−' : '+'"></span>
                    </button>
                    <div id="fbr-pos-faq-answer-1" x-show="open === 1" x-collapse class="px-6 pb-6 text-gray-600 leading-relaxed text-sm">Open the original sale and check its saved FBR response and fiscal invoice number. For local IMS, check central confirmation separately from local acceptance. If the sale is queued or timed out, verify its status before retrying. If FBR rejected it, check the error and correct the affected details. See the <a href="/product-guide#fbr" class="font-semibold text-[#0A4D5C] underline">retail sales guide</a>.</div>
                </div>
                <div class="bg-white border border-gray-200 fade-in-up" style="transition-delay: 50ms;">
                    <button type="button" @click="open = (open === 2 ? null : 2)" :aria-expanded="open === 2" aria-controls="fbr-pos-faq-answer-2" class="tn-public-control w-full flex items-center justify-between p-6 text-left hover:bg-gray-50 transition-colors">
                        <span class="font-bold text-[#052730]">Can I run the whole sale from the keyboard?</span>
                        <span aria-hidden="true" class="tn-disclosure-indicator text-xl font-light" x-text="open === 2 ? '−' : '+'"></span>
                    </button>
                    <div id="fbr-pos-faq-answer-2" x-show="open === 2" x-collapse class="px-6 pb-6 text-gray-600 leading-relaxed text-sm">Yes. Scan or type the item, change the quantity and record payment using the keyboard. Test your barcode scanner and printer with the till before your first shift.</div>
                </div>
                <div class="bg-white border border-gray-200 fade-in-up" style="transition-delay: 100ms;">
                    <button type="button" @click="open = (open === 3 ? null : 3)" :aria-expanded="open === 3" aria-controls="fbr-pos-faq-answer-3" class="tn-public-control w-full flex items-center justify-between p-6 text-left hover:bg-gray-50 transition-colors">
                        <span class="font-bold text-[#052730]">Do I need to install anything at the counter?</span>
                        <span aria-hidden="true" class="tn-disclosure-indicator text-xl font-light" x-text="open === 3 ? '−' : '+'"></span>
                    </button>
                    <div id="fbr-pos-faq-answer-3" x-show="open === 3" x-collapse class="px-6 pb-6 text-gray-600 leading-relaxed text-sm">The sales screen runs in a browser. Local IMS reporting also needs the Windows Desktop Agent and the local IMS service on your counter PC. For silent printing, <a href="/contact" class="font-semibold text-[#0A4D5C] underline">ask TaxNest support</a> to confirm the installer and printer settings for your till.</div>
                </div>
                <div class="bg-white border border-gray-200 fade-in-up" style="transition-delay: 150ms;">
                    <button type="button" @click="open = (open === 4 ? null : 4)" :aria-expanded="open === 4" aria-controls="fbr-pos-faq-answer-4" class="tn-public-control w-full flex items-center justify-between p-6 text-left hover:bg-gray-50 transition-colors">
                        <span class="font-bold text-[#052730]">Does signing up start live FBR reporting?</span>
                        <span aria-hidden="true" class="tn-disclosure-indicator text-xl font-light" x-text="open === 4 ? '−' : '+'"></span>
                    </button>
                    <div id="fbr-pos-faq-answer-4" x-show="open === 4" x-collapse class="px-6 pb-6 text-gray-600 leading-relaxed text-sm">Signing up alone does not start live FBR reporting. Choose a package and billing period, register your business and confirm account approval. Before reporting live sales, verify your POS ID, reporting setup and permissions with support.</div>
                </div>
            </div>
        </div>
    </section>

    <!-- Final CTA -->
    <section class="bg-[#052730] py-24 relative overflow-hidden">
        <div class="absolute inset-0 bg-[url('data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSI0IiBoZWlnaHQ9IjQiPjxyZWN0IHdpZHRoPSI0IiBoZWlnaHQ9IjQiIGZpbGw9IiNmZmZmZmYiIGZpbGwtb3BhY2l0eT0iMC4wNSIvPjwvc3ZnPg==')]"></div>
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 text-center relative z-10 fade-in-up">
            <h2 class="text-4xl lg:text-5xl font-serif text-white mb-6">Choose a package for your shop</h2>
            <p class="text-xl text-white/70 mb-10 font-light max-w-2xl mx-auto">
                Eligible new accounts get a 72-hour trial of the selected package. Feature limits and fiscal permissions still apply. A paid term starts after full payment is verified.
            </p>
            <div class="flex flex-col sm:flex-row justify-center gap-4">
                <a href="/fbr-pos/register" class="btn-solid btn-gold px-8 py-4 text-base">
                    Create an FBR POS account
                </a>
            </div>
        </div>
    </section>

    <!-- Footer -->
    @include('partials.product-guide-link', ['productGuideKey' => 'fbr'])
    <x-site-footer login-url="/fbr-pos/login" login-label="FBR POS Log In" />

    <x-whatsapp-support />

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const observer = new IntersectionObserver((entries) => {
                entries.forEach(entry => {
                    if (entry.isIntersecting) {
                        entry.target.classList.add('is-visible');
                    }
                });
            }, {
                threshold: 0.1,
                rootMargin: '0px 0px -50px 0px'
            });

            document.querySelectorAll('.fade-in-up').forEach((el) => {
                observer.observe(el);
            });
        });
    </script>
</body>
</html>