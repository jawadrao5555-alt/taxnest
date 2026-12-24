<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#052730">
    <link rel="icon" type="image/svg+xml" href="/images/brand/taxnest-mark.svg">
    <link rel="icon" type="image/x-icon" href="/favicon.ico">
    <title>PRA POS Software for Restaurants &amp; Punjab Businesses | TaxNest</title>
    <meta name="description" content="PRA POS software for Punjab restaurants and service businesses. Manage counter billing, kitchen orders, stock, sales reports and fiscal sync.">
    @include('partials.meta-og', [
        'ogTitle'       => 'PRA POS Software for Restaurants & Punjab Businesses | TaxNest',
        'ogDescription' => 'PRA POS software for Punjab restaurants and service businesses with counter billing, kitchen orders, inventory and fiscal reporting.',
        'ogUrl'         => 'https://taxnest.pk/pos',
    ])
    <link rel="canonical" href="https://taxnest.pk/pos">
    {{-- Fonts: non-blocking loader — never link a font stylesheet directly (see partials/font-css). --}}
    @include('partials.font-css', ['fontFamilies' => 'playfair-display:400,600,700,900|inter:400,500,600,700,800|jetbrains-mono:400,700'])
    @include('partials.fast-first-paint')
    <style>
        :root {
            --teal-dark: #052730;
            --teal-main: #0A4D5C;
            --teal-light: #1B7C8C;
            --gold: #E7BF3B;
            --paper: #FDFBF7;
            --ink: #1F2937;
        }
        body { 
            font-family: 'Inter', system-ui, -apple-system, sans-serif; 
            background-color: var(--paper);
            color: var(--ink);
            -webkit-font-smoothing: antialiased;
        }
        h1, h2, h3, h4, .font-serif {
            font-family: 'Playfair Display', serif;
        }
        .font-mono { font-family: 'JetBrains Mono', monospace; }
        
        [x-cloak] { display: none !important; }

        .btn-solid {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0.75rem 1.5rem;
            font-weight: 600;
            font-size: 0.875rem;
            border-radius: 0;
            transition: all 0.2s ease;
        }

        /* Nav Transition */
        .nav-scrolled {
            background-color: rgba(5, 39, 48, 0.85);
            backdrop-filter: blur(8px);
            border-bottom: 1px solid rgba(255,255,255,0.05);
        }
        .nav-transparent {
            background-color: transparent;
            border-bottom: 1px solid transparent;
        }
        
        .thermal-receipt {
            background: #fff;
            box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.3), 0 10px 10px -5px rgba(0, 0, 0, 0.1);
            position: relative;
        }
        .thermal-receipt::before {
            content: "";
            position: absolute;
            top: -5px;
            left: 0;
            right: 0;
            height: 10px;
            background: linear-gradient(-45deg, transparent 5px, #fff 0), linear-gradient(45deg, transparent 5px, #fff 0);
            background-repeat: repeat-x;
            background-size: 10px 10px;
            background-position: left top;
        }
        .thermal-receipt::after {
            content: "";
            position: absolute;
            bottom: -5px;
            left: 0;
            right: 0;
            height: 10px;
            background: linear-gradient(-45deg, transparent 5px, #fff 0), linear-gradient(45deg, transparent 5px, #fff 0);
            background-repeat: repeat-x;
            background-size: 10px 10px;
            background-position: left bottom;
            transform: rotate(180deg);
        }
    </style>

    <!-- Structured Data -->
    <script type="application/ld+json">
    {
        "@@context": "https://schema.org",
        "@@type": "SoftwareApplication",
        "@@id": "https://taxnest.pk/pos#software",
        "name": "TaxNest PRA POS",
        "applicationCategory": "BusinessApplication",
        "operatingSystem": "Web",
        "description": "TaxNest PRA POS supports counter billing, restaurant orders and PRA reporting for Punjab businesses. Offline billing requires a configured Desktop Agent.",
        "url": "https://taxnest.pk/pos",
        "publisher": {
            "@@type": "Organization",
            "@@id": "https://taxnest.pk/#organization",
            "name": "TaxNest",
            "url": "https://taxnest.pk/"
        }
    }
    </script>
    @php
        $praFaqs = [
            [
                'question' => 'How does the PRA connection actually work?',
                'answer' => 'Cloud mode sends bills to PRA through TaxNest. In fiscal-device mode, the Desktop Agent connects your counter PC to the local fiscal service. Check which mode is configured for your counter and review the saved reporting status for each bill.',
            ],
            [
                'question' => 'Does it work for restaurants?',
                'answer' => 'Yes. Check that Restaurant / Kitchen is available on your plan and enabled for your business. A kitchen order ticket (KOT) tells the kitchen what to prepare. The customer receipt records the sale. Test both printouts on the printers you plan to use.',
            ],
            [
                'question' => 'What if my internet goes down mid-day?',
                'answer' => 'To take eligible cash sales offline, you need an enrolled counter, valid offline access and a configured Desktop Agent. Keep the counter, host PC and any LAN equipment or printers powered on. In a demo, test a sample receipt and a kitchen order ticket (KOT) separately with the internet disconnected. A local printout does not confirm PRA acceptance. After reconnecting, check the sync queue, saved bill and PRA status before retrying.',
            ],
            [
                'question' => 'What do the plans include?',
                'answer' => 'Check the comparison table for Restaurant / Kitchen, Attendance, QR Menu and WhatsApp. Check your selected plan for Rider Live Tracking and Caller ID before adding either to your quote. Extra branches are priced separately. Your business category and settings also determine which screens appear.',
            ],
            [
                'question' => 'Is there a mobile app? Does it work in Urdu?',
                'answer' => 'Yes. The POS supports Urdu, Roman Urdu and English. See Downloads for the available Android apps for your team.',
            ],
        ];
        $praFaqSchema = [
            '@context' => 'https://schema.org',
            '@type' => 'FAQPage',
            'mainEntity' => array_map(static fn (array $faq): array => [
                '@type' => 'Question',
                'name' => $faq['question'],
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => $faq['answer']],
            ], $praFaqs),
        ];
    @endphp
    <script type="application/ld+json">@json($praFaqSchema)</script>
    {{-- Urdu-script font (Task 1287) — inert unless the app locale is ever 'ur'. --}}
    @include('partials.urdu-font')
    <link rel="stylesheet" href="{{ asset('css/public-controls.css') }}?v={{ @filemtime(public_path('css/public-controls.css')) }}">
</head>
<body x-data="{ scrolled: false, mobileMenuOpen: false }" @scroll.window="scrolled = (window.pageYOffset > 20)">
    <div id="tn-boot" aria-hidden="true"><span>Nest<b>POS</b></span></div>

    <!-- Navigation -->
    <nav :class="(scrolled || mobileMenuOpen) ? 'nav-scrolled' : 'nav-transparent'" class="fixed top-0 w-full z-50 transition-all duration-300">
        <div class="max-w-[1200px] mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex items-center justify-between h-20">
                <a href="/" class="flex items-center space-x-2 group flex-shrink-0">
                    <img src="{{ asset('images/brand/taxnest-logo-white.svg') }}" alt="TaxNest" class="h-6 w-auto">
                    <div class="h-4 w-px mx-2 bg-white/30"></div>
                    <div>
                        <span class="text-lg font-serif font-bold tracking-tight block leading-none text-white">TaxNest PRA POS</span>
                        <span class="text-[10px] font-semibold uppercase tracking-widest text-white/70 block leading-none mt-1">PRA POS</span>
                    </div>
                </a>
                
                <div class="hidden md:flex items-center space-x-8">
                    <a href="#features" class="text-sm font-medium text-gray-200 hover:text-white transition-colors">Features</a>
                    <a href="#editions" class="text-sm font-medium text-gray-200 hover:text-white transition-colors">Editions & Pricing</a>
                    <a href="/tutorials" class="text-sm font-medium text-gray-200 hover:text-white transition-colors">Tutorials</a>
                </div>
                
                <div class="flex items-center space-x-4">
                    <a href="/pos/login" class="hidden sm:inline text-sm font-medium text-gray-200 hover:text-white transition-colors">Log In</a>
                    <a href="/pos/register" class="btn-solid bg-white text-[#052730] hover:bg-gray-100">Sign up</a>
                    <button @click="mobileMenuOpen = !mobileMenuOpen" class="md:hidden p-2 -mr-2" aria-label="Menu">
                        <svg x-show="!mobileMenuOpen" class="w-6 h-6 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/></svg>
                        <svg x-show="mobileMenuOpen" x-cloak class="w-6 h-6 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>
            </div>
            
            <div x-show="mobileMenuOpen" x-cloak @click.away="mobileMenuOpen = false" class="md:hidden border-t border-white/10 py-4 space-y-1 bg-[#052730]">
                <a href="#features" @click="mobileMenuOpen = false" class="block px-4 py-2.5 text-sm font-medium text-gray-200 hover:bg-white/5">Features</a>
                <a href="#editions" @click="mobileMenuOpen = false" class="block px-4 py-2.5 text-sm font-medium text-gray-200 hover:bg-white/5">Editions & Pricing</a>
                <a href="/tutorials" class="block px-4 py-2.5 text-sm font-medium text-gray-200 hover:bg-white/5">Tutorials</a>
                <a href="/pos/login" class="block px-4 py-2.5 text-sm font-medium text-gray-200 hover:bg-white/5">Log In</a>
            </div>
        </div>
    </nav>

    <!-- Hero Section -->
    <section class="relative bg-[#052730] pt-32 pb-20 lg:pt-48 lg:pb-32 overflow-hidden border-b border-[#0A4D5C]">
        <div class="max-w-[1200px] mx-auto px-4 sm:px-6 lg:px-8 relative z-10">
            <div class="flex flex-col lg:flex-row gap-12 lg:gap-24 items-start">
                
                <div class="w-full lg:w-6/12 pt-8 lg:pt-16">
                    <div class="inline-block border-l-2 border-purple-700 pl-3 text-purple-400 font-mono text-xs uppercase tracking-widest mb-8">
                        PRA Integrated POS
                    </div>
                    
                    <h1 class="text-5xl sm:text-6xl lg:text-7xl font-serif text-white leading-tight mb-8">
                        PRA POS for Punjab businesses.
                    </h1>
                    <p class="text-lg lg:text-xl text-gray-300 leading-relaxed mb-12 font-light max-w-lg">
                        Bill customers from the keyboard, manage restaurant orders and check the PRA reporting status of each sale.
                    </p>
                    
                    <div class="flex flex-col sm:flex-row items-start gap-6">
                        <a href="/pos/register" class="btn-solid bg-[#E7BF3B] text-[#062A33] hover:bg-[#F2D06B] px-8 py-4 text-base">
                            Sign up for PRA POS
                        </a>
                        <div class="flex items-center h-full pt-4 sm:pt-0">
                            <span class="font-mono text-xs text-white/50">No credit card required.</span>
                        </div>
                    </div>
                </div>

                <div class="w-full lg:w-5/12 relative mt-8 lg:mt-0 lg:ml-auto">
                    <!-- HTML Receipt Artifact -->
                    <div class="thermal-receipt text-gray-800 font-mono text-sm p-8 max-w-sm mx-auto transform rotate-2">
                        <div class="text-center mb-6 border-b-2 border-dashed border-gray-300 pb-6">
                            <h3 class="font-bold text-xl uppercase mb-1">Bismillah Restaurant</h3>
                            <p class="text-xs">Main Bazar, Model Town, Lahore</p>
                            <p class="text-xs">NTN: 4123456-7</p>
                            <p class="text-xs">PNTN: P4123456-7</p>
                        </div>
                        <div class="flex justify-between text-xs mb-4 text-gray-600">
                            <span>Date: {{ date('d/m/Y') }}</span>
                            <span>Time: 19:42</span>
                        </div>
                        <div class="flex justify-between text-xs mb-2 font-bold border-b border-gray-300 pb-2">
                            <span>Item</span>
                            <span>Amount</span>
                        </div>
                        <div class="space-y-2 text-xs mb-4">
                            <div class="flex justify-between">
                                <span>Chicken Soup</span>
                                <span>165</span>
                            </div>
                            <div class="flex justify-between">
                                <span>Chicken Biryani</span>
                                <span>320</span>
                            </div>
                            <div class="flex justify-between">
                                <span>Chicken Karahi</span>
                                <span>550</span>
                            </div>
                            <div class="flex justify-between">
                                <span>Family Rice Platter</span>
                                <span>480</span>
                            </div>
                        </div>
                        <div class="border-t border-gray-300 pt-2 space-y-1 text-xs text-gray-600">
                            <div class="flex justify-between">
                                <span>Subtotal</span>
                                <span>1515</span>
                            </div>
                            <div class="flex justify-between">
                                <span>PRA Tax (16%)</span>
                                <span>242</span>
                            </div>
                        </div>
                        <div class="border-t-2 border-gray-800 mt-2 pt-2 mb-6">
                            <div class="flex justify-between font-bold text-base">
                                <span>Total</span>
                                <span>Rs 1757</span>
                            </div>
                        </div>
                        <div class="text-center text-xs space-y-3">
                            <div class="inline-block border border-gray-800 px-3 py-1 text-gray-800 font-bold tracking-widest uppercase">
                                Sample PRA receipt
                            </div>
                            <p class="text-gray-500">Invoice: 1004593</p>
                            <p class="text-gray-500">Thank you for shopping!</p>
                        </div>
                    </div>
                </div>
                
            </div>
        </div>
    </section>

    <!-- Stat Band -->
    <section class="border-b border-[#0A4D5C] bg-[#07333E] py-12">
        <div class="max-w-[1200px] mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex flex-col md:flex-row justify-between items-center text-center md:text-left gap-8">
                <div class="font-serif text-3xl lg:text-4xl text-white">Faster checkouts.</div>
                <div class="font-serif text-3xl lg:text-4xl text-[#E7BF3B] italic">Zero compliance headaches.</div>
            </div>
        </div>
    </section>

    <!-- Pricing Section -->
    {{-- Two anchors on purpose: this page's own nav has always linked
         "#editions", while the main landing's "View Pricing" button (and the
         other two product landings) use "#pricing". Both must land here. --}}
    <span id="pricing" style="display:block;"></span>
    <section id="editions" class="py-24 bg-[#FDFBF7]">
        <div class="max-w-[1200px] mx-auto px-4 sm:px-6 lg:px-8">
            <div class="text-center max-w-2xl mx-auto mb-16">
                <h2 class="text-4xl font-serif text-[#052730] mb-6">Simple pricing.</h2>
                <p class="text-gray-600 font-light text-lg">Compare counter features, account limits and available billing periods for your shop.</p>
            </div>

            {{-- Task 1483 — the comparison table IS the package block now: the
                 card stack that used to sit here said everything twice and could
                 not be bought from. Every column heads with its own price and a
                 button that starts signup on that exact package. Generated by
                 PosPlanComparisonService from the same pricing_plans columns the
                 gates read, so a price on screen and a gate can never disagree. --}}
            <x-pos-plan-comparison :plans="$plans ?? null" surface="landing" />

            {{-- Package-included features stay in the generated comparison
                 table. Only the three genuinely optional paid features live
                 in this separately priced add-on strip. --}}
            <x-pos-addon-strip />
            <x-pos-federal-addon-options />

            <section class="mt-6 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-white p-5">
                <div>
                    <h3 class="text-lg font-bold text-gray-900">{{ __('pos.eb_more_title') }}</h3>
                    <p class="mt-1 text-sm text-gray-600">{{ __('pos.eb_price_line', ['price' => number_format(\App\Services\BranchAddonService::PRICE_PER_YEAR)]) }}</p>
                </div>
                <a href="{{ route('pos.billing') }}#extra-branches" class="text-sm font-semibold text-teal-700 underline">{{ __('pos.eb_buy_cta') }}</a>
            </section>

            <div class="mt-16 text-center">
                <a href="/pos/register" class="btn-solid bg-[#052730] text-white hover:bg-[#0A4D5C] px-8 py-4 text-base">
                    Sign up for PRA POS
                </a>
                <p class="mt-4 text-xs font-medium text-gray-500 font-mono">Eligible new accounts receive a 72-hour trial.</p>
                <p class="mt-4 text-sm text-gray-700">Planning another branch? <a href="/contact" class="font-medium text-teal-800 underline">Ask about setup and pricing</a> before signing up.</p>
            </div>
        </div>
    </section>

    <!-- Editorial Features -->
    <section id="features" class="py-24 bg-[#FDFBF7]">
        <div class="max-w-[1200px] mx-auto px-4 sm:px-6 lg:px-8">
            <div class="max-w-3xl mb-20">
                <h2 class="text-4xl sm:text-5xl font-serif text-[#052730] mb-6">Restaurant billing and PRA reporting in Punjab</h2>
                <p class="text-xl text-gray-600 font-light">Follow an order from the till to the kitchen, then check the receipt and the saved reporting status.</p>
            </div>
            
            <div class="grid grid-cols-1 md:grid-cols-2 gap-x-16 gap-y-20">
                <!-- Feature 1 -->
                <div class="border-t-2 border-[#0A4D5C] pt-6 relative group">
                    <div class="absolute right-0 top-6 text-[#E7BF3B] opacity-20 font-serif text-8xl leading-none transition-transform group-hover:-translate-y-2">1</div>
                    <h3 class="text-2xl font-serif text-[#052730] mb-4 relative z-10">Keyboard billing</h3>
                    <p class="text-gray-600 text-lg leading-relaxed relative z-10">Guided billing walks the cashier from scanning to payment on the Enter key alone. Process entire orders without ever touching a mouse.</p>
                </div>
                
                <!-- Feature 2 -->
                <div class="border-t-2 border-[#0A4D5C] pt-6 relative group">
                    <div class="absolute right-0 top-6 text-[#E7BF3B] opacity-20 font-serif text-8xl leading-none transition-transform group-hover:-translate-y-2">2</div>
                    <h3 class="text-2xl font-serif text-[#052730] mb-4 relative z-10">PRA fiscal integration</h3>
                    <p class="text-gray-600 text-lg leading-relaxed relative z-10">Your reporting setup determines whether bills go through the cloud or a local fiscal device. Check the status of each bill to see whether the Punjab Revenue Authority has accepted it.</p>
                </div>

                <!-- Feature 3 -->
                <div class="border-t-2 border-[#0A4D5C] pt-6 relative group">
                    <div class="absolute right-0 top-6 text-[#E7BF3B] opacity-20 font-serif text-8xl leading-none transition-transform group-hover:-translate-y-2">3</div>
                    <h3 class="text-2xl font-serif text-[#052730] mb-4 relative z-10">Offline billing with the Desktop Agent</h3>
                    <p class="text-gray-600 text-lg leading-relaxed relative z-10">Set up the <a href="/download" class="font-medium text-teal-800 underline">Windows Desktop Agent</a> and confirm counter enrollment and offline access before taking eligible cash sales offline. When the internet returns, review queued bills and check their PRA status before retrying.</p>
                </div>

                <!-- Feature 4 -->
                <div class="border-t-2 border-[#0A4D5C] pt-6 relative group">
                    <div class="absolute right-0 top-6 text-[#E7BF3B] opacity-20 font-serif text-8xl leading-none transition-transform group-hover:-translate-y-2">4</div>
                    <h3 class="text-2xl font-serif text-[#052730] mb-4 relative z-10">Restaurant orders and kitchen tickets</h3>
                    <p class="text-gray-600 text-lg leading-relaxed relative z-10">For a dine-in order at table 4, send a kitchen order ticket (KOT) to the kitchen printer. At payment, print a separate receipt for the customer. Check your <a href="#pricing" class="font-medium text-teal-800 underline">plan features</a> and business settings for table service, kitchen displays and QR menus.</p>
                </div>

                <!-- Feature 5 -->
                <div class="border-t-2 border-[#0A4D5C] pt-6 relative group">
                    <div class="absolute right-0 top-6 text-[#E7BF3B] opacity-20 font-serif text-8xl leading-none transition-transform group-hover:-translate-y-2">5</div>
                    <h3 class="text-2xl font-serif text-[#052730] mb-4 relative z-10">Delivery riders <span class="align-middle ml-2 inline-block px-2 py-0.5 bg-[#0F6171]/10 text-[#0A4D5C] font-mono text-[10px] font-bold uppercase tracking-widest">Check plan</span></h3>
                    <p class="text-gray-600 text-lg leading-relaxed relative z-10">Assign every delivery to a rider, track the cash each rider owes, settle bills the moment they return — and a live pending-bills tile on the dashboard so nothing is forgotten at closing time.</p>
                </div>

                <!-- Feature 6 -->
                <div class="border-t-2 border-[#0A4D5C] pt-6 relative group">
                    <div class="absolute right-0 top-6 text-[#E7BF3B] opacity-20 font-serif text-8xl leading-none transition-transform group-hover:-translate-y-2">6</div>
                    <h3 class="text-2xl font-serif text-[#052730] mb-4 relative z-10">The manager's cockpit</h3>
                    <p class="text-gray-600 text-lg leading-relaxed relative z-10">Staff attendance, cancelled-orders and waste reports, analytics dashboards with PDF export, per-member permissions where included in your plan, and a day-close that can auto-finalize leftover bills — the whole day reconciled in one screen.</p>
                </div>

                <!-- Feature 7 -->
                <div class="border-t-2 border-[#0A4D5C] pt-6 relative group">
                    <div class="absolute right-0 top-6 text-[#E7BF3B] opacity-20 font-serif text-8xl leading-none transition-transform group-hover:-translate-y-2">7</div>
                    <h3 class="text-2xl font-serif text-[#052730] mb-4 relative z-10">Deals &amp; combo pricing <span class="align-middle ml-2 inline-block px-2 py-0.5 bg-[#0F6171]/10 text-[#0A4D5C] font-mono text-[10px] font-bold uppercase tracking-widest">Check plan</span></h3>
                    <p class="text-gray-600 text-lg leading-relaxed relative z-10">Build combo deals once and the price is enforced by the server on every bill — cashiers can't fat-finger a discount. Deal stock draws down from the real products behind it, and recipe-based menu items deduct ingredient stock automatically.</p>
                </div>

                <!-- Feature 8 -->
                <div class="border-t-2 border-[#0A4D5C] pt-6 relative group">
                    <div class="absolute right-0 top-6 text-[#E7BF3B] opacity-20 font-serif text-8xl leading-none transition-transform group-hover:-translate-y-2">8</div>
                    <h3 class="text-2xl font-serif text-[#052730] mb-4 relative z-10">Receipt &amp; KOT themes</h3>
                    <p class="text-gray-600 text-lg leading-relaxed relative z-10">Choose a receipt layout for 80mm or 58mm thermal paper. Check the paper size and printer settings for kitchen tickets separately. During your PRA POS demo, ask to print both a receipt and a KOT on your equipment.</p>
                </div>

                <!-- Feature 9 -->
                <div class="border-t-2 border-[#0A4D5C] pt-6 relative group">
                    <div class="absolute right-0 top-6 text-[#E7BF3B] opacity-20 font-serif text-8xl leading-none transition-transform group-hover:-translate-y-2">9</div>
                    <h3 class="text-2xl font-serif text-[#052730] mb-4 relative z-10">Urdu, Roman Urdu &amp; English</h3>
                    <p class="text-gray-600 text-lg leading-relaxed relative z-10">The whole panel runs in اردو, Roman Urdu or English — each staff member picks their own language. Train a new cashier in the language they actually think in.</p>
                </div>

                <!-- Feature 10 -->
                <div class="border-t-2 border-[#0A4D5C] pt-6 relative group">
                    <div class="absolute right-0 top-6 text-[#E7BF3B] opacity-20 font-serif text-8xl leading-none transition-transform group-hover:-translate-y-2">10</div>
                    <h3 class="text-2xl font-serif text-[#052730] mb-4 relative z-10">Mobile apps</h3>
                    <p class="text-gray-600 text-lg leading-relaxed relative z-10">See the <a href="/download" class="font-medium text-teal-800 underline">Android apps for your team</a>. Check the selected plan and required device permissions for Rider Live Tracking.</p>
                </div>

                <!-- Feature 11 -->
                <div class="border-t-2 border-[#0A4D5C] pt-6 relative group">
                    <div class="absolute right-0 top-6 text-[#E7BF3B] opacity-20 font-serif text-8xl leading-none transition-transform group-hover:-translate-y-2">11</div>
                    <h3 class="text-2xl font-serif text-[#052730] mb-4 relative z-10">Madadgar — AI support</h3>
                    <p class="text-gray-600 text-lg leading-relaxed relative z-10">Get help inside PRA POS, including guidance in Urdu. When reporting a counter or printer issue, include the receipt or kitchen ticket reference.</p>
                </div>

                <!-- Feature 12 -->
                <div class="border-t-2 border-[#0A4D5C] pt-6 relative group">
                    <div class="absolute right-0 top-6 text-[#E7BF3B] opacity-20 font-serif text-8xl leading-none transition-transform group-hover:-translate-y-2">12</div>
                    <h3 class="text-2xl font-serif text-[#052730] mb-4 relative z-10">Counter essentials</h3>
                    <p class="text-gray-600 text-lg leading-relaxed relative z-10">Match receipts and kitchen tickets by order token. Check with the kitchen before resending a ticket if printing was interrupted. The counter also supports customer khata and loyalty points, product Excel import/export for bulk catalogs on eligible plans, an optional caller-ID customer lookup add-on, tax-inclusive menu pricing, and an opening-cash record for a clean day-close.</p>
                </div>
            </div>
        </div>
    </section>

    <x-website-clients :product="['pos', 'standalone']" />

    <!-- Testimonial -->
    <section class="py-24 bg-[#052730] text-white border-y border-[#0A4D5C]">
        <div class="max-w-[1000px] mx-auto px-4 sm:px-6 lg:px-8 text-center">
            <h2 class="text-3xl sm:text-4xl lg:text-5xl font-serif leading-tight mb-10 text-white/90">"At 7 PM, my counter is packed. I cannot afford a system that freezes or requires five clicks per customer. TaxNest PRA POS lets my cashier ring up items as fast as he can scan them. The PRA guys are happy, and my line keeps moving."</h2>
            <div class="text-[#E7BF3B] font-mono text-sm tracking-widest uppercase">
                — M. Tariq, Madina Super Mart, Faisalabad
            </div>
        </div>
    </section>

    <!-- FAQ -->
    <section class="py-24 bg-white border-t border-gray-200">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="text-center mb-16">
                <h2 class="text-4xl font-serif text-[#052730]">Common Questions</h2>
            </div>
            <div class="space-y-2" x-data="{ open: null }">
                @foreach ($praFaqs as $faq)
                    <div class="border-b border-gray-200">
                        <button type="button" @click="open = (open === {{ $loop->iteration }} ? null : {{ $loop->iteration }})" :aria-expanded="open === {{ $loop->iteration }}" aria-controls="pra-faq-answer-{{ $loop->iteration }}" class="tn-public-control w-full flex items-center justify-between py-6 text-left">
                            <span class="font-serif text-lg text-gray-900">{{ $faq['question'] }}</span>
                            <span aria-hidden="true" class="tn-disclosure-indicator font-mono text-xl" x-text="open === {{ $loop->iteration }} ? '-' : '+'">+</span>
                        </button>
                        <div id="pra-faq-answer-{{ $loop->iteration }}" x-show="open === {{ $loop->iteration }}" x-collapse class="pb-6 text-gray-600 leading-relaxed font-light">{{ $faq['answer'] }}</div>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    <!-- Footer -->
    @include('partials.product-guide-link', ['productGuideKey' => 'pra'])
    <x-site-footer login-url="/pos/login" login-label="POS Log In" />

    <x-whatsapp-support />

</body>
</html>
