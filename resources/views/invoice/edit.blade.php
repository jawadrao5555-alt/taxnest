<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center justify-between">
            <div>
                <nav class="flex items-center text-xs text-gray-500 dark:text-gray-400 mb-1.5">
                    <a href="{{ route('dashboard') }}" class="hover:text-emerald-600 dark:hover:text-emerald-400 transition font-medium">Dashboard</a>
                    <svg class="w-3.5 h-3.5 mx-1.5 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                    <a href="/invoices" class="hover:text-emerald-600 dark:hover:text-emerald-400 transition font-medium">Invoices</a>
                    <svg class="w-3.5 h-3.5 mx-1.5 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                    <a href="/invoice/{{ $invoice->id }}" class="hover:text-emerald-600 dark:hover:text-emerald-400 transition font-medium">{{ $invoice->display_invoice_number }}</a>
                    <svg class="w-3.5 h-3.5 mx-1.5 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                    <span class="text-gray-800 dark:text-gray-200 font-semibold">Edit</span>
                </nav>
                <div class="flex items-center space-x-3">
                    <a href="/invoice/{{ $invoice->id }}" class="inline-flex items-center text-gray-500 dark:text-gray-400 hover:text-emerald-600 dark:hover:text-emerald-400 transition text-sm font-medium">
                        <svg class="w-4 h-4 mr-1" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
                        Back to Invoice
                    </a>
                    <h2 class="font-extrabold text-2xl text-gray-900 dark:text-white leading-tight tracking-tight">Edit Invoice {{ $invoice->display_invoice_number }}</h2>
                </div>
            </div>
        </div>
    </x-slot>
    @if(($company->inventory_enabled ?? false) && ($company->product_type ?? 'di') === 'di')
      <p class="max-w-7xl mx-auto px-4 pt-4 text-sm text-gray-600 dark:text-gray-300">Inventory is enabled. Selected products use their frozen base quantity only after production invoice finalization. Drafts and sandbox invoices do not change physical stock.</p>
    @endif


    <div class="py-8 pb-36">
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
            <form method="POST" action="/invoice/{{ $invoice->id }}" x-data="invoiceEditForm()" class="space-y-6">
                @csrf
                @method('PUT')

                @if(session('error'))
                <div class="bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-700 rounded-xl p-4">
                    <p class="text-sm text-red-700 dark:text-red-400">{{ session('error') }}</p>
                </div>
                @endif

                @if($errors->any())
                <div class="bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-700 rounded-xl p-4">
                    <ul class="list-disc list-inside text-sm text-red-700 dark:text-red-400">
                        @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
                @endif

                @if(isset($branches) && $branches->count() > 0)
                <div class="premium-card p-6">
                    <h3 class="text-sm font-extrabold text-gray-900 dark:text-white mb-4 uppercase tracking-wider">Branch</h3>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Select Branch (Optional)</label>
                        <select name="branch_id" id="branch_id_select" @change="onBranchChange($event.target.value)" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 shadow-sm focus:ring-emerald-500 focus:border-emerald-500">
                            <option value="">— Select Branch —</option>
                            @foreach($branches as $branch)
                            <option value="{{ $branch->id }}" {{ old('branch_id', $invoice->branch_id) == $branch->id ? 'selected' : '' }}>
                                {{ $branch->name }}{{ $branch->is_head_office ? ' (Head Office)' : '' }}
                            </option>
                            @endforeach
                        </select>
                        @error('branch_id') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                    </div>
                </div>
                @endif

                <div class="premium-card p-6">
                    <h3 class="text-sm font-extrabold text-gray-900 dark:text-white mb-4 uppercase tracking-wider">Document Information</h3>
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Document Type</label>
                            <select name="document_type" x-model="document_type" @change="onDocTypeChange()" class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm focus:ring-emerald-500 focus:border-emerald-500">
                                <option value="Sale Invoice">Sale Invoice</option>
                                <option value="Credit Note">Credit Note</option>
                                <option value="Debit Note">Debit Note</option>
                            </select>
                        </div>
                        <div x-show="document_type !== 'Sale Invoice'" x-cloak>
                            <label class="block text-sm font-medium text-amber-600 mb-1">Reference Invoice No *</label>
                            <input type="text" name="reference_invoice_number" x-model="reference_invoice_number" placeholder="Original invoice number"
                                class="w-full rounded-lg border-amber-300 shadow-sm bg-amber-50 dark:bg-amber-900/30 dark:border-amber-600 dark:text-gray-100 focus:ring-amber-500 focus:border-amber-500"><button type="button" x-show="document_type === 'Credit Note'" @click="loadPackingReturn()" class="mt-2 text-sm text-emerald-700 dark:text-emerald-300 underline">Load original packing lines</button>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Invoice #</label>
                            <input type="text" value="{{ $invoice->display_invoice_number }}" disabled
                                class="w-full rounded-lg border-gray-200 shadow-sm bg-gray-50 text-gray-500 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-400">
                        </div>
                    </div>
                </div>

                <div class="premium-card p-6">
                    <h3 class="text-sm font-extrabold text-gray-900 dark:text-white mb-4 uppercase tracking-wider">Buyer Information</h3>
                    @include('invoice.partials.sandbox-buyer-role')

                    <div class="mb-4">
                        <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Customer Lookup</label>
                        <div class="relative">
                            <div class="flex gap-2">
                                <input type="text" x-model="customerSearch" @input.debounce.300ms="searchCustomers()" @focus="searchCustomers()" @click.away="showCustomerDropdown = false" placeholder="Search saved customers or enter manually"
                                    class="flex-1 rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 shadow-sm text-sm focus:ring-emerald-500 focus:border-emerald-500">
                                <button type="button" x-show="selectedCustomerId" x-cloak @click="clearCustomer()" class="px-3 py-1.5 text-sm text-red-600 hover:text-red-800 border border-red-300 rounded-lg hover:bg-red-50 transition">Clear</button>
                            </div>
                            <div x-show="showCustomerDropdown && customerResults.length > 0" x-cloak class="absolute z-20 w-full mt-1 bg-white dark:bg-gray-700 border border-gray-200 dark:border-gray-600 rounded-lg shadow-lg max-h-48 overflow-y-auto">
                                <template x-for="customer in customerResults" :key="customer.id">
                                    <button type="button" @click="selectCustomer(customer)" class="w-full text-left px-4 py-2 hover:bg-emerald-50 dark:hover:bg-emerald-900/30 text-sm border-b border-gray-100 dark:border-gray-600 last:border-0">
                                        <span class="font-medium text-gray-800 dark:text-gray-100" x-text="customer.name"></span>
                                        <span class="text-gray-500 dark:text-gray-400 text-xs ml-2" x-text="(customer.ntn ? 'NTN: ' + customer.ntn : '') + (customer.phone ? ' | ' + customer.phone : '')"></span>
                                    </button>
                                </template>
                            </div>
                            <p x-show="selectedCustomerId" x-cloak class="text-xs text-emerald-600 mt-1">Customer selected. Fields auto-filled but remain editable.</p>
                        </div>
                    </div>

                    <label class="block text-sm font-medium mb-2">Buyer sales tax registration
                        <select name="buyer_registration_type" x-model="buyer_reg_type" class="block w-full rounded-lg dark:bg-gray-700" aria-label="Buyer sales tax registration">
                            <option value="Unregistered">Unregistered</option><option value="Registered">Registered</option>
                        </select>
                    </label>
                    <p class="text-xs text-gray-500">NTN/CNIC identifies the buyer. Choose their actual sales tax registration; entering an identifier is not a registration check.</p>
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Buyer Name *</label>
                            <input type="text" name="buyer_name" x-model="buyer_name" required
                                class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm focus:ring-emerald-500 focus:border-emerald-500">
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Buyer NTN</label>
                            <input type="text" name="buyer_ntn" x-model="buyer_ntn" placeholder="Optional"
                                class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm focus:ring-emerald-500 focus:border-emerald-500">
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Buyer CNIC</label>
                            <input type="text" name="buyer_cnic" x-model="buyer_cnic" maxlength="15" placeholder="Optional"
                                class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm focus:ring-emerald-500 focus:border-emerald-500">
                            @error('buyer_cnic') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    <div class="mt-2">
                        <p class="text-xs font-medium" :class="buyerRegType === 'Registered' ? 'text-emerald-600' : 'text-amber-600'">
                            <span x-text="buyerRegType === 'Registered' ? 'Declared registered buyer' : 'Declared unregistered buyer'"></span>
                        </p>
                    </div>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mt-4">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Buyer Address *</label>
                            <textarea name="buyer_address" x-model="buyer_address" required rows="2"
                                class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm focus:ring-emerald-500 focus:border-emerald-500">{{ $invoice->buyer_address }}</textarea>
                            @error('buyer_address') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Destination Province *</label>
                            <select name="destination_province" x-model="destination_province" required class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm focus:ring-emerald-500 focus:border-emerald-500">
                                <option value="">— Select Province —</option>
                                @foreach($provinces as $prov)
                                <option value="{{ $prov }}">{{ $prov }}</option>
                                @endforeach
                            </select>
                            @error('destination_province') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Invoice Date *</label>
                            <input type="date" name="invoice_date" x-model="invoice_date" required
                                max="{{ now()->toDateString() }}"
                                class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm focus:ring-emerald-500 focus:border-emerald-500">
                            <p class="text-xs text-gray-500 dark:text-gray-400 mt-1">Date of the actual sale. Reports and FBR both use this date.</p>
                            @error('invoice_date') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                        </div>
                    </div>
                </div>

                <div class="premium-card p-6">
                    <div class="flex items-center justify-between mb-4">
                        <h3 class="text-sm font-extrabold text-gray-900 dark:text-white uppercase tracking-wider">Invoice Items</h3>
                        <button type="button" @click="addItem()" class="inline-flex items-center px-3 py-1.5 bg-emerald-50 text-emerald-700 rounded-lg text-sm font-medium hover:bg-emerald-100 transition">+ Add Item</button>
                    </div>

                    <div class="mb-4 flex items-center gap-3 p-3 bg-orange-50 dark:bg-orange-900/20 border border-orange-200 dark:border-orange-700 rounded-lg">
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input type="checkbox" x-model="applyFurtherTax" @change="recalcAllFurtherTax()" class="rounded border-gray-300 text-orange-600 focus:ring-orange-500">
                            <span class="text-sm font-semibold text-orange-800 dark:text-orange-300">Apply Further Tax (4%)</span>
                        </label>
                        <span class="text-xs text-orange-600 dark:text-orange-400">Applicable on unregistered persons u/s 3(1A)</span>
                    </div>

                    <div x-show="scheduleError" x-cloak class="mb-4 bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-700 rounded-lg p-3">
                        <p class="text-sm text-red-700 dark:text-red-400 font-medium" x-text="scheduleError"></p>
                    </div>

                    <template x-for="(item, index) in items" :key="index">
                        <div class="border border-gray-200 dark:border-gray-600 rounded-xl p-4 mb-4">
                            <div class="flex items-center justify-between mb-3">
                                <span class="text-sm font-medium text-gray-600 dark:text-gray-400" x-text="'Item #' + (index + 1)"></span>
                                <button type="button" @click="removeItem(index)" x-show="items.length > 1" class="text-red-500 hover:text-red-700 text-sm">Remove</button>
                            </div>

                            <div class="mb-3">
                                <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Product (optional - auto-fills schedule info)</label>
                                <div class="relative">
                                    <input type="text" x-model="item.productSearch" @input.debounce.300ms="searchProducts(index)" @focus="searchProducts(index)" @click.away="item.showDropdown = false" placeholder="Search products..."
                                        class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm text-sm focus:ring-emerald-500 focus:border-emerald-500">
                                    <div x-show="item.showDropdown && item.productResults.length > 0" class="absolute z-10 w-full mt-1 bg-white dark:bg-gray-700 border border-gray-200 dark:border-gray-600 rounded-lg shadow-lg max-h-48 overflow-y-auto">
                                        <template x-for="product in item.productResults" :key="product.id">
                                            <button type="button" @click="selectProduct(index, product)" class="w-full text-left px-4 py-2 hover:bg-emerald-50 dark:hover:bg-emerald-900/30 text-sm border-b border-gray-100 last:border-0">
                                                <span class="font-medium text-gray-800 dark:text-gray-100" x-text="product.name"></span>
                                                <span class="text-gray-500 dark:text-gray-400 text-xs ml-2" x-text="'HS: ' + product.hs_code + ' | ' + (product.schedule_type || 'standard') + ' | PKR ' + product.default_price"></span>
                                            </button>
                                        </template>
                                    </div>
                                </div>
                            </div>

                            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-3 mb-3">
                                <div>
                                    <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Schedule Type</label>
                                    <select :name="'items[' + index + '][schedule_type]'" x-model="item.schedule_type" @change="onScheduleChange(index)"
                                        class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm text-sm focus:ring-emerald-500 focus:border-emerald-500">
                                        <option value="standard">Standard Rate</option>
                                        <option value="reduced">Reduced Rate</option>
                                        <option value="3rd_schedule">3rd Schedule</option>
                                        <option value="exempt">Exempt</option>
                                        <option value="zero_rated">Zero Rated</option>
                                        <option value="fed_services" title="FBR only accepts a 16% tax rate for Services (FED in ST Mode)">Services (FED in ST Mode)</option>
                                        <option value="services" title="Plain services (no FED) — tax rate follows your province's services rate">Services</option>
                                        @foreach(\App\Services\DiSpecialTax::RULES as $code => $rule)
                                            <option value="{{ $code }}">{{ $rule['label'] }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">HS Code</label>
                                    <input type="text" :name="'items[' + index + '][hs_code]'" x-model="item.hs_code" @blur="lookupHsCode(index)" required
                                        class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm text-sm focus:ring-emerald-500 focus:border-emerald-500">
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">PCT Code</label>
                                    <input type="text" :name="'items[' + index + '][pct_code]'" x-model="item.pct_code" placeholder="Auto from HS/Product"
                                        class="w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-800 dark:text-white shadow-sm text-sm bg-gray-50 dark:bg-gray-600 dark:text-gray-300 focus:ring-emerald-500 focus:border-emerald-500" readonly>
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Tax Rate (%)</label>
                                    <input type="number" step="0.01" min="0" max="100" x-model="item.tax_rate" @input="calcTax(index)" :readonly="!!diSpecialTax.getRule(item)" :name="'items[' + index + '][tax_rate]'"
                                        class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm text-sm focus:ring-emerald-500 focus:border-emerald-500">
                                </div>
                            </div>

                            <div class="grid grid-cols-1 md:grid-cols-2 gap-3 mb-3" x-show="item.requires_sro || item.requires_serial || item.optional_sro" x-cloak>
                                <div x-show="item.requires_sro || item.optional_sro">
                                    <div class="flex items-center justify-between mb-1">
                                        <label class="block text-xs font-medium" :class="item.requires_sro ? 'text-amber-600' : 'text-gray-500 dark:text-gray-400'" x-text="item.requires_sro ? 'SRO Schedule No *' : 'SRO Schedule No (optional)'"></label>
                                        <button type="button" @click="$dispatch('open-sro-modal', { itemIndex: index })" class="text-xs text-emerald-600 hover:text-emerald-700 dark:text-emerald-400 dark:hover:text-emerald-300 font-medium flex items-center gap-1">
                                            <svg class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" /></svg>
                                            SRO Reference
                                        </button>
                                    </div>
                                    <input type="text" :name="'items[' + index + '][sro_schedule_no]'" :value="item.sro_schedule_no" :readonly="!!window.diSpecialTax.getRule(item)"
                                        @input="window.diManualSroInput($event.target, item, 'sro_schedule_no')"
                                        @change="window.diManualSroInput($event.target, item, 'sro_schedule_no', true)" list="dsi-sro-schedules" placeholder="e.g. SRO 1125(I)/2011"
                                        :class="item.requires_sro ? 'border-amber-300 bg-amber-50 focus:ring-amber-500 focus:border-amber-500' : 'border-gray-300 focus:ring-emerald-500 focus:border-emerald-500'"
                                        class="w-full rounded-lg shadow-sm text-sm">
                                </div>
                                <div x-show="item.requires_serial || item.optional_serial">
                                    <label class="block text-xs font-medium mb-1" :class="item.requires_serial ? 'text-amber-600' : 'text-gray-500 dark:text-gray-400'" x-text="item.requires_serial ? 'SRO Item Serial No *' : 'SRO Item Serial No (optional)'"></label>
                                    <input type="text" :name="'items[' + index + '][serial_no]'" :value="item.serial_no" :readonly="!!window.diSpecialTax.getRule(item)"
                                        @input="window.diManualSroInput($event.target, item, 'serial_no')"
                                        @change="window.diManualSroInput($event.target, item, 'serial_no', true)" list="dsi-item-serials" placeholder="e.g. 42"
                                        :class="item.requires_serial ? 'border-amber-300 bg-amber-50 focus:ring-amber-500 focus:border-amber-500' : 'border-gray-300 focus:ring-emerald-500 focus:border-emerald-500'"
                                        class="w-full rounded-lg shadow-sm text-sm">
                                    <p class="mt-1 text-xs text-gray-600 dark:text-gray-300">The DSI template lists schedules and serials separately. Check the selected pair with Validate FBR Payload.</p>
                                </div>
                            </div>

                            @include('invoice.partials.dsi-reference-picker')

                            <div x-show="item.schedule_hint" x-cloak class="mb-3 px-3 py-2 bg-indigo-50 dark:bg-indigo-900/30 border border-indigo-200 dark:border-indigo-700 rounded-lg">
                                <p class="text-xs text-indigo-700 dark:text-indigo-300" x-text="item.schedule_hint"></p>
                            </div>

                            <div x-show="item.thirdScheduleRecommended" x-cloak class="mb-3 px-3 py-2 bg-amber-50 dark:bg-amber-900/30 border border-amber-300 dark:border-amber-700 rounded-lg">
                                <p class="text-xs font-semibold text-amber-800 dark:text-amber-200">HS 2402.x is a 3rd Schedule item — tax should be 18% of retail/MRP.</p>
                                <p class="mt-1 text-xs text-amber-700 dark:text-amber-300" x-show="item.schedule_type === '3rd_schedule'">3rd Schedule is selected. Please confirm the retail/MRP below.</p>
                                <p class="mt-1 text-xs text-amber-700 dark:text-amber-300" x-show="item.schedule_type === 'standard'">This line is using Standard Rate by your choice.</p>
                                <div class="mt-2 flex flex-wrap gap-2">
                                    <button type="button" x-show="item.schedule_type !== '3rd_schedule'" @click="useRecommendedThirdSchedule(index)" class="px-2 py-1 rounded border border-amber-500 text-xs font-semibold text-amber-800 dark:text-amber-200 hover:bg-amber-100 dark:hover:bg-amber-900/50">Switch to 3rd Schedule</button>
                                    <button type="button" x-show="item.schedule_type === '3rd_schedule'" @click="keepStandardRate(index)" class="px-2 py-1 rounded border border-amber-400 text-xs font-medium text-amber-700 dark:text-amber-300 hover:bg-amber-100 dark:hover:bg-amber-900/50">Use Standard Rate anyway</button>
                                </div>
                            </div>

                            <div x-show="item.hsLookupInfo" x-cloak class="mb-3 px-3 py-2 bg-blue-50 dark:bg-blue-900/30 border border-blue-200 dark:border-blue-700 rounded-lg">
                                <p class="text-xs text-blue-700 dark:text-blue-300" x-text="item.hsLookupInfo"></p>
                            </div>

                            <div x-show="item.hsUnmapped" x-cloak class="mb-3 px-3 py-2 bg-yellow-50 dark:bg-yellow-900/30 border border-yellow-300 dark:border-yellow-700 rounded-lg flex items-center space-x-2">
                                <svg class="w-4 h-4 text-yellow-600 dark:text-yellow-400 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L4.082 16.5c-.77.833.192 2.5 1.732 2.5z" /></svg>
                                <p class="text-xs font-medium text-yellow-700 dark:text-yellow-300">HS mapping incomplete. Please verify compliance.</p>
                            </div>

                            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-5 gap-3">
                                <div>
                                    <input type="hidden" :name="'items['+index+'][product_id]'" :value="item.product_id || ''">
                                    <input type="hidden" :name="'items['+index+'][invoice_item_id]'" :value="item.invoice_item_id || ''">
                                    <input type="hidden" :name="'items['+index+'][source_invoice_item_id]'" :value="item.source_invoice_item_id || ''">
                                    <label x-show="item.selling_packing_id" class="text-xs flex gap-2 mb-1"><input type="checkbox" :name="'items['+index+'][price_includes_tax]'" value="1" x-model="item.price_includes_tax" @change="calcTax(index)">Selling rate includes sales tax</label>
                                    <label class="block text-xs font-medium mb-1" x-show="(item.packings || []).length">Sell By
                                        <select :name="'items['+index+'][selling_packing_id]'" x-model="item.selling_packing_id" @change="selectPacking(index)" class="block w-full rounded-lg dark:bg-gray-700">
                                            <option value="">Base UOM</option>
                                            <template x-for="pack in (item.packings || [])" :key="pack.id"><option :value="pack.id" x-text="pack.label"></option></template>
                                        </select>
                                    </label>
                                    <p class="text-xs text-gray-500" x-show="item.selling_packing_id" x-text="packingQuantity(index)"></p>
                                    <p class="text-xs text-gray-500" x-show="item.packing_history" x-text="item.packing_history ? 'Original packing: '+item.packing_history.selling_quantity+' '+item.packing_history.label+'; fields below use base UOM.' : ''"></p>
                                    <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Description</label>
                                    <input type="text" :name="'items[' + index + '][description]'" x-model="item.description" required class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm text-sm focus:ring-emerald-500 focus:border-emerald-500">
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">UOM</label>
                                    <select :name="'items[' + index + '][default_uom]'" x-model="item.default_uom"
                                        class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm text-sm focus:ring-emerald-500 focus:border-emerald-500">
                                        <option value="Numbers, pieces, units">Numbers, pieces, units</option>
                                        <option value="KG">KG</option><option value="Liter">Liter</option><option value="Pcs">Pcs</option>
                                        <option value="Kilograms">Kilograms</option>
                                        <option value="Liters">Liters</option>
                                        <option value="Meters">Meters</option>
                                        <option value="Square meters">Square meters</option>
                                        <option value="Cubic meters">Cubic meters</option>
                                        <option value="Packs">Packs</option>
                                        <option value="Dozens">Dozens</option>
                                        <option value="Tons">Tons</option>
                                        <option value="Thousand Unit">Thousand Unit</option>
                                        <option value="Others">Others</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Quantity</label>
                                    <input type="number" step="0.01" :name="'items[' + index + '][quantity]'" x-model="item.quantity" @input="calcTax(index)" required class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm text-sm focus:ring-emerald-500 focus:border-emerald-500">
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Unit Price (PKR)</label>
                                    <input type="number" step="0.01" :name="'items[' + index + '][price]'" x-model="item.price" @input="calcTax(index)" required class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm text-sm focus:ring-emerald-500 focus:border-emerald-500">
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">MRP / Retail Price (PKR)</label>
                                    <p x-show="diSpecialTax.getRule(item)?.retail" x-cloak class="mb-1 text-xs text-gray-600 dark:text-gray-300">Enter the printed retail price for the selected selling unit.</p>
                                    <input type="number" step="0.01" :min="tradeDiscount(item) > 0 && item.schedule_type === '3rd_schedule' ? 0.01 : 0" :name="'items[' + index + '][mrp]'" x-model="item.mrp" @input="item.mrpManual = true; calcTax(index)" :required="!!diSpecialTax.getRule(item)?.retail || (tradeDiscount(item) > 0 && item.schedule_type === '3rd_schedule')" :readonly="!!diSpecialTax.getRule(item) && !diSpecialTax.getRule(item).retail" placeholder="0.00"
                                        class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm text-sm focus:ring-emerald-500 focus:border-emerald-500">
                                </div>
                            </div>
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-3 mt-3" x-show="item.show_st_withheld || item.show_petroleum_levy" x-cloak>
                                <div x-show="item.show_st_withheld">
                                    <label class="flex items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
                                        <input type="checkbox" :name="'items[' + index + '][st_withheld_at_source]'" x-model="item.st_withheld_at_source" value="1"
                                            class="rounded border-gray-300 text-emerald-600 focus:ring-emerald-500">
                                        ST Withheld at Source
                                    </label>
                                    <input type="number" step="0.01" min="0.01" :name="'items[' + index + '][st_withheld_amount]'" x-model="item.st_withheld_amount"
                                        x-show="item.st_withheld_at_source" :disabled="!item.st_withheld_at_source" :required="item.st_withheld_at_source"
                                        placeholder="Actual withheld amount (PKR)" aria-label="Sales tax withheld amount in PKR"
                                        class="mt-2 w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 text-sm">
                                </div>
                                <div x-show="item.show_petroleum_levy">
                                    <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Petroleum Levy (PKR)</label>
                                    <input type="number" step="0.01" min="0" :name="'items[' + index + '][petroleum_levy]'" x-model="item.petroleum_levy" placeholder="0.00"
                                        class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm text-sm focus:ring-emerald-500 focus:border-emerald-500">
                                </div>
                            </div>
                            @include('invoice.partials.trade-discount-input')
                            <input type="hidden" :name="'items[' + index + '][tax]'" :value="item.tax">
                            <input type="hidden" :name="'items[' + index + '][further_tax]'" :value="item.further_tax">
                            <div class="mt-2 flex justify-between text-sm text-gray-500 dark:text-gray-400">
                                <span><span x-text="tradeDiscount(item) > 0 ? 'Net value' : 'Subtotal'"></span>: <span class="font-medium text-gray-800 dark:text-gray-100" x-text="'PKR ' + itemSubtotal(index)"></span></span>
                                <span>Tax (<span x-text="item.tax_rate"></span>%): <span class="font-medium text-gray-800 dark:text-gray-100" x-text="'PKR ' + parseFloat(item.tax || 0).toFixed(2)"></span></span>
                                <span x-show="applyFurtherTax" x-cloak class="text-orange-600">Further Tax (4%): <span class="font-medium" x-text="'PKR ' + parseFloat(item.further_tax || 0).toFixed(2)"></span></span>
                                <span>Line Total: <span class="font-medium text-gray-800 dark:text-gray-100" x-text="'PKR ' + itemTotal(index)"></span></span>
                            </div>
                            <div class="mt-1 text-xs text-gray-400 dark:text-gray-500">
                                <span x-show="tradeDiscount(item) === 0" x-text="'FBR Value (qty × price): PKR ' + itemSubtotal(index) + ' | FBR Tax (value × ' + item.tax_rate + '%): PKR ' + parseFloat(item.tax || 0).toFixed(2)"></span>
                                <span x-show="tradeDiscount(item) > 0 && item.schedule_type === '3rd_schedule'">Sales tax is based on the retail price (MRP).</span>
                            </div>
                        </div>
                    </template>

                    <div class="mt-4 p-4 bg-gray-50 dark:bg-gray-800 rounded-lg space-y-2">
                        <div class="flex justify-between items-center text-sm text-gray-600 dark:text-gray-400">
                            <span x-text="hasTradeDiscount() ? 'Net Value Excl. ST' : 'Value Excl. ST'">Value Excl. ST</span>
                            <span class="font-medium" x-text="'PKR ' + totalExclST()"></span>
                        </div>
                        <div class="flex justify-between items-center text-sm text-gray-600 dark:text-gray-400">
                            <span>Total Sales Tax</span>
                            <span class="font-medium" x-text="'PKR ' + totalSalesTax()"></span>
                        </div>
                        <div x-show="Number(totalFederalExcise()) > 0" x-cloak class="flex justify-between items-center text-sm text-gray-600 dark:text-gray-400">
                            <span>Federal Excise Duty</span>
                            <span class="font-medium" x-text="'PKR ' + totalFederalExcise()"></span>
                        </div>
                        <div x-show="applyFurtherTax" x-cloak class="flex justify-between items-center text-sm text-orange-600 dark:text-orange-400">
                            <span>Further Tax (4%)</span>
                            <span class="font-medium" x-text="'PKR ' + totalFurtherTax()"></span>
                        </div>
                        <div class="flex justify-between items-center text-sm font-semibold text-gray-700 dark:text-gray-300 border-t border-gray-200 dark:border-gray-600 pt-2">
                            <span>Grand Total</span>
                            <span class="text-lg text-emerald-600" x-text="'PKR ' + grandTotal()"></span>
                        </div>
                    </div>
                </div>

                <p x-show="hasTradeDiscount()" x-cloak class="text-sm text-amber-800 dark:text-amber-300">
                    Invoices with a trade discount can be saved as drafts. FBR submission is on hold pending discount verification.
                </p>

                <div class="premium-card p-6">
                    <div class="flex items-center justify-between mb-4">
                        <h3 class="text-sm font-extrabold text-gray-900 dark:text-white uppercase tracking-wider">Live Compliance Check</h3>
                        <button type="button" @click="checkCompliance()" :disabled="complianceLoading" class="inline-flex items-center px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm font-medium hover:bg-indigo-700 transition disabled:opacity-50">
                            <svg x-show="complianceLoading" class="animate-spin -ml-1 mr-2 h-4 w-4 text-white" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg>
                            Check Compliance
                        </button>
                    </div>

                    <div x-show="complianceResult" x-cloak class="space-y-4">
                        <div class="flex items-center justify-between p-4 rounded-lg" :class="complianceResult?.badge?.bg">
                            <div class="flex items-center space-x-3">
                                <span class="text-2xl font-bold" :class="complianceResult?.badge?.text" x-text="complianceResult?.score"></span>
                                <span class="text-sm font-medium" :class="complianceResult?.badge?.text">Compliance Score</span>
                            </div>
                            <span class="inline-flex px-3 py-1 rounded-full text-xs font-bold" :class="complianceResult?.badge?.bg + ' ' + complianceResult?.badge?.text" x-text="complianceResult?.risk_level"></span>
                        </div>

                        <template x-if="complianceResult?.flags">
                            <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
                                <template x-for="(flagged, flagName) in complianceResult.flags" :key="flagName">
                                    <div class="p-3 rounded-lg border" :class="flagged ? 'bg-red-50 border-red-200' : 'bg-green-50 border-green-200'">
                                        <p class="text-xs font-medium" :class="flagged ? 'text-red-700' : 'text-green-700'" x-text="flagName.replace('_', ' ')"></p>
                                        <p class="text-sm font-bold" :class="flagged ? 'text-red-800' : 'text-green-800'" x-text="flagged ? 'FLAGGED' : 'OK'"></p>
                                    </div>
                                </template>
                            </div>
                        </template>

                        <template x-if="complianceResult?.details && Object.keys(complianceResult.details).length > 0">
                            <div class="bg-yellow-50 border border-yellow-200 rounded-lg p-4">
                                <h4 class="text-sm font-semibold text-yellow-800 mb-2">Warnings</h4>
                                <template x-for="(detail, key) in complianceResult.details" :key="key">
                                    <p class="text-sm text-yellow-700" x-text="typeof detail === 'string' ? detail : JSON.stringify(detail)"></p>
                                </template>
                            </div>
                        </template>
                    </div>

                    <p x-show="!complianceResult && !complianceLoading" class="text-sm text-gray-400 dark:text-gray-500">Click "Check Compliance" to preview compliance status before submitting.</p>
                </div>

                <div class="flex justify-end space-x-3">
                    <a href="/invoice/{{ $invoice->id }}" class="px-6 py-2.5 border border-gray-300 dark:border-gray-600 rounded-lg text-gray-700 dark:text-gray-300 font-medium hover:bg-gray-50 dark:hover:bg-gray-800 dark:bg-gray-800 dark:hover:bg-gray-700 transition">Cancel</a>
                    <button type="submit" class="px-6 py-2.5 bg-emerald-600 text-white rounded-lg font-medium hover:bg-emerald-700 transition">Update Invoice</button>
                </div>
            </form>
        </div>
    </div>

    <div x-data="{ get form() { return Alpine.$data(document.querySelector('form[x-data]')) } }"
         class="fixed bottom-0 left-0 right-0 z-40 bg-white dark:bg-gray-900 border-t border-gray-200 dark:border-gray-800 shadow-sm">
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-3">
            <div class="flex flex-wrap items-center justify-between gap-3 text-sm">
                <div class="flex items-center space-x-6">
                    <div>
                        <span class="text-gray-500 dark:text-gray-400">Value Excl. ST:</span>
                        <span class="font-semibold text-gray-800 dark:text-gray-100 ml-1" x-text="'PKR ' + form.totalExclST()"></span>
                    </div>
                    <div>
                        <span class="text-gray-500 dark:text-gray-400">Tax:</span>
                        <span class="font-semibold text-gray-800 dark:text-gray-100 ml-1" x-text="'PKR ' + form.totalSalesTax()"></span>
                    </div>
                    <div x-show="form.applyFurtherTax" x-cloak>
                        <span class="text-orange-500 dark:text-orange-400">F.Tax:</span>
                        <span class="font-semibold text-orange-600 dark:text-orange-400 ml-1" x-text="'PKR ' + form.totalFurtherTax()"></span>
                    </div>
                </div>
                <div class="flex items-center space-x-2">
                    <span class="text-gray-500 dark:text-gray-400">Net Receivable:</span>
                    <span class="font-bold text-lg text-emerald-600 dark:text-emerald-400" x-text="'PKR ' + form.netReceivable()"></span>
                </div>
            </div>
        </div>
    </div>

    <script>
        function invoiceEditForm() {
            const companyStandardRate = {{ $standardTaxRate ?? 18 }};
            const defaultTaxRates = {
                standard: companyStandardRate, reduced: 10, '3rd_schedule': 17, exempt: 0, zero_rated: 0, fed_services: 16, services: {{ $servicesTaxRate ?? 16 }}
            };
            // Plain Services (SN019): default rate follows the SUPPLIER province — branch province wins over company province.
            const companyServicesRate = {{ $servicesTaxRate ?? 16 }};
            const branchServicesRates = {!! json_encode($branchServicesRates ?? []) !!};

            const scheduleHints = {
                standard: 'Standard Rate: No SRO, Serial, or MRP required.',
                '3rd_schedule_standard': '3rd Schedule (' + companyStandardRate + '%+): Only MRP/Retail Price required.',
                '3rd_schedule_reduced': '3rd Schedule (reduced rate): SRO, Serial No, and Fixed/Notified Value all required.',
                exempt: 'Exempt: SRO Schedule No required (Serial No not needed).',
                zero_rated: 'Zero Rated: SRO and Serial are optional.',
                reduced: 'Reduced Rate: SRO and Serial No required.',
                fed_services: 'Services (FED in ST Mode): FBR only accepts a 16% tax rate for this sale type (scenario SN018) — other rates are rejected.',
                services: 'Services: plain services sale type (scenario SN019). Defaulted to your province\'s services rate ({{ $servicesTaxRate ?? 16 }}%) — Punjab 16%, Sindh/KP/Balochistan/Islamabad 15%. Adjust if needed.',
            };

            function detectRegType(ntn, cnic) {
                if (ntn) {
                    let clean = ntn.replace(/[^0-9]/g, '');
                    if (clean.length >= 7) return 'Registered';
                }
                if (cnic) {
                    let clean = cnic.replace(/[^0-9]/g, '');
                    if (clean.length >= 13) return 'Registered';
                }
                return 'Unregistered';
            }

            function getScheduleRules(scheduleType, taxRate) {
                switch (scheduleType) {
                    case 'standard':
                        return { requires_sro: false, requires_serial: false, requires_mrp: false, optional_sro: false, optional_serial: false, hint: scheduleHints.standard };
                    case '3rd_schedule':
                        if (parseFloat(taxRate) >= companyStandardRate) {
                            return { requires_sro: false, requires_serial: false, requires_mrp: true, optional_sro: false, optional_serial: false, hint: scheduleHints['3rd_schedule_standard'] };
                        }
                        return { requires_sro: true, requires_serial: true, requires_mrp: true, optional_sro: false, optional_serial: false, hint: scheduleHints['3rd_schedule_reduced'] };
                    case 'exempt':
                        return { requires_sro: true, requires_serial: false, requires_mrp: false, optional_sro: false, optional_serial: false, hint: scheduleHints.exempt };
                    case 'zero_rated':
                        return { requires_sro: false, requires_serial: false, requires_mrp: false, optional_sro: true, optional_serial: true, hint: scheduleHints.zero_rated };
                    case 'reduced':
                        return { requires_sro: true, requires_serial: true, requires_mrp: false, optional_sro: false, optional_serial: false, hint: scheduleHints.reduced };
                    case 'fed_services':
                        return { requires_sro: false, requires_serial: false, requires_mrp: false, optional_sro: false, optional_serial: false, hint: scheduleHints.fed_services };
                    case 'services':
                        return { requires_sro: false, requires_serial: false, requires_mrp: false, optional_sro: true, optional_serial: true, hint: scheduleHints.services };
                    default:
                        return { requires_sro: false, requires_serial: false, requires_mrp: false, optional_sro: false, optional_serial: false, hint: '' };
                }
            }

            return {
                init() {
                    window.invoiceFormInstance = this;
                    // Pre-selected branch decides the supplier province → services (SN019) default rate.
                    const branchSel = document.getElementById('branch_id_select');
                    this.referenceBranchId = branchSel?.value || '';
                    if (branchSel && branchSel.value) defaultTaxRates.services = branchServicesRates[branchSel.value] ?? companyServicesRate;
                    const oldItems = Object.values(@js(old('items', [])));
                    if (oldItems.length && (oldItems.some(row => Number(row.discount || 0) !== 0) || this.hasTradeDiscount())) {
                        const currentItems = this.items;
                        this.items = oldItems.map(row => ({
                            packings: [], productResults: [], showDropdown: false,
                            ...currentItems.find(item => String(item.invoice_item_id) === String(row.invoice_item_id)),
                            ...row, discountMode: 'amount', discountInput: row.discount ?? '',
                            mrpManual: Number(row.mrp || 0) > 0,
                            price_includes_tax: Boolean(row.price_includes_tax),
                        }));
                        this.applyFurtherTax = this.items.some(row => Number(row.further_tax || 0) > 0);
                        this.items.forEach((row, index) => this.calcTax(index));
                    }
                },
                // Branch change → supplier province change → services default rate change (SN019).
                referenceBranchId: '',
                onBranchChange(branchId) {
                    this.referenceBranchId = branchId;
                    const rate = branchServicesRates[branchId] ?? companyServicesRate;
                    defaultTaxRates.services = rate;
                    this.items.forEach((item, idx) => {
                        if (item.schedule_type === 'services' && !item.di_tax_profile_revision) {
                            item.tax_rate = rate;
                            this.calcTax(idx);
                        }
                    });
                },
                buyer_name: @js($invoice->buyer_name),
                buyer_ntn: @js($invoice->buyer_ntn),
                buyer_cnic: @js($invoice->buyer_cnic ?? ''),
                buyer_reg_type: @js($invoice->buyer_registration_type ?? 'Unregistered'),
                buyer_address: @js($invoice->buyer_address ?? ''),
                document_type: @js(old('document_type', $invoice->document_type ?? 'Sale Invoice')),
                reference_invoice_number: @js(old('reference_invoice_number', $invoice->reference_invoice_number ?? '')),
                destination_province: @js($invoice->destination_province ?? ''),
                invoice_date: @js(old('invoice_date', $invoice->invoice_date ? \Illuminate\Support\Carbon::parse($invoice->invoice_date)->toDateString() : now()->toDateString())),
                items: {!! json_encode($invoice->items->map(function($i) use ($standardTaxRate) {
                    $scheduleType = $i->schedule_type ?? 'standard';
                    $defaultRate = $standardTaxRate ?? 18;
                    $taxRate = $i->tax_rate ?? (($i->price * $i->quantity) > 0 ? round(($i->tax / ($i->price * $i->quantity)) * 100, 2) : $defaultRate);
                    $rules = \App\Services\ScheduleEngine::resolveValidationRules($scheduleType, $taxRate, $defaultRate);
                    return [
                        'product_id' => $i->inventory_snapshot['product_id'] ?? $i->selling_snapshot['product_id'] ?? '',
                        'selling_packing_id' => '', 'price_includes_tax' => false, 'source_invoice_item_id' => $i->inventory_snapshot['source_invoice_item_id'] ?? $i->selling_snapshot['source_invoice_item_id'] ?? '', 'packings' => [], 'base_price' => $i->price, 'base_mrp' => $i->mrp,
                        'invoice_item_id' => $i->id,
                        'packing_history' => $i->selling_snapshot,
                        'hs_code' => $i->hs_code,
                        'pct_code' => $i->pct_code ?? '',
                        'description' => $i->description,
                        'quantity' => $i->quantity,
                        'price' => $i->price,
                        'discountMode' => 'amount',
                        'discountInput' => $i->discount > 0 ? $i->discount : '',
                        'tax_rate' => $taxRate,
                        'tax' => $i->tax,
                        'schedule_type' => $scheduleType,
                        'sro_schedule_no' => $i->sro_schedule_no ?? '',
                        'fbr_reference_checked' => (bool) $i->fbr_reference_checked,
                        'serial_no' => $i->serial_no ?? '',
                        'mrp' => $i->mrp ?? '',
                        'mrpManual' => true,
                        'default_uom' => $i->default_uom ?? 'Numbers, pieces, units',
                        'st_withheld_at_source' => (bool)($i->st_withheld_at_source ?? false),
                        'st_withheld_amount' => $i->st_withheld_amount ?? '',
                        'petroleum_levy' => $i->petroleum_levy ?? '',
                        'show_st_withheld' => (bool)($i->st_withheld_at_source ?? false),
                        'show_petroleum_levy' => !empty($i->petroleum_levy),
                        'requires_sro' => $rules['requires_sro'],
                        'requires_serial' => $rules['requires_serial'],
                        'requires_mrp' => $rules['requires_mrp'],
                        'optional_sro' => in_array($scheduleType, ['zero_rated', 'services'], true),
                        'optional_serial' => in_array($scheduleType, ['zero_rated', 'services'], true),
                        'schedule_hint' => '',
                        'productSearch' => '',
                        'showDropdown' => false,
                        'productResults' => [],
                        'hsLookupInfo' => '',
                        'hsUnmapped' => false,
                        'thirdScheduleRecommended' => (bool) \App\Services\ScheduleEngine::thirdScheduleRecommendation($i->hs_code),
                        'thirdScheduleTaxRate' => 18,
                        'thirdScheduleOverrideAcknowledged' => $scheduleType === 'standard',
                        'further_tax' => $i->further_tax ?? 0,
                    ];
                })) !!},
                applyFurtherTax: {!! json_encode($invoice->items->contains(fn($i) => ($i->further_tax ?? 0) > 0)) !!},
                customerSearch: '',
                customerResults: [],
                showCustomerDropdown: false,
                selectedCustomerId: null,
                complianceResult: null,
                complianceLoading: false,
                scheduleError: '',

                get buyerRegType() {
                    if (this.buyer_reg_type) return this.buyer_reg_type;
                    return 'Unregistered';
                },

                applyScheduleRules(item) {
                    const special = window.diSpecialTax.getRule(item);
                    if (special) {
                        item.tax_rate = special.percentage;
                    }
                    let rules = getScheduleRules(item.schedule_type, item.tax_rate);
                    item.requires_sro = rules.requires_sro;
                    item.requires_serial = rules.requires_serial;
                    item.requires_mrp = rules.requires_mrp;
                    item.optional_sro = rules.optional_sro;
                    item.optional_serial = rules.optional_serial;
                    item.schedule_hint = rules.hint;
                },

                addItem() {
                    let item = {
                        product_id: '', selling_packing_id: '', price_includes_tax: false, source_invoice_item_id: '', packings: [], base_price: 0, base_mrp: 0, hs_code: '', pct_code: '', description: '',
                        quantity: 1, price: 0, discountMode: 'amount', discountInput: '', tax_rate: companyStandardRate, tax: 0,
                        schedule_type: 'standard', sro_schedule_no: '', serial_no: '', mrp: '', mrpManual: false,
                        default_uom: 'Numbers, pieces, units',
                        st_withheld_at_source: false, st_withheld_amount: '', petroleum_levy: '',
                        show_st_withheld: false, show_petroleum_levy: false,
                        requires_sro: false, requires_serial: false, requires_mrp: false,
                        optional_sro: false, optional_serial: false, schedule_hint: '',
                        productSearch: '', showDropdown: false, productResults: [], hsLookupInfo: '', hsUnmapped: false,
                        thirdScheduleRecommended: false, thirdScheduleTaxRate: 18, thirdScheduleOverrideAcknowledged: false,
                        further_tax: 0
                    };
                    if (this.items.length > 0) {
                        item.schedule_type = this.items[0].schedule_type;
                        item.tax_rate = defaultTaxRates[item.schedule_type] ?? companyStandardRate;
                    }
                    this.applyScheduleRules(item);
                    this.items.push(item);
                },
                removeItem(index) { this.items.splice(index, 1); this.validateMixedSchedules(); },

                onScheduleChange(index) {
                    let item = this.items[index];
                    if (item.thirdScheduleRecommended) {
                        item.thirdScheduleOverrideAcknowledged = item.schedule_type === 'standard';
                    }
                    item.tax_rate = defaultTaxRates[item.schedule_type] ?? companyStandardRate;
                    const special = window.diSpecialTax.getRule(item);
                    if (special) {
                        item.default_uom = 'Kilograms';
                        item.sro_schedule_no = special.schedule;
                        item.serial_no = special.serial;
                        item.mrp = '';
                        item.mrpManual = true;
                        item.petroleum_levy = '';
                        item.show_petroleum_levy = false;
                    }
                    this.applyScheduleRules(item);
                    this.calcTax(index);
                    this.validateMixedSchedules();
                },

                useRecommendedThirdSchedule(index) {
                    let item = this.items[index];
                    item.schedule_type = '3rd_schedule';
                    item.tax_rate = item.thirdScheduleTaxRate || 18;
                    item.thirdScheduleOverrideAcknowledged = false;
                    this.applyScheduleRules(item);
                    this.calcTax(index);
                    this.validateMixedSchedules();
                },

                keepStandardRate(index) {
                    let item = this.items[index];
                    item.schedule_type = 'standard';
                    item.tax_rate = companyStandardRate;
                    item.thirdScheduleOverrideAcknowledged = true;
                    this.applyScheduleRules(item);
                    this.calcTax(index);
                    this.validateMixedSchedules();
                },

                validateMixedSchedules() {
                    let types = [...new Set(this.items.map(i => i.schedule_type))];
                    if (types.length > 1) {
                        let labels = types.map(t => {
                            let map = { standard: 'Standard', reduced: 'Reduced', '3rd_schedule': '3rd Schedule', exempt: 'Exempt', zero_rated: 'Zero Rated', fed_services: 'Services (FED in ST Mode)', services: 'Services' };
                            return map[t] || t;
                        });
                        this.scheduleError = 'Warning: Mixed schedule types detected (' + labels.join(', ') + '). All items should use the same schedule type.';
                    } else {
                        this.scheduleError = '';
                    }
                },

                async lookupHsCode(index, forceProductLookup = false) {
                    let item = this.items[index];
                    if (!item.hs_code || item.hs_code.length < 4) return;
                    if (item.product_id && !forceProductLookup) return;
                    const lookupHs = item.hs_code;
                    const lookupProduct = item.product_id;
                    try {
                        let res = await fetch('/api/hs-lookup?hs_code=' + encodeURIComponent(item.hs_code));
                        let data = await res.json();
                        if (item.hs_code !== lookupHs || item.product_id !== lookupProduct) return;
                        if (item.di_tax_profile_revision) {
                            item.show_st_withheld = !!data.st_withheld_applicable;
                            item.show_petroleum_levy = !!data.petroleum_levy_applicable;
                            if (!item.show_st_withheld) item.st_withheld_at_source = false;
                            if (!item.show_petroleum_levy) item.petroleum_levy = '';
                            return;
                        }
                        item.hsUnmapped = !!data.hs_unmapped;
                        if (data && data.pct_code) {
                            item.pct_code = data.pct_code;
                            item.thirdScheduleRecommended = !!data.third_schedule_recommended;
                            item.thirdScheduleTaxRate = (parseFloat(data.tax_rate) || 18);
                            const keepChosenStandard = item.thirdScheduleRecommended && item.thirdScheduleOverrideAcknowledged && item.schedule_type === 'standard';
                            const special = window.diSpecialTax.getRule(item);
                            if (!keepChosenStandard && !special) {
                                item.schedule_type = data.schedule_type;
                                item.tax_rate = (parseFloat(data.tax_rate) || 0);
                            }
                            if (data.default_uom && !special) item.default_uom = data.default_uom;
                            item.show_st_withheld = !!data.st_withheld_applicable;
                            item.show_petroleum_levy = !!data.petroleum_levy_applicable;
                            if (!item.show_st_withheld) item.st_withheld_at_source = false;
                            if (!item.show_petroleum_levy) item.petroleum_levy = '';
                            if (!item.fbr_reference_checked && data.default_sro_number && !item.sro_schedule_no) item.sro_schedule_no = data.default_sro_number;
                            if (!item.fbr_reference_checked && data.default_serial_no && !item.serial_no) item.serial_no = data.default_serial_no;
                            this.applyScheduleRules(item);
                            let sourceLabel = data.source === 'hs_master_global' ? 'Intelligence' : 'Auto-detected';
                            item.hsLookupInfo = sourceLabel + ': PCT ' + data.pct_code + ' | Schedule: ' + data.schedule_type + ' | Tax: ' + data.tax_rate + '%';
                            if (data.confidence_score !== undefined) item.hsLookupInfo += ' | Confidence: ' + data.confidence_score + '%';
                            this.calcTax(index);
                            this.validateMixedSchedules();
                        } else {
                            item.hsLookupInfo = '';
                        }
                    } catch(e) { item.hsLookupInfo = ''; item.hsUnmapped = false; }
                },

                @include('invoice.partials.trade-discount-methods')
                calcTax(index) {
                    let item = this.items[index];
                    let unitPrice = this.effectivePrice(item);
                    let qty = Number(parseFloat(item.quantity || 0).toFixed(4));
                    const special = window.diSpecialTax.getRule(item);
                    const grossSubtotal = special ? window.diSpecialTax.round(unitPrice * qty, 2) : Number((unitPrice * qty).toFixed(2));
                    const subtotal = this.discountedSubtotal(item, grossSubtotal);
                    const discountedMrpSale = this.tradeDiscount(item) > 0 && item.schedule_type === '3rd_schedule';
                    if (!special && !item.mrpManual && unitPrice > 0) item.mrp = discountedMrpSale ? '' : unitPrice.toFixed(2);
                    let taxBase = item.schedule_type === '3rd_schedule' && parseFloat(item.mrp || 0) > 0
                        ? Number((parseFloat(item.mrp) * qty).toFixed(2)) : (discountedMrpSale ? 0 : subtotal);
                    const salesTax = (parseFloat(item.tax_rate || 0) / 100) * taxBase;
                    item.tax = special ? window.diSpecialTax.salesTax(item, subtotal)
                        : (this.tradeDiscount(item) > 0 ? window.diSpecialTax.round(salesTax, 2) : Number(salesTax.toFixed(2)));
                    if (this.applyFurtherTax) {
                        item.further_tax = this.tradeDiscount(item) > 0 ? window.diSpecialTax.round(subtotal * 0.04, 2) : Number((subtotal * 0.04).toFixed(2));
                    } else {
                        item.further_tax = 0;
                    }
                    this.applyScheduleRules(item);
                },
                itemSubtotal(index) {
                    let item = this.items[index];
                    return this.discountedSubtotal(item, this.effectivePrice(item) * parseFloat(item.quantity || 0)).toFixed(2);
                },
                itemTotal(index) {
                    let item = this.items[index];
                    const subtotal = this.discountedSubtotal(item, this.effectivePrice(item) * parseFloat(item.quantity || 0));
                    return (subtotal + parseFloat(item.tax || 0) + window.diSpecialTax.excise(item) + parseFloat(item.further_tax || 0)).toFixed(2);
                },
                onDocTypeChange() {
                    this.items.forEach((item, index) => {
                        if (Number(item.discountInput || 0) > 0) this.calcTax(index);
                    });
                },

                totalExclST() {
                    return this.items.reduce((total, item) => {
                        const net = this.effectivePrice(item) * Number(parseFloat(item.quantity || 0).toFixed(4));
                        const grossSubtotal = window.diSpecialTax.getRule(item) ? window.diSpecialTax.round(net, 2) : Number(net.toFixed(2));
                        return total + this.discountedSubtotal(item, grossSubtotal);
                    }, 0).toFixed(2);
                },
                totalSalesTax() {
                    return this.items.reduce((total, item) => {
                        return total + parseFloat(item.tax || 0);
                    }, 0).toFixed(2);
                },
                totalFederalExcise() {
                    return this.items.reduce((total, item) => total + window.diSpecialTax.excise(item), 0).toFixed(2);
                },
                totalFurtherTax() {
                    return this.items.reduce((total, item) => total + parseFloat(item.further_tax || 0), 0).toFixed(2);
                },
                recalcAllFurtherTax() {
                    this.items.forEach((item) => {
                        const subtotal = this.discountedSubtotal(item, this.effectivePrice(item) * parseFloat(item.quantity || 0));
                        if (this.applyFurtherTax) {
                            item.further_tax = this.tradeDiscount(item) > 0 ? window.diSpecialTax.round(subtotal * 0.04, 2) : Number((subtotal * 0.04).toFixed(2));
                        } else {
                            item.further_tax = 0;
                        }
                    });
                },
                grandTotal() {
                    return (parseFloat(this.totalExclST()) + parseFloat(this.totalSalesTax()) + parseFloat(this.totalFurtherTax()) + parseFloat(this.totalFederalExcise())).toFixed(2);
                },
                whtAmount() {
                    return '0.00';
                },
                netReceivable() {
                    return this.grandTotal();
                },

                async searchCustomers() {
                    let q = this.customerSearch || '';
                    if (q.length < 1) { this.showCustomerDropdown = false; return; }
                    try {
                        let res = await fetch('/api/customer-profiles/search?q=' + encodeURIComponent(q));
                        this.customerResults = await res.json();
                        this.showCustomerDropdown = true;
                    } catch(e) { this.showCustomerDropdown = false; }
                },

                selectCustomer(customer) {
                    this.selectedCustomerId = customer.id;
                    this.buyer_name = customer.name || '';
                    this.buyer_ntn = customer.ntn || '';
                    this.buyer_cnic = customer.cnic || '';
                    this.buyer_address = customer.address || '';
                    this.buyer_reg_type = customer.registration_type || 'Unregistered';
                    this.customerSearch = customer.name;
                    this.showCustomerDropdown = false;
                },

                clearCustomer() {
                    this.selectedCustomerId = null;
                    this.customerSearch = '';
                    this.buyer_name = '';
                    this.buyer_ntn = '';
                    this.buyer_cnic = '';
                    this.buyer_address = '';
                    this.customerResults = [];
                },

                async searchProducts(index) {
                    let item = this.items[index];
                    let q = item.productSearch || '';
                    if (q.length < 1) { item.showDropdown = false; return; }
                    try {
                        let res = await fetch('/api/products/search?q=' + encodeURIComponent(q));
                        item.productResults = await res.json();
                        item.showDropdown = true;
                    } catch(e) { item.showDropdown = false; }
                },

                effectivePrice(item) {
                    let rate = Number(item.price || 0);
                    if (!item.selling_packing_id || !item.price_includes_tax) return rate;
                    if (window.diSpecialTax.getRule(item)) return window.diSpecialTax.exclusivePrice(item, rate);
                    const taxRate = Number(item.tax_rate || 0) / 100;
                    if (item.schedule_type === '3rd_schedule') return Number((rate - Number(item.mrp || 0) * taxRate).toFixed(6));
                    if (['exempt', 'zero_rated'].includes(item.schedule_type)) return rate;
                    return Number((rate / (1 + taxRate)).toFixed(6));
                },
                selectPacking(index) {
                    const item = this.items[index];
                    const pack = (item.packings || []).find(p => p.id === item.selling_packing_id);
                    const factor = pack ? Number(pack.factor) : 1;
                    item.quantity = 1;
                    item.price = pack && pack.price ? Number(pack.price) : Number(item.base_price || 0) * factor;
                    item.mrp = Number(item.base_mrp || 0) * factor;
                    item.mrpManual = true;
                    this.calcTax(index);
                },
                packingQuantity(index) {
                    const item = this.items[index];
                    const pack = (item.packings || []).find(p => p.id === item.selling_packing_id);
                    return pack ? 'Reporting quantity: '+Number((Number(item.quantity || 0)*Number(pack.factor)).toFixed(4))+' '+item.default_uom : '';
                },
                async loadPackingReturn() {
                    try {
                        const response = await fetch('/invoices/return-items?reference='+encodeURIComponent(this.reference_invoice_number || ''), {headers:{Accept:'application/json'}});
                        const data = await response.json();
                        if (!response.ok) throw new Error(data.message || 'Original invoice could not be loaded.');
                        if (!data.items.length) throw new Error('No unreturned packing lines remain on this invoice.');
                        const defaults = this.items[0] || {};
                        this.items = data.items.map(row => ({...defaults, ...row, invoice_item_id:'', showDropdown:false, productSearch:row.description, packing_history:null}));
                        this.items.forEach((row,index) => this.calcTax(index));
                    } catch (error) { alert(error.message); }
                },
                selectProduct(index, product) {
                    let item = this.items[index];
                    item.source_invoice_item_id = '';
                    item.price_includes_tax = false;
                    item.product_id = product.id;
                    item.di_tax_profile_revision = product.di_tax_profile_revision || '';
                    item.fbr_reference_checked = Boolean(item.di_tax_profile_revision);
                    item.packings = product.selling_packings || [];
                    item.selling_packing_id = '';
                    item.packing_history = null;
                    item.base_price = product.default_price;
                    item.base_mrp = product.mrp || product.default_price;
                    item.hs_code = product.hs_code;
                    item.pct_code = product.pct_code || '';
                    item.description = product.name;
                    item.price = parseFloat(product.default_price);
                    item.schedule_type = product.schedule_type || 'standard';
                    item.tax_rate = parseFloat(product.default_tax_rate);
                    this.applyScheduleRules(item);
                    item.sro_schedule_no = product.sro_reference || '';
                    item.serial_no = product.serial_number || '';
                    if (product.mrp) {
                        item.mrp = product.mrp;
                        item.mrpManual = item.schedule_type === '3rd_schedule' || (parseFloat(product.mrp) !== parseFloat(product.default_price));
                    }
                    item.default_uom = this.mapUom(product.uom);
                    item.di_tax_profile_values = item.di_tax_profile_revision
                        ? JSON.stringify([item.hs_code, item.pct_code, item.default_uom, item.schedule_type, Number(item.tax_rate), item.sro_schedule_no, item.serial_no])
                        : '';
                    item.productSearch = product.name;
                    item.showDropdown = false;
                    item.hsLookupInfo = 'From product: ' + product.name + ' | Schedule: ' + item.schedule_type;
                    this.calcTax(index);
                    this.validateMixedSchedules();
                    this.lookupHsCode(index, true);
                    if (product.matched_packing_id) { item.selling_packing_id = product.matched_packing_id; this.selectPacking(index); }
                },

                mapUom(productUom) {
                    const shortMap = {
                        'PCS': 'Numbers, pieces, units',
                        'KG': 'Kilograms',
                        'LTR': 'Liters',
                        'MTR': 'Meters',
                        'SQM': 'Square meters',
                        'CBM': 'Cubic meters',
                        'PKT': 'Packs',
                        'DOZ': 'Dozens',
                        'SET': 'Others',
                    };
                    const validFull = ['Numbers, pieces, units','Kilograms','Liters','Meters','Square meters','Cubic meters','Packs','Dozens','Tons','Thousand Unit','Others'];
                    if (validFull.includes(productUom)) return productUom;
                    return shortMap[productUom] || 'Numbers, pieces, units';
                },

                async checkCompliance() {
                    this.complianceLoading = true;
                    this.complianceResult = null;
                    try {
                        let res = await fetch('/api/compliance/check', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, 'Accept': 'application/json' },
                            body: JSON.stringify({ buyer_name: this.buyer_name, buyer_ntn: this.buyer_ntn, items: this.itemsForChecks() })
                        });
                        this.complianceResult = await res.json();
                    } catch(e) { console.error(e); }
                    this.complianceLoading = false;
                }
            };
        }
    </script>

    @include('invoice.partials.dsi-sro-options')
    <div x-data="sroReferenceModal()" @open-sro-modal.window="openModal($event.detail.itemIndex)" x-cloak>
        <div x-show="isOpen" class="fixed inset-0 z-50 overflow-hidden" x-transition:enter="transition ease-out duration-300" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100" x-transition:leave="transition ease-in duration-200" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0">
            <div class="absolute inset-0 bg-black/50" @click="isOpen = false"></div>
            <div class="absolute inset-y-0 right-0 max-w-xl w-full" x-show="isOpen" x-transition:enter="transition ease-out duration-300" x-transition:enter-start="translate-x-full" x-transition:enter-end="translate-x-0" x-transition:leave="transition ease-in duration-200" x-transition:leave-start="translate-x-0" x-transition:leave-end="translate-x-full">
                <div class="h-full bg-white dark:bg-gray-800 shadow-xl flex flex-col">
                    <div class="px-5 py-4 border-b border-gray-200 dark:border-gray-700 flex items-center justify-between bg-emerald-50 dark:bg-emerald-900/20">
                        <div>
                            <h3 class="text-lg font-bold text-gray-800 dark:text-gray-100">SRO & Serial Reference</h3>
                            <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">Search and select SRO numbers for your invoice items</p>
                        </div>
                        <button @click="isOpen = false" class="text-gray-400 hover:text-gray-600 dark:text-gray-400 dark:hover:text-gray-300">
                            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" /></svg>
                        </button>
                    </div>
                    <div class="px-5 py-3 border-b border-gray-100 dark:border-gray-700">
                        <div class="flex gap-2">
                            <input type="text" x-model="searchQuery" @input.debounce.300ms="search()" placeholder="Search SRO, HS code, or description..."
                                class="flex-1 rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 text-sm focus:ring-emerald-500 focus:border-emerald-500">
                            <select x-model="scheduleFilter" @change="search()" class="rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 text-sm focus:ring-emerald-500 focus:border-emerald-500">
                                <option value="">All Types</option>
                                <option value="exempt">Exempt</option>
                                <option value="zero_rated">Zero Rated</option>
                                <option value="3rd_schedule">3rd Schedule</option>
                                <option value="reduced">Reduced</option>
                                <option value="standard">Standard</option>
                            </select>
                        </div>
                    </div>
                    <div class="flex border-b border-gray-200 dark:border-gray-700">
                        <button @click="activeTab = 'sro'" :class="activeTab === 'sro' ? 'border-emerald-500 text-emerald-600 dark:text-emerald-400' : 'border-transparent text-gray-500'" class="flex-1 px-4 py-2 text-sm font-medium border-b-2 transition">SRO Rules</button>
                        <button @click="activeTab = 'hs'" :class="activeTab === 'hs' ? 'border-emerald-500 text-emerald-600 dark:text-emerald-400' : 'border-transparent text-gray-500'" class="flex-1 px-4 py-2 text-sm font-medium border-b-2 transition">HS Requirements</button>
                    </div>
                    <div class="flex-1 overflow-y-auto px-5 py-3">
                        <div x-show="loading" class="flex items-center justify-center py-12">
                            <svg class="animate-spin h-6 w-6 text-emerald-500" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path></svg>
                        </div>
                        <div x-show="!loading && activeTab === 'sro'" class="space-y-2">
                            <template x-for="rule in sroResults" :key="rule.id">
                                <div @click="selectSro(rule)" class="p-3 rounded-lg border border-gray-200 dark:border-gray-600 hover:border-emerald-400 hover:bg-emerald-50 dark:hover:bg-emerald-900/20 cursor-pointer transition group">
                                    <div class="flex items-start justify-between">
                                        <div class="flex-1">
                                            <div class="flex items-center gap-2 mb-1">
                                                <span class="font-mono text-sm font-bold text-emerald-700 dark:text-emerald-400" x-text="rule.sro_number"></span>
                                                <span x-show="rule.serial_no" class="px-1.5 py-0.5 rounded bg-blue-100 dark:bg-blue-900/30 text-blue-700 dark:text-blue-400 text-xs font-mono" x-text="'Serial: ' + rule.serial_no"></span>
                                            </div>
                                            <p class="text-xs text-gray-600 dark:text-gray-300" x-text="rule.description"></p>
                                            <div class="flex items-center gap-2 mt-1.5">
                                                <span class="text-xs font-mono text-blue-600 dark:text-blue-400" x-text="'HS: ' + rule.hs_code"></span>
                                                <span class="px-1.5 py-0.5 rounded-full text-xs font-medium"
                                                    :class="{
                                                        'bg-green-100 text-green-800 dark:bg-green-900/30 dark:text-green-400': rule.schedule_type === 'exempt',
                                                        'bg-blue-100 text-blue-800 dark:bg-blue-900/30 dark:text-blue-400': rule.schedule_type === 'zero_rated',
                                                        'bg-purple-100 text-purple-800 dark:bg-purple-900/30 dark:text-purple-400': rule.schedule_type === '3rd_schedule',
                                                        'bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-400': rule.schedule_type === 'reduced',
                                                        'bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-300': rule.schedule_type === 'standard',
                                                    }" x-text="rule.schedule_type.replace('_', ' ')"></span>
                                                <span x-show="rule.concessionary_rate !== null" class="text-xs text-gray-500 dark:text-gray-400" x-text="rule.concessionary_rate + '%'"></span>
                                            </div>
                                        </div>
                                        <span class="text-xs text-emerald-600 dark:text-emerald-400 opacity-0 group-hover:opacity-100 transition font-medium">Use</span>
                                    </div>
                                </div>
                            </template>
                            <div x-show="sroResults.length === 0 && !loading" class="py-8 text-center text-gray-400 dark:text-gray-500">
                                <svg class="mx-auto h-8 w-8 mb-2" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" /></svg>
                                <p class="text-sm">Search for an SRO number, HS code, or product</p>
                            </div>
                        </div>
                        <div x-show="!loading && activeTab === 'hs'" class="space-y-2">
                            <template x-for="hs in hsResults" :key="hs.id">
                                <div @click="selectHs(hs)" class="p-3 rounded-lg border border-gray-200 dark:border-gray-600 hover:border-emerald-400 hover:bg-emerald-50 dark:hover:bg-emerald-900/20 cursor-pointer transition group">
                                    <div class="flex items-start justify-between">
                                        <div class="flex-1">
                                            <div class="flex items-center gap-2 mb-1">
                                                <span class="font-mono text-sm font-bold text-blue-600 dark:text-blue-400" x-text="hs.hs_code"></span>
                                                <span x-show="hs.sro_required" class="px-1.5 py-0.5 rounded-full bg-red-100 dark:bg-red-900/30 text-red-700 dark:text-red-400 text-xs font-medium">SRO Required</span>
                                            </div>
                                            <p class="text-xs text-gray-600 dark:text-gray-300" x-text="hs.description"></p>
                                            <div class="flex items-center gap-2 mt-1.5">
                                                <span x-show="hs.default_sro_number" class="font-mono text-xs text-emerald-700 dark:text-emerald-400" x-text="'SRO: ' + hs.default_sro_number"></span>
                                                <span x-show="hs.default_tax_rate !== null" class="text-xs text-gray-500 dark:text-gray-400" x-text="hs.default_tax_rate + '%'"></span>
                                            </div>
                                        </div>
                                        <span class="text-xs text-emerald-600 dark:text-emerald-400 opacity-0 group-hover:opacity-100 transition font-medium">Use</span>
                                    </div>
                                </div>
                            </template>
                            <div x-show="hsResults.length === 0 && !loading" class="py-8 text-center text-gray-400 dark:text-gray-500">
                                <svg class="mx-auto h-8 w-8 mb-2" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" /></svg>
                                <p class="text-sm">Search for an HS code or product description</p>
                            </div>
                        </div>
                    </div>
                    <div class="px-5 py-3 border-t border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-900/50 flex justify-between items-center">
                        <a href="/sro-reference" target="_blank" class="text-xs text-emerald-600 hover:text-emerald-700 dark:text-emerald-400 font-medium flex items-center gap-1">
                            <svg class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" /></svg>
                            Full Reference Page
                        </a>
                        <button @click="isOpen = false" class="px-4 py-1.5 bg-gray-200 dark:bg-gray-600 text-gray-700 dark:text-gray-200 rounded-lg text-sm hover:bg-gray-300 dark:hover:bg-gray-500 transition">Close</button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
        function sroReferenceModal() {
            return {
                isOpen: false, activeTab: 'sro', searchQuery: '', scheduleFilter: '',
                sroResults: [], hsResults: [], loading: false, targetItemIndex: null,
                openModal(itemIndex) {
                    this.targetItemIndex = itemIndex;
                    this.isOpen = true;
                    this.searchQuery = '';
                    this.scheduleFilter = '';
                    this.search();
                },
                async search() {
                    this.loading = true;
                    try {
                        let params = new URLSearchParams();
                        if (this.searchQuery) params.set('q', this.searchQuery);
                        if (this.scheduleFilter) params.set('schedule_type', this.scheduleFilter);
                        let res = await fetch('/api/sro-reference/search?' + params.toString());
                        let data = await res.json();
                        this.sroResults = data.sro_rules || [];
                        this.hsResults = data.hs_items || [];
                    } catch(e) { this.sroResults = []; this.hsResults = []; }
                    this.loading = false;
                },
                selectSro(rule) {
                    if (this.targetItemIndex !== null && window.invoiceFormInstance) {
                        let item = window.invoiceFormInstance.items[this.targetItemIndex];
                        if (item) {
                            item.sro_schedule_no = rule.sro_number;
                            if (rule.serial_no) item.serial_no = rule.serial_no;
                        }
                    }
                    this.isOpen = false;
                },
                selectHs(hs) {
                    if (this.targetItemIndex !== null && window.invoiceFormInstance) {
                        let item = window.invoiceFormInstance.items[this.targetItemIndex];
                        if (item) {
                            if (hs.default_sro_number) item.sro_schedule_no = hs.default_sro_number;
                            if (hs.default_serial_no) item.serial_no = hs.default_serial_no;
                        }
                    }
                    this.isOpen = false;
                }
            };
        }
    </script>
</x-app-layout>

