<x-pos-layout>
<div class="max-w-3xl lg:max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-6">
    <a href="{{ route('pos.customize') }}" class="inline-flex items-center gap-1.5 text-xs font-semibold text-gray-500 dark:text-gray-400 hover:text-purple-600 dark:hover:text-purple-400 transition mb-3">
        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"/></svg>
        {{ __('pos.back_to_customize') }}
    </a>
    <h1 class="text-2xl font-bold text-gray-900 dark:text-white mb-2">{{ __('pos.receipt_display_options') }}</h1>
    @if(session('success'))
    <div class="mb-4 p-3 rounded-lg bg-emerald-50 dark:bg-emerald-900/20 text-emerald-700 dark:text-emerald-400 text-sm border border-emerald-200 dark:border-emerald-800">{{ session('success') }}</div>
    @endif

    @if($errors->any())
    <div class="mb-4 p-3 rounded-lg bg-red-50 dark:bg-red-900/20 text-red-700 dark:text-red-400 text-sm border border-red-200 dark:border-red-800">
        <ul class="list-disc list-inside">
            @foreach($errors->all() as $error)
            <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
    @endif
@if(request('section') === 'delivery')
    <h2 class="text-lg font-bold my-4">Rider and delivery</h2>
    <form action="{{ route('pos.receipt-settings') }}" method="POST" class="space-y-4 mb-6">
        @csrf
        <input type="hidden" name="print_section" value="delivery">
        {{-- Delivery receipt default is shared by every counter in this shop.
             The sale screen still lets a cashier change the choice for one bill. --}}
        <div class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 shadow-md p-5 flex items-center justify-between gap-4">
            <div>
                <h3 class="text-sm font-semibold text-gray-900 dark:text-white">🚚 {{ __('pos.delivery_receipt_default_label') }}</h3>
                <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">{{ __('pos.delivery_receipt_default_hint') }}</p>
            </div>
            <label class="relative inline-flex items-center cursor-pointer shrink-0">
                <input type="hidden" name="rp_delivery_receipt_present" value="1">
                <input type="hidden" name="rp_delivery_receipt_on_assign" value="0">
                <input type="checkbox" name="rp_delivery_receipt_on_assign" value="1" {{ ($company->delivery_receipt_print_on_assign ?? false) ? 'checked' : '' }} class="sr-only peer">
                <div class="w-11 h-6 bg-gray-200 peer-focus:outline-none peer-focus:ring-4 peer-focus:ring-purple-300 dark:peer-focus:ring-purple-800 rounded-full peer dark:bg-gray-600 peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all dark:border-gray-500 peer-checked:bg-purple-600"></div>
            </label>
        </div>
        <button class="rounded-lg bg-purple-700 text-white p-3" type="submit">Save delivery printing</button>
    </form>
        @include('pos.partials.rider-bill-preview-settings', ['company' => $company])
    <a class="block mt-5 underline" href="{{ route('pos.receipt-settings') }}">Receipt and KOT designs</a>
@else
    @include('pos.partials.receipt-studio-style')
    @php
        $rp = $company->posReceiptPrefs('pra');
        $lp = $company->posReceiptPrefs('local');
        $ps = $company->posReceiptStyle();
    @endphp
    <form method="POST" action="{{ route('pos.receipt-settings') }}" id="rcptSettingsForm"
          x-data="{tab:'pra', theme:'{{ \App\Support\PosReceiptThemes::resolve($ps) }}'}">
        @csrf
        <input type="hidden" name="print_section" value="designer">
        @include('pos.partials.receipt-design-options')
        <details class="rd-more" data-receipt-advanced>
            <summary>{{ __('pos.receipt_advanced_settings') }}</summary>
            <details data-for-kind="receipt" data-type-panel>
                <summary>Font, item spacing and receipt theme</summary>
        @php $typography = \App\Support\PosReceiptTypography::from($company->invoice_display_prefs['pos_style'] ?? []); @endphp
        <section class="p-5 rounded-xl border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 space-y-3">
            <input type="hidden" name="rp_typography_present" value="1">
            <label class="block text-sm font-semibold">{{ __('pos.receipt_font_family') }}
                <select name="rp_font_family" class="w-full rounded-lg dark:bg-gray-800 dark:text-white">
                    @foreach(['legacy' => __('pos.receipt_text_current'), 'sans' => 'Arial', 'mono' => 'Courier New'] as $key => $label)
                    <option value="{{ $key }}" @selected($typography['font_family'] === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block text-sm font-semibold">{{ __('pos.receipt_item_text') }}
                <select name="rp_item_text" class="w-full rounded-lg dark:bg-gray-800 dark:text-white">
                    @foreach(['legacy' => __('pos.receipt_text_current'), 'compact' => __('pos.receipt_text_compact'), 'large' => __('pos.receipt_text_large')] as $key => $label)
                    <option value="{{ $key }}" @selected($typography['item_text'] === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="rp_wide_names" value="1" @checked($typography['wide_names'])>{{ __('pos.receipt_wide_names') }}</label>
        </section>
        @include('pos.partials.receipt-theme-cards', ['accent' => 'purple'])
            </details>
            <details data-for-kind="receipt">
                <summary>Logo, business details and footer</summary>
        <input type="hidden" name="rp_pos_style_present" value="1">
        <input type="hidden" name="rp_present" value="1">
        <input type="hidden" name="lp_present" value="1">
        <div class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 shadow-md overflow-hidden">
            {{-- ============ PRA (fiscal) receipt panel ============ --}}
            <div x-show="tab === 'pra'" class="p-6">
                <p class="text-xs text-gray-500 dark:text-gray-400 mb-1">{!! __('pos.pra_panel_note_html', ['reported' => '<span class="font-semibold">' . e(__('pos.reported_to_pra')) . '</span>', 'series' => '<span class="font-mono">POS-</span>']) !!}</p>
                {{-- Task 654 (ZFC): stream clarity — reporting-OFF finals + exempt bills follow the LOCAL tab. --}}
                <p class="text-[11px] text-amber-700 dark:text-amber-400 mb-4">{{ __('pos.pra_panel_stream_hint') }}</p>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <label class="flex items-center gap-2.5 cursor-pointer p-2.5 rounded-lg border border-gray-200 dark:border-gray-700 hover:border-purple-300 dark:hover:border-purple-700 transition">
                        <input type="checkbox" name="rp_show_address" value="1" {{ $rp['show_address'] ? 'checked' : '' }} class="rounded border-gray-300 text-purple-600 focus:ring-purple-500 w-4 h-4">
                        <span class="text-sm text-gray-800 dark:text-gray-200">{{ __('pos.show_address') }}</span>
                    </label>
                    <label class="flex items-center gap-2.5 cursor-pointer p-2.5 rounded-lg border border-gray-200 dark:border-gray-700 hover:border-purple-300 dark:hover:border-purple-700 transition">
                        <input type="checkbox" name="rp_show_ntn" value="1" {{ $rp['show_ntn'] ? 'checked' : '' }} class="rounded border-gray-300 text-purple-600 focus:ring-purple-500 w-4 h-4">
                        <span class="text-sm text-gray-800 dark:text-gray-200">{{ __('pos.show_ntn') }}</span>
                    </label>
                    <label class="flex items-center gap-2.5 cursor-pointer p-2.5 rounded-lg border border-gray-200 dark:border-gray-700 hover:border-purple-300 dark:hover:border-purple-700 transition">
                        <input type="checkbox" name="rp_show_email" value="1" {{ $rp['show_email'] ? 'checked' : '' }} class="rounded border-gray-300 text-purple-600 focus:ring-purple-500 w-4 h-4">
                        <span class="text-sm text-gray-800 dark:text-gray-200">{{ __('pos.show_email') }}</span>
                    </label>
                    <label class="flex items-center gap-2.5 cursor-pointer p-2.5 rounded-lg border border-gray-200 dark:border-gray-700 hover:border-purple-300 dark:hover:border-purple-700 transition">
                        <input type="checkbox" name="rp_show_mobile" value="1" {{ $rp['show_mobile'] ? 'checked' : '' }} class="rounded border-gray-300 text-purple-600 focus:ring-purple-500 w-4 h-4">
                        <span class="text-sm text-gray-800 dark:text-gray-200">{{ __('pos.show_phone_mobile') }}</span>
                    </label>
                    <label class="flex items-center gap-2.5 cursor-pointer p-2.5 rounded-lg border border-gray-200 dark:border-gray-700 hover:border-purple-300 dark:hover:border-purple-700 transition">
                        <input type="checkbox" name="rp_show_cashier" value="1" {{ $rp['show_cashier'] ? 'checked' : '' }} class="rounded border-gray-300 text-purple-600 focus:ring-purple-500 w-4 h-4">
                        <span class="text-sm text-gray-800 dark:text-gray-200">{{ __('pos.show_cashier_details') }}</span>
                    </label>
                    <label class="flex items-center gap-2.5 cursor-pointer p-2.5 rounded-lg border border-gray-200 dark:border-gray-700 hover:border-purple-300 dark:hover:border-purple-700 transition">
                        <input type="checkbox" name="rp_show_business_name" value="1" {{ ($rp['show_business_name'] ?? true) ? 'checked' : '' }} class="rounded border-gray-300 text-purple-600 focus:ring-purple-500 w-4 h-4">
                        <span class="text-sm text-gray-800 dark:text-gray-200">{{ __('pos.show_business_name') }}</span>
                    </label>
                    <label class="flex items-center gap-2.5 cursor-pointer p-2.5 rounded-lg border border-gray-200 dark:border-gray-700 hover:border-purple-300 dark:hover:border-purple-700 transition">
                        <input type="checkbox" name="rp_show_developed_by" value="1" {{ ($rp['show_developed_by'] ?? true) ? 'checked' : '' }} class="rounded border-gray-300 text-purple-600 focus:ring-purple-500 w-4 h-4">
                        <span class="text-sm text-gray-800 dark:text-gray-200">{{ __('pos.show_developed_by_line') }}</span>
                    </label>
                </div>
                <div class="mt-3">
                    <label class="flex items-start gap-2.5 cursor-pointer p-2.5 rounded-lg border border-gray-200 dark:border-gray-700 hover:border-purple-300 dark:hover:border-purple-700 transition">
                        <input type="checkbox" name="rp_show_verify_line" value="1" {{ ($rp['show_verify_line'] ?? true) ? 'checked' : '' }} class="mt-0.5 rounded border-gray-300 text-purple-600 focus:ring-purple-500 w-4 h-4">
                        <span class="flex-1 min-w-0">
                            <span class="block text-sm text-gray-800 dark:text-gray-200">{{ __('pos.show_verify_line_pra') }}</span>
                            <span class="block text-xs text-gray-500 dark:text-gray-400 mt-0.5">{{ __('pos.show_verify_line_pra_hint') }}</span>
                        </span>
                    </label>
                </div>
                <div class="mt-3 p-3 rounded-lg border-2 {{ $rp['show_tax'] ? 'border-amber-400 bg-amber-50/40 dark:bg-amber-900/10' : 'border-gray-200 dark:border-gray-700' }}">
                    <label class="flex items-start gap-2.5 cursor-pointer">
                        <input type="checkbox" name="rp_show_tax" value="1" {{ $rp['show_tax'] ? 'checked' : '' }} class="mt-0.5 rounded border-gray-300 text-amber-600 focus:ring-amber-500 w-4 h-4">
                        <span class="flex-1 min-w-0">
                            <span class="block text-sm font-bold text-gray-900 dark:text-white">🧾 {{ __('pos.show_tax_on_pra_receipt') }}</span>
                            <span class="block text-xs text-gray-500 dark:text-gray-400 mt-0.5">{{ __('pos.show_tax_pra_hint') }}</span>
                        </span>
                    </label>
                </div>
                <div class="mt-4">
                    <label class="flex items-center gap-2.5 cursor-pointer mb-2">
                        <input type="checkbox" name="rp_show_footer" value="1" {{ $rp['show_footer'] ? 'checked' : '' }} class="rounded border-gray-300 text-purple-600 focus:ring-purple-500 w-4 h-4">
                        <span class="text-sm font-medium text-gray-800 dark:text-gray-200">{{ __('pos.show_footer_pra') }}</span>
                    </label>
                    <input type="text" name="rp_footer_text" value="{{ $rp['footer_text'] }}" maxlength="150" placeholder="{{ __('pos.ph_thank_you_purchase') }}"
                        class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 text-sm focus:border-purple-500 focus:ring-purple-500"
                        autocomplete="off" data-lpignore="true" data-form-type="other" data-1p-ignore>
                    <p class="text-xs text-gray-500 dark:text-gray-400 mt-1">{{ __('pos.leave_blank_default_msg') }}</p>
                </div>
            </div>

            {{-- ============ Local receipt panel ============ --}}
            <div x-show="tab === 'local'" class="p-6" style="display:none;">
                <p class="text-xs text-gray-500 dark:text-gray-400 mb-1">{!! __('pos.local_panel_note_html', ['local' => '<span class="font-semibold">' . e(__('pos.local_bills')) . '</span>', 'series' => '<span class="font-mono">L</span>']) !!}</p>
                {{-- Task 654 (ZFC): stream clarity — reporting-OFF finals + exempt bills land HERE. --}}
                <p class="text-[11px] text-amber-700 dark:text-amber-400 mb-4">{{ __('pos.local_panel_stream_hint') }}</p>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <label class="flex items-center gap-2.5 cursor-pointer p-2.5 rounded-lg border border-gray-200 dark:border-gray-700 hover:border-purple-300 dark:hover:border-purple-700 transition">
                        <input type="checkbox" name="lp_show_address" value="1" {{ $lp['show_address'] ? 'checked' : '' }} class="rounded border-gray-300 text-purple-600 focus:ring-purple-500 w-4 h-4">
                        <span class="text-sm text-gray-800 dark:text-gray-200">{{ __('pos.show_address') }}</span>
                    </label>
                    <label class="flex items-center gap-2.5 cursor-pointer p-2.5 rounded-lg border border-gray-200 dark:border-gray-700 hover:border-purple-300 dark:hover:border-purple-700 transition">
                        <input type="checkbox" name="lp_show_ntn" value="1" {{ $lp['show_ntn'] ? 'checked' : '' }} class="rounded border-gray-300 text-purple-600 focus:ring-purple-500 w-4 h-4">
                        <span class="text-sm text-gray-800 dark:text-gray-200">{{ __('pos.show_ntn') }}</span>
                    </label>
                    <label class="flex items-center gap-2.5 cursor-pointer p-2.5 rounded-lg border border-gray-200 dark:border-gray-700 hover:border-purple-300 dark:hover:border-purple-700 transition">
                        <input type="checkbox" name="lp_show_email" value="1" {{ $lp['show_email'] ? 'checked' : '' }} class="rounded border-gray-300 text-purple-600 focus:ring-purple-500 w-4 h-4">
                        <span class="text-sm text-gray-800 dark:text-gray-200">{{ __('pos.show_email') }}</span>
                    </label>
                    <label class="flex items-center gap-2.5 cursor-pointer p-2.5 rounded-lg border border-gray-200 dark:border-gray-700 hover:border-purple-300 dark:hover:border-purple-700 transition">
                        <input type="checkbox" name="lp_show_mobile" value="1" {{ $lp['show_mobile'] ? 'checked' : '' }} class="rounded border-gray-300 text-purple-600 focus:ring-purple-500 w-4 h-4">
                        <span class="text-sm text-gray-800 dark:text-gray-200">{{ __('pos.show_phone_mobile') }}</span>
                    </label>
                    <label class="flex items-center gap-2.5 cursor-pointer p-2.5 rounded-lg border border-gray-200 dark:border-gray-700 hover:border-purple-300 dark:hover:border-purple-700 transition">
                        <input type="checkbox" name="lp_show_cashier" value="1" {{ $lp['show_cashier'] ? 'checked' : '' }} class="rounded border-gray-300 text-purple-600 focus:ring-purple-500 w-4 h-4">
                        <span class="text-sm text-gray-800 dark:text-gray-200">{{ __('pos.show_cashier_details') }}</span>
                    </label>
                    <label class="flex items-center gap-2.5 cursor-pointer p-2.5 rounded-lg border border-gray-200 dark:border-gray-700 hover:border-purple-300 dark:hover:border-purple-700 transition">
                        <input type="checkbox" name="lp_show_business_name" value="1" {{ ($lp['show_business_name'] ?? true) ? 'checked' : '' }} class="rounded border-gray-300 text-purple-600 focus:ring-purple-500 w-4 h-4">
                        <span class="text-sm text-gray-800 dark:text-gray-200">{{ __('pos.show_business_name') }}</span>
                    </label>
                    <label class="flex items-center gap-2.5 cursor-pointer p-2.5 rounded-lg border border-gray-200 dark:border-gray-700 hover:border-purple-300 dark:hover:border-purple-700 transition">
                        <input type="checkbox" name="lp_show_developed_by" value="1" {{ ($lp['show_developed_by'] ?? true) ? 'checked' : '' }} class="rounded border-gray-300 text-purple-600 focus:ring-purple-500 w-4 h-4">
                        <span class="text-sm text-gray-800 dark:text-gray-200">{{ __('pos.show_developed_by_line') }}</span>
                    </label>
                </div>
                <div class="mt-4 p-3 rounded-lg border-2 {{ $lp['show_tax'] ? 'border-amber-400 bg-amber-50/40 dark:bg-amber-900/10' : 'border-gray-200 dark:border-gray-700' }}">
                    <label class="flex items-start gap-2.5 cursor-pointer">
                        <input type="checkbox" name="lp_show_tax" value="1" {{ $lp['show_tax'] ? 'checked' : '' }} class="mt-0.5 rounded border-gray-300 text-amber-600 focus:ring-amber-500 w-4 h-4">
                        <span class="flex-1 min-w-0">
                            <span class="block text-sm font-bold text-gray-900 dark:text-white">🧾 {{ __('pos.show_tax_on_local_receipt') }}</span>
                            <span class="block text-xs text-gray-500 dark:text-gray-400 mt-0.5">{{ __('pos.show_tax_local_hint') }}</span>
                        </span>
                    </label>
                </div>
                <div class="mt-4">
                    <label class="flex items-center gap-2.5 cursor-pointer mb-2">
                        <input type="checkbox" name="lp_show_footer" value="1" {{ $lp['show_footer'] ? 'checked' : '' }} class="rounded border-gray-300 text-purple-600 focus:ring-purple-500 w-4 h-4">
                        <span class="text-sm font-medium text-gray-800 dark:text-gray-200">{{ __('pos.show_footer_local') }}</span>
                    </label>
                    <input type="text" name="lp_footer_text" value="{{ $lp['footer_text'] }}" maxlength="150" placeholder="{{ __('pos.ph_thank_you_purchase') }}"
                        class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 text-sm focus:border-purple-500 focus:ring-purple-500"
                        autocomplete="off" data-lpignore="true" data-form-type="other" data-1p-ignore>
                    <p class="text-xs text-gray-500 dark:text-gray-400 mt-1">{{ __('pos.leave_blank_default_msg') }}</p>
                </div>
            </div>
        </div>
        <div class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 shadow-md p-6 space-y-4"
             x-data="{ showLogo: {{ ($ps['show_logo'] ?? true) ? 'true' : 'false' }} }">
            <h3 class="text-sm font-bold text-gray-900 dark:text-white">🖼️ {{ __('pos.receipt_content_section') }} <span class="text-xs font-normal text-gray-500 dark:text-gray-400">{{ __('pos.receipt_content_sub') }}</span></h3>

            {{-- ── Logo ── --}}
            <div>
                <label class="flex items-start gap-2.5 cursor-pointer p-3 rounded-lg border {{ ($ps['show_logo'] ?? true) ? 'border-purple-400 bg-purple-50/40 dark:bg-purple-900/10' : 'border-gray-200 dark:border-gray-700' }} transition"
                       :class="showLogo ? 'border-purple-400 bg-purple-50/40 dark:bg-purple-900/10' : 'border-gray-200 dark:border-gray-700'">
                    <input type="checkbox" name="rp_show_logo" value="1"
                           {{ ($ps['show_logo'] ?? true) ? 'checked' : '' }}
                           x-model="showLogo"
                           class="mt-0.5 rounded border-gray-300 text-purple-600 focus:ring-purple-500 w-4 h-4">
                    <span class="flex-1 min-w-0">
                        <span class="block text-sm font-bold text-gray-900 dark:text-white">{{ __('pos.show_logo_label') }}</span>
                        <span class="block text-xs text-gray-500 dark:text-gray-400 mt-0.5">{{ __('pos.show_logo_hint') }}</span>
                    </span>
                </label>

                {{-- Sub-option: sirf final bill par (logo_finals_only). Visible + enabled
                     only when the Logo master tick is ON. Disabled visually when off. --}}
                <div x-show="showLogo" x-transition class="mt-2 ml-6 pl-3 border-l-2 border-purple-200 dark:border-purple-800">
                    <label class="flex items-start gap-2.5 cursor-pointer p-2.5 rounded-lg border {{ ($ps['logo_finals_only'] ?? false) ? 'border-purple-300 bg-purple-50/30 dark:bg-purple-900/10' : 'border-gray-200 dark:border-gray-700' }} transition">
                        <input type="checkbox" name="rp_logo_finals_only" value="1"
                               {{ ($ps['logo_finals_only'] ?? false) ? 'checked' : '' }}
                               class="mt-0.5 rounded border-gray-300 text-purple-600 focus:ring-purple-500 w-4 h-4">
                        <span class="flex-1 min-w-0">
                            <span class="block text-sm font-semibold text-gray-800 dark:text-gray-200">{{ __('pos.logo_on_final_only') }}</span>
                            <span class="block text-xs text-gray-500 dark:text-gray-400 mt-0.5">{{ __('pos.logo_finals_only_hint') }}</span>
                        </span>
                    </label>
                </div>
            </div>

            {{-- ── Menu QR ── --}}
            <label class="flex items-start gap-2.5 cursor-pointer p-3 rounded-lg border {{ ($ps['show_menu_qr'] ?? true) ? 'border-purple-400 bg-purple-50/40 dark:bg-purple-900/10' : 'border-gray-200 dark:border-gray-700' }} transition">
                <input type="checkbox" name="rp_show_menu_qr" value="1"
                       {{ ($ps['show_menu_qr'] ?? true) ? 'checked' : '' }}
                       class="mt-0.5 rounded border-gray-300 text-purple-600 focus:ring-purple-500 w-4 h-4">
                <span class="flex-1 min-w-0">
                    <span class="block text-sm font-bold text-gray-900 dark:text-white">{{ __('pos.show_menu_qr_label') }}</span>
                    <span class="block text-xs text-gray-500 dark:text-gray-400 mt-0.5">{{ __('pos.show_menu_qr_hint') }}</span>
                </span>
            </label>
        </div>
        <div class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 shadow-md p-6">
            @php $pdfPaperPref = ($company->invoice_display_prefs['pos_style']['pdf_paper'] ?? 'thermal') === 'a4' ? 'a4' : 'thermal'; @endphp
            <label class="block text-sm font-medium text-gray-800 dark:text-gray-200 mb-2">📄 {{ __('pos.pdf_download_paper') }} <span class="text-xs font-normal text-gray-500 dark:text-gray-400">{{ __('pos.pdf_paper_scope') }}</span></label>
            <select name="rp_pdf_paper" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 text-sm focus:border-purple-500 focus:ring-purple-500">
                <option value="thermal" {{ $pdfPaperPref === 'thermal' ? 'selected' : '' }}>{{ __('pos.pdf_paper_thermal') }}</option>
                <option value="a4" {{ $pdfPaperPref === 'a4' ? 'selected' : '' }}>{{ __('pos.pdf_paper_a4') }}</option>
            </select>
            <p class="text-xs text-gray-500 dark:text-gray-400 mt-1">{{ __('pos.pdf_paper_hint') }}</p>
        </div>
            </details>
            <details data-for-kind="receipt">
                <summary>Receipt alignment and margin</summary>
        <div class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 shadow-md p-6">
            @php
                $rpAlignVal = (bool) ($company->receipt_align_center ?? $company->kot_align_center ?? false);
                $rpMarginVal = (int) ($company->receipt_left_margin_mm ?? $company->kot_left_margin_mm ?? 0);
            @endphp
            <label class="block text-sm font-medium text-gray-800 dark:text-gray-200 mb-2">📐 {{ __('pos.print_position') }} <span class="text-xs font-normal text-gray-500 dark:text-gray-400">{{ __('pos.applies_receipts_only') }}</span></label>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <select name="rp_align_center" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 text-sm focus:border-purple-500 focus:ring-purple-500">
                        <option value="0" {{ !$rpAlignVal ? 'selected' : '' }}>{{ __('pos.print_pos_left_edge') }}</option>
                        <option value="1" {{ $rpAlignVal ? 'selected' : '' }}>{{ __('pos.print_pos_center') }}</option>
                    </select>
                    <p class="text-[11px] text-amber-600 dark:text-amber-400 mt-1">{{ __('pos.print_pos_center_warn') }}</p>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 dark:text-gray-300 mb-1">{{ __('pos.left_margin_mm') }}</label>
                    <input type="number" name="rp_left_margin_mm" min="0" max="30" step="1" value="{{ $rpMarginVal }}"
                           class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 text-sm focus:border-purple-500 focus:ring-purple-500">
                    <p class="text-[11px] text-gray-400 mt-1">{{ __('pos.left_margin_mm_hint') }}</p>
                </div>
            </div>
        </div>
            </details>
            <details data-for-kind="kot" hidden>
                <summary>Kitchen text, spacing, barcode and margin</summary>
        <div class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 shadow-md"
             {{-- Task 757: pass the RAW nullable align — NULL now resolves to 'khula'
                  (left, matching actual print behaviour). Never `?? false` it
                  here; alignBool() handles the NULL→false mapping. --}}
             x-data='{ kotTheme: @json(\App\Support\PosKotThemes::resolve(['compact' => $company->kot_compact ?? false, 'align' => $company->kot_align_center])) }'>
            <div class="p-5 border-b border-gray-200 dark:border-gray-700">
                <h3 class="text-sm font-bold text-gray-900 dark:text-white">🎫 {{ __('pos.kot_print_style') }}</h3>
                <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">{{ __('pos.kot_print_style_hint') }}</p>
            </div>
            <div class="p-5 border-b border-gray-200 dark:border-gray-700">
                <label class="block text-sm font-semibold text-gray-900 dark:text-white mb-0.5">{{ __('pos.kot_theme_pick') }}</label>
                <p class="text-xs text-gray-500 dark:text-gray-400 mb-3">{{ __('pos.kot_theme_pick_hint') }}</p>
                <input type="hidden" name="rp_kot_theme" value="{{ \App\Support\PosKotThemes::resolve(['compact' => $company->kot_compact ?? false, 'align' => $company->kot_align_center]) }}" :value="kotTheme">
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    @foreach(\App\Support\PosKotThemes::THEMES as $ktKey => $ktDef)
                    <button type="button" @click="kotTheme = '{{ $ktKey }}'"
                            :class="kotTheme === '{{ $ktKey }}' ? 'border-purple-500 bg-purple-50/60 dark:bg-purple-900/20' : 'border-gray-200 dark:border-gray-700 hover:border-purple-300 dark:hover:border-purple-700'"
                            class="relative w-full rounded-xl border-2 p-3 text-left transition">
                        <span x-show="kotTheme === '{{ $ktKey }}'" x-cloak
                              class="absolute top-2 right-2 w-5 h-5 rounded-full bg-purple-600 text-white flex items-center justify-center">
                            <svg class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"/></svg>
                        </span>

                        {{-- Mini KOT sample — pure inline styles (no build needed). The
                             outer strip is the PAPER; the inner block is the ticket, so
                             the left/center position is visible at a glance. --}}
                        <span class="block" style="background:#f3f4f6;border:1px solid #d1d5db;border-radius:4px;padding:6px;width:96px;margin:0 auto;">
                            @if($ktKey === 'center')
                            <span style="display:block;width:72%;margin:0 auto;background:#fff;border:1px solid #e5e7eb;border-radius:3px;padding:5px 6px;">
                                <span style="display:block;height:5px;background:#111827;border-radius:2px;width:80%;margin:0 auto 3px;"></span>
                                <span style="display:block;border-top:1px dashed #9ca3af;margin:3px 0;"></span>
                                <span style="display:block;height:3px;background:#374151;border-radius:2px;width:100%;margin-bottom:3px;"></span>
                                <span style="display:block;height:3px;background:#374151;border-radius:2px;width:100%;margin-bottom:3px;"></span>
                                <span style="display:block;height:3px;background:#374151;border-radius:2px;width:85%;margin:0 auto;"></span>
                            </span>
                            @elseif($ktKey === 'compact')
                            <span style="display:block;width:72%;margin-right:auto;background:#fff;border:1px solid #e5e7eb;border-radius:3px;padding:4px 5px;">
                                <span style="display:block;height:4px;background:#111827;border-radius:2px;width:70%;margin-bottom:2px;"></span>
                                <span style="display:block;border-top:1px dashed #9ca3af;margin:2px 0;"></span>
                                <span style="display:block;height:2px;background:#374151;border-radius:2px;width:100%;margin-bottom:2px;"></span>
                                <span style="display:block;height:2px;background:#374151;border-radius:2px;width:100%;margin-bottom:2px;"></span>
                                <span style="display:block;height:2px;background:#374151;border-radius:2px;width:100%;margin-bottom:2px;"></span>
                                <span style="display:block;height:2px;background:#374151;border-radius:2px;width:90%;"></span>
                            </span>
                            @else
                            <span style="display:block;width:72%;margin-right:auto;background:#fff;border:1px solid #e5e7eb;border-radius:3px;padding:5px 6px;">
                                <span style="display:block;height:5px;background:#111827;border-radius:2px;width:80%;margin-bottom:3px;"></span>
                                <span style="display:block;border-top:1px dashed #9ca3af;margin:3px 0;"></span>
                                <span style="display:block;height:3px;background:#374151;border-radius:2px;width:100%;margin-bottom:3px;"></span>
                                <span style="display:block;height:3px;background:#374151;border-radius:2px;width:100%;margin-bottom:3px;"></span>
                                <span style="display:block;height:3px;background:#374151;border-radius:2px;width:85%;"></span>
                            </span>
                            @endif
                        </span>

                        <span class="block text-sm font-bold text-gray-900 dark:text-white mt-2.5 text-center">{{ __($ktDef['label']) }}</span>
                        <span class="block text-[11px] text-gray-500 dark:text-gray-400 mt-0.5 text-center leading-snug">{{ __($ktDef['hint']) }}</span>
                    </button>
                    @endforeach
                </div>
            </div>
            <div class="divide-y divide-gray-200 dark:divide-gray-700">
                @foreach([
                    ['rp_kot_show_customer',        'pos.show_customer_name',            'pos.show_customer_name_hint',           $company->kot_show_customer ?? true],
                    ['rp_kot_show_orderby',         'pos.show_order_by_item_count',      'pos.show_order_by_item_count_hint',     $company->kot_show_orderby ?? true],
                    ['rp_kot_show_barcode',         'pos.show_barcode',                  'pos.show_barcode_hint',                 $company->kot_show_barcode ?? true],
                    ['rp_kot_show_footer',          'pos.show_business_name_bottom',     'pos.show_business_name_bottom_hint',    $company->kot_show_footer ?? true],
                    ['rp_kot_show_kitchen_notes',   'pos.show_kitchen_notes_box',        'pos.show_kitchen_notes_box_hint',       $company->kot_show_kitchen_notes ?? false],
                ] as [$fieldName, $labelKey, $hintKey, $checked])
                @continue($fieldName === 'rp_kot_show_barcode' && !\App\Services\PosFeatureService::moduleRelevant($company, 'barcode'))
                <div class="p-5 flex items-center justify-between">
                    <div>
                        <h3 class="text-sm font-semibold text-gray-900 dark:text-white">{{ __($labelKey) }}</h3>
                        <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">{{ __($hintKey) }}</p>
                    </div>
                    <label class="relative inline-flex items-center cursor-pointer">
                        <input type="hidden" name="{{ $fieldName }}" value="0">
                        <input type="checkbox" name="{{ $fieldName }}" value="1" {{ $checked ? 'checked' : '' }} class="sr-only peer">
                        <div class="w-11 h-6 bg-gray-200 peer-focus:outline-none peer-focus:ring-4 peer-focus:ring-purple-300 dark:peer-focus:ring-purple-800 rounded-full peer dark:bg-gray-600 peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all dark:border-gray-500 peer-checked:bg-purple-600"></div>
                    </label>
                </div>
                @endforeach
                <div class="p-5">
                    <label class="block text-sm font-semibold text-gray-900 dark:text-white mb-0.5">📐 {{ __('pos.kot_print_position') }}</label>
                    <p class="text-xs text-gray-500 dark:text-gray-400 mb-3">{{ __('pos.kot_print_position_hint') }}</p>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-gray-600 dark:text-gray-300 mb-1">{{ __('pos.left_margin_mm') }}</label>
                            <input type="number" name="rp_kot_left_margin_mm" min="0" max="30" step="1" value="{{ (int) ($company->kot_left_margin_mm ?? 0) }}"
                                   class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 text-sm focus:border-purple-500 focus:ring-purple-500">
                            <p class="text-[11px] text-gray-400 mt-1">{{ __('pos.left_margin_mm_hint') }}</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
            </details>
            <details data-numbering>
                <summary>Order matching and bill numbers</summary>
        <div class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 shadow-md p-6">
            @php $omPref = in_array($company->order_match_style ?? 'off', ['off','token','code'], true) ? ($company->order_match_style ?? 'off') : 'off'; @endphp
            <label class="block text-sm font-medium text-gray-800 dark:text-gray-200 mb-1">🔢 {{ __('pos.order_match_title') }} <span class="text-xs font-normal text-gray-500 dark:text-gray-400">{{ __('pos.order_match_scope') }}</span></label>
            <p class="text-xs text-gray-500 dark:text-gray-400 mb-3">{{ __('pos.order_match_intro') }}</p>
            <div class="space-y-2">
                <label class="flex items-start gap-2 cursor-pointer">
                    <input type="radio" name="rp_order_match" value="off" {{ $omPref === 'off' ? 'checked' : '' }} class="mt-0.5 text-purple-600 focus:ring-purple-500">
                    <span class="text-sm text-gray-800 dark:text-gray-200">{{ __('pos.order_match_off') }} <span class="block text-xs text-gray-500 dark:text-gray-400">{{ __('pos.order_match_off_hint') }}</span></span>
                </label>
                <label class="flex items-start gap-2 cursor-pointer">
                    <input type="radio" name="rp_order_match" value="token" {{ $omPref === 'token' ? 'checked' : '' }} class="mt-0.5 text-purple-600 focus:ring-purple-500">
                    <span class="text-sm text-gray-800 dark:text-gray-200">{{ __('pos.order_match_token') }} <span class="block text-xs text-gray-500 dark:text-gray-400">{{ __('pos.order_match_token_hint') }}</span></span>
                </label>
                <label class="flex items-start gap-2 cursor-pointer">
                    <input type="radio" name="rp_order_match" value="code" {{ $omPref === 'code' ? 'checked' : '' }} class="mt-0.5 text-purple-600 focus:ring-purple-500">
                    <span class="text-sm text-gray-800 dark:text-gray-200">{{ __('pos.order_match_code') }} <span class="block text-xs text-gray-500 dark:text-gray-400">{{ __('pos.order_match_code_hint') }}</span></span>
                </label>
            </div>
        </div>

        {{-- Bill Number Style (07 Aug 2026, 2-3 companies ki tajweez): har stream
             (PRA billing / Offline billing) apna numaya receipt number chunta hai —
             chalti serial ya roz ka token (subah 6 baje reset). Serial andar se
             hamesha chalta rahta hai (khata / search / return / PRA reporting). --}}
        <div id="bill-number-style" class="bg-white dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 shadow-md p-6">
            @php
                $praNumPref = ($company->pra_number_style ?? 'serial') === 'token' ? 'token' : 'serial';
                $localNumPref = in_array(($company->local_number_style ?? 'serial'), ['serial', 'token', 'daily'], true)
                    ? $company->local_number_style
                    : 'serial';
            @endphp
            <label class="block text-sm font-medium text-gray-800 dark:text-gray-200 mb-1">🎫 {{ __('pos.number_style_title') }} <span class="text-xs font-normal text-gray-500 dark:text-gray-400">{{ __('pos.number_style_scope') }}</span></label>
            <p class="text-xs text-gray-500 dark:text-gray-400 mb-3">{{ __('pos.number_style_intro') }}</p>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1">{{ __('pos.number_style_pra_label') }}</label>
                    <select name="rp_pra_number_style" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 text-sm focus:border-purple-500 focus:ring-purple-500">
                        <option value="serial" {{ $praNumPref === 'serial' ? 'selected' : '' }}>{{ __('pos.number_style_serial') }}</option>
                        <option value="token" {{ $praNumPref === 'token' ? 'selected' : '' }}>{{ __('pos.number_style_token') }}</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1">{{ __('pos.number_style_local_label') }}</label>
                    <select name="rp_local_number_style" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 text-sm focus:border-purple-500 focus:ring-purple-500">
                        <option value="serial" {{ $localNumPref === 'serial' ? 'selected' : '' }}>{{ __('pos.number_style_serial') }}</option>
                        <option value="token" {{ $localNumPref === 'token' ? 'selected' : '' }}>{{ __('pos.number_style_token') }}</option>
                        {{-- ZFC, 1 Sep 2026: "L series roz L001 se shuru ho." Asal serial
                             roz reset nahi ho sakti (archived bill apna number rokay
                             rakhte hain), is liye CHHAPNE wala number roz ka hai aur
                             asal serial neechay salamat. --}}
                        <option value="daily" {{ $localNumPref === 'daily' ? 'selected' : '' }}>{{ __('pos.number_style_daily') }}</option>
                    </select>
                </div>
            </div>
            <p class="text-xs text-gray-500 dark:text-gray-400 mt-2">{{ __('pos.number_style_hint') }}</p>
            <p class="text-xs text-gray-500 dark:text-gray-400 mt-1">{{ __('pos.number_style_daily_hint') }} <x-new-badge feature="local_daily_number" class="ml-1" /></p>
        </div>
            </details>
            <div data-for-kind="receipt">
        @include('pos.partials.receipt-optional-controls', ['stream' => 'pra', 'separateDesigns' => true])
        @include('pos.partials.receipt-optional-controls', ['stream' => 'local', 'separateDesigns' => true])
            </div>
        </details>
    </form>
    <nav class="flex gap-4 flex-wrap mt-5 text-sm font-semibold underline" aria-label="Related settings">
        <a href="{{ route('pos.printer-settings') }}">{{ __('pos.printer_settings') }}</a>
        <a href="{{ route('pos.receipt-settings', ['section' => 'delivery']) }}">Rider and delivery</a>
        @include('connect-developer.receipt-brand-settings-link', ['panel' => 'pos'])
    </nav>
    <details class="mt-4 text-sm"><summary class="cursor-pointer">Saved print settings</summary>
    @include('pos.partials.saved-print-summary')
    </details>
    <script src="/js/pos-print-design-preview.js?v=20261031-b03-inline2-margin-focus" defer></script>
@endif
</div>
</x-pos-layout>
