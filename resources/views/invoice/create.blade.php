<x-app-layout>
    <div class="py-8 pb-36">
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 mb-6">
            <nav class="flex items-center text-xs text-gray-500 dark:text-gray-400 mb-1.5">
                <a href="{{ route('dashboard') }}" class="hover:text-emerald-600 dark:hover:text-emerald-400 transition font-medium">Dashboard</a>
                <svg class="w-3.5 h-3.5 mx-1.5 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                <a href="/invoices" class="hover:text-emerald-600 dark:hover:text-emerald-400 transition font-medium">Invoices</a>
                <svg class="w-3.5 h-3.5 mx-1.5 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                <span class="text-gray-800 dark:text-gray-200 font-semibold">Create</span>
            </nav>
            <div class="flex items-center space-x-3">
                <a href="/invoices" class="inline-flex items-center text-gray-500 dark:text-gray-400 hover:text-emerald-600 dark:hover:text-emerald-400 transition text-sm font-medium">
                    <svg class="w-4 h-4 mr-1" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
                    Back to Invoices
                </a>
                <h2 class="font-extrabold text-2xl text-gray-900 dark:text-white leading-tight tracking-tight">Create Invoice</h2>
            </div>
        </div>
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
            <form method="POST" action="/invoice/store" x-data="invoiceForm()" @submit="if (submitting) { $event.preventDefault(); return; } submitting = true;" @keydown.enter.prevent="focusNext($event)" @keydown.ctrl.s.prevent="saveDraft()" @keydown.meta.s.prevent="saveDraft()" @keydown.ctrl.enter.prevent="submitInvoice()" @keydown.meta.enter.prevent="submitInvoice()" @keydown.escape="closeModals()" class="space-y-6 pb-28">
                @csrf
                @if(!empty($aiParseId))
                <input type="hidden" name="ai_parse_id" value="{{ (int) $aiParseId }}">
                @endif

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

                {{-- Task 142: AI Invoice Reader review banner --}}
                @if(!empty($aiPrefill))
                <div class="rounded-2xl border border-violet-200 dark:border-violet-800 bg-gradient-to-r from-violet-50 to-indigo-50 dark:from-violet-900/20 dark:to-indigo-900/20 p-5">
                    <div class="flex items-start gap-3">
                        <div class="shrink-0 w-10 h-10 rounded-xl bg-violet-600 flex items-center justify-center">
                            <svg class="w-5 h-5 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 3v4M3 5h4M6 17v4m-2-2h4m5-16l2.286 6.857L21 12l-5.714 2.143L13 21l-2.286-6.857L5 12l5.714-2.143L13 3z"/></svg>
                        </div>
                        <div class="flex-1 min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <h3 class="text-sm font-extrabold text-violet-900 dark:text-violet-200 uppercase tracking-wider">AI Invoice Reader — Review Draft</h3>
                                <span class="text-[10px] font-bold px-2 py-0.5 rounded-full bg-violet-600 text-white">{{ count($aiPrefill['items'] ?? []) }} item(s) extracted</span>
                            </div>
                            <p class="text-xs text-violet-700 dark:text-violet-300 mt-1">
                                Extracted from <span class="font-semibold">{{ $aiPrefill['meta']['filename'] ?? 'your file' }}</span>
                                @if(!empty($aiPrefill['document']['original_invoice_number'])) &middot; Original #: {{ $aiPrefill['document']['original_invoice_number'] }} @endif
                                @if(!empty($aiPrefill['document']['original_date'])) &middot; Original date: {{ $aiPrefill['document']['original_date'] }} <span class="opacity-75">(check Invoice Date below)</span> @endif
                            </p>
                            @if(!empty($aiPrefill['warnings']))
                            <ul class="mt-2 space-y-1">
                                @foreach(array_slice($aiPrefill['warnings'], 0, 12) as $w)
                                <li class="text-xs text-amber-700 dark:text-amber-400 flex items-start gap-1.5">
                                    <svg class="w-3.5 h-3.5 shrink-0 mt-0.5" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd"/></svg>
                                    <span>{{ $w }}</span>
                                </li>
                                @endforeach
                            </ul>
                            @endif
                            <p class="text-[11px] text-violet-500 dark:text-violet-400 mt-2 font-medium">Review every field below, then save — this only creates a DRAFT. Nothing is submitted to FBR automatically.</p>
                        </div>
                    </div>
                </div>
                @endif

                @if(isset($branches) && $branches->count() > 0)
                <div class="premium-card p-6">
                    <h3 class="text-sm font-extrabold text-gray-900 dark:text-white mb-4 uppercase tracking-wider">Branch</h3>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Select Branch (Optional)</label>
                        <select name="branch_id" id="branch_id_select" @change="onBranchChange($event.target.value)" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 shadow-sm focus:ring-emerald-500 focus:border-emerald-500">
                            <option value="">— Select Branch —</option>
                            @foreach($branches as $branch)
                            <option value="{{ $branch->id }}" {{ old('branch_id') == $branch->id ? 'selected' : '' }}>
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
                            <select name="document_type" x-model="document_type" @change="onDocTypeChange()" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 shadow-sm focus:ring-emerald-500 focus:border-emerald-500">
                                <option value="Sale Invoice">Sale Invoice</option>
                                <option value="Credit Note">Credit Note</option>
                                <option value="Debit Note">Debit Note</option>
                            </select>
                        </div>
                        <div x-show="document_type === 'Sale Invoice'" x-cloak>
                            <label for="company-invoice-number" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Company invoice # (optional)</label>
                            <input id="company-invoice-number" type="text" name="company_invoice_number" maxlength="64"
                                :disabled="document_type !== 'Sale Invoice'" autocomplete="off" spellcheck="false"
                                value="{{ old('company_invoice_number') }}" placeholder="e.g. INV/0007-A"
                                aria-describedby="company-number-help" class="w-full rounded-lg border-gray-300 shadow-sm dark:bg-gray-800 dark:border-gray-600 dark:text-gray-100 focus:ring-emerald-500 focus:border-emerald-500">
                            <p id="company-number-help" class="text-xs text-gray-600 dark:text-gray-300 mt-1">Enter the number to show on the invoice and PDF. Leave blank for automatic numbering.</p>
                            @if(!empty($aiPrefill['document']['original_invoice_number']))
                                <button type="button" class="mt-1 text-xs font-medium text-emerald-700 dark:text-emerald-300 underline"
                                    data-original="{{ $aiPrefill['document']['original_invoice_number'] }}"
                                    @click="document.getElementById('company-invoice-number').value = $el.dataset.original">Use number from uploaded bill</button>
                            @endif
                            @error('company_invoice_number') <p class="text-red-600 text-xs mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div x-show="document_type !== 'Sale Invoice'" x-cloak>
                            <label class="block text-sm font-medium text-amber-600 mb-1">Reference Invoice No *</label>
                            <input type="text" name="reference_invoice_number" x-model="reference_invoice_number" placeholder="Original invoice number"
                                class="w-full rounded-lg border-amber-300 shadow-sm bg-amber-50 dark:bg-amber-900/30 dark:border-amber-600 dark:text-gray-100 focus:ring-amber-500 focus:border-amber-500"><button type="button" x-show="document_type === 'Credit Note'" @click="loadPackingReturn()" class="mt-2 text-sm text-emerald-700 dark:text-emerald-300 underline">Load original packing lines</button>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Next TaxNest #</label>
                            <input type="text" value="{{ $nextInvoiceNumber ?? '' }}" disabled
                                class="w-full rounded-lg border-gray-200 shadow-sm bg-gray-50 text-gray-500 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-400">
                            <p class="text-xs text-gray-400 dark:text-gray-500 mt-1">Auto-generated on save</p>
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
                                    class="flex-1 rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 shadow-sm text-sm focus:ring-emerald-500/50 focus:border-emerald-500">
                                <button type="button" x-show="selectedCustomerId" x-cloak @click="clearCustomer()" class="px-3 py-1.5 text-sm text-red-600 hover:text-red-800 border border-red-300 rounded-lg hover:bg-red-50 transition">Clear</button>
                            </div>
                            <div x-show="showCustomerDropdown && customerResults.length > 0" x-cloak class="absolute z-20 w-full mt-1 bg-white dark:bg-gray-700 border border-gray-200 dark:border-gray-600 rounded-lg shadow-lg max-h-48 overflow-y-auto">
                                <template x-for="customer in customerResults" :key="customer.id">
                                    <button type="button" @click="selectCustomer(customer)" class="w-full text-left px-4 py-2 hover:bg-emerald-50 dark:hover:bg-emerald-900/30 text-sm border-b border-gray-100 dark:border-gray-600 last:border-0">
                                        <div class="flex items-center justify-between">
                                            <span class="font-medium text-gray-800 dark:text-gray-100" x-text="customer.name"></span>
                                            <span class="text-xs px-1.5 py-0.5 rounded-full font-medium" :class="customer.registration_type === 'Registered' ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700'" x-text="customer.registration_type === 'Registered' ? 'Registered' : 'Unregistered'"></span>
                                        </div>
                                        <span class="text-gray-500 dark:text-gray-400 text-xs" x-text="(customer.ntn ? 'NTN: ' + customer.ntn : '') + (customer.phone ? ' | ' + customer.phone : '')"></span>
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
                            <input type="text" name="buyer_name" x-model="buyer_name" required autofocus
                                placeholder="Leave empty for Walk-in Customer"
                                class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 shadow-sm focus:ring-emerald-500 focus:border-emerald-500">
                            @error('buyer_name') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Buyer NTN</label>
                            <input type="text" name="buyer_ntn" x-model="buyer_ntn" value="{{ old('buyer_ntn') }}" placeholder="Optional"
                                class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 shadow-sm focus:ring-emerald-500 focus:border-emerald-500">
                            @error('buyer_ntn') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Buyer CNIC</label>
                            <input type="text" name="buyer_cnic" x-model="buyer_cnic" value="{{ old('buyer_cnic') }}" maxlength="15" placeholder="Optional"
                                class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 shadow-sm focus:ring-emerald-500 focus:border-emerald-500">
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
                                placeholder="Auto-filled from company address"
                                class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 shadow-sm focus:ring-emerald-500 focus:border-emerald-500"></textarea>
                            @error('buyer_address') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Destination Province *</label>
                            <select name="destination_province" x-model="destination_province" required class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 shadow-sm focus:ring-emerald-500 focus:border-emerald-500">
                                @foreach($provinces as $prov)
                                <option value="{{ $prov }}" {{ old('destination_province', 'Punjab') === $prov ? 'selected' : '' }}>{{ $prov }}</option>
                                @endforeach
                            </select>
                            @error('destination_province') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Invoice Date *</label>
                            <input type="date" name="invoice_date" x-model="invoice_date" required
                                max="{{ now()->toDateString() }}"
                                class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 shadow-sm focus:ring-emerald-500 focus:border-emerald-500">
                            <p class="text-xs text-gray-500 dark:text-gray-400 mt-1">Date of the actual sale. Reports and FBR both use this date — change it for an older sale.</p>
                            @php
                                $originalDate = $aiPrefill['document']['original_date'] ?? null;
                                $billDate = is_string($originalDate) && preg_match('~^\d{4}-\d{2}-\d{2}$|^\d{1,2}[/.-]\d{1,2}[/.-]\d{4}$~', trim($originalDate))
                                    ? \App\Services\InvoiceImportService::normalizeDate($originalDate) : null;
                            @endphp
                            @if($billDate && $billDate <= now()->toDateString())
                                <button type="button" x-show="document_type === 'Sale Invoice'" data-date="{{ $billDate }}"
                                    @click="invoice_date = $el.dataset.date"
                                    class="mt-1 text-xs font-medium text-emerald-700 dark:text-emerald-300 underline">Use uploaded bill date ({{ $billDate }})</button>
                            @endif
                            @error('invoice_date') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                        </div>
                    </div>
                </div>

                <div class="premium-card p-6">
                    <div class="flex items-center justify-between mb-4">
                        <h3 class="text-sm font-extrabold text-gray-900 dark:text-white uppercase tracking-wider">Invoice Items</h3>
                        <button type="button" @click="addItem()" class="inline-flex items-center px-3 py-1.5 bg-emerald-50 text-emerald-700 rounded-lg text-sm font-medium hover:bg-emerald-100 transition">
                            + Add Item
                        </button>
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
                        <div class="border border-gray-200 dark:border-gray-600 rounded-xl p-4 mb-4" :data-item-index="index">
                            <div class="flex items-center justify-between mb-3">
                                <span class="text-sm font-medium text-gray-600 dark:text-gray-400" x-text="'Item #' + (index + 1)"></span>
                                {{-- Task 142: AI extraction confidence badge --}}
                                <span x-show="item.ai_confidence" x-cloak
                                      class="text-[10px] font-bold px-2 py-0.5 rounded-full"
                                      :class="item.ai_needs_hs ? 'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300' : (item.ai_confidence === 'high' ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300' : 'bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300')"
                                      x-text="item.ai_needs_hs ? 'AI: HS code needed' : 'AI: ' + item.ai_confidence + ' confidence'"></span>
                                <div class="flex items-center space-x-2">
                                    <button type="button" @click="openQuickProduct(index)" class="text-emerald-600 hover:text-emerald-700 text-xs font-medium">+ Quick Product</button>
                                    <button type="button" @click="removeItem(index)" x-show="items.length > 1" class="text-red-500 hover:text-red-700 text-sm">Remove</button>
                                </div>
                            </div>

                            <div class="mb-3">
                                <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Product (optional - auto-fills schedule info)</label>
                                <div class="relative">
                                    <input type="text" x-model="item.productSearch" @input.debounce.300ms="searchProducts(index)" @focus="searchProducts(index)" @click.away="item.showDropdown = false" placeholder="Search products..."
                                        class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm text-sm focus:ring-emerald-500/50 focus:border-emerald-500">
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
                                        class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm text-sm focus:ring-emerald-500/50 focus:border-emerald-500">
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
                                    <input type="text" :name="'items[' + index + '][hs_code]'" x-model="item.hs_code" @blur="lookupHsCode(index); fetchTaxRecommendation(index); fetchHsSuggestion(index); fetchMappingSuggestions(index)" required placeholder="8471.3010"
                                        class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm text-sm focus:ring-emerald-500/50 focus:border-emerald-500">
                                    <div x-show="item.hsSuggestion" x-cloak class="mt-2 p-3 bg-blue-50 dark:bg-blue-900/20 border border-blue-200 dark:border-blue-700 rounded-lg">
                                        <div class="flex items-center justify-between mb-2">
                                            <span class="text-xs font-bold text-blue-700 dark:text-blue-300 uppercase tracking-wider">Community Pattern Suggestion</span>
                                            <div class="flex gap-2">
                                                <button type="button" @click="applySuggestion(index)" class="px-3 py-1 text-xs font-medium bg-blue-600 text-white rounded-md hover:bg-blue-700 transition">Apply</button>
                                                <button type="button" @click="item.hsSuggestion = null" class="px-3 py-1 text-xs font-medium text-gray-500 dark:text-gray-400 border border-gray-300 rounded-md hover:bg-gray-100 dark:hover:bg-gray-700 transition">Ignore</button>
                                            </div>
                                        </div>
                                        <div class="grid grid-cols-2 md:grid-cols-4 gap-2 text-xs">
                                            <div><span class="text-gray-500">Schedule:</span> <span class="font-medium text-gray-800 dark:text-gray-200" x-text="item.hsSuggestion?.schedule_type"></span></div>
                                            <div><span class="text-gray-500">Tax Rate:</span> <span class="font-medium text-gray-800 dark:text-gray-200" x-text="(item.hsSuggestion?.tax_rate ?? '') + '%'"></span></div>
                                            <div x-show="item.hsSuggestion?.sro_schedule_no"><span class="text-gray-500">SRO:</span> <span class="font-medium text-gray-800 dark:text-gray-200" x-text="item.hsSuggestion?.sro_schedule_no"></span></div>
                                            <div x-show="item.hsSuggestion?.mrp_required"><span class="text-gray-500 dark:text-gray-400">MRP:</span> <span class="font-medium text-emerald-600">Required</span></div>
                                        </div>
                                    </div>
                                    <div x-show="item.showMappingPanel && item.adminMappings && item.adminMappings.length > 0" x-cloak class="mt-2 p-3 bg-emerald-50 dark:bg-emerald-900/20 border border-emerald-200 dark:border-emerald-700 rounded-lg">
                                        <div class="flex items-center justify-between mb-2">
                                            <span class="text-xs font-bold text-emerald-700 dark:text-emerald-300 uppercase tracking-wider flex items-center gap-1">
                                                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 3v2m6-2v2M9 19v2m6-2v2M5 9H3m2 6H3m18-6h-2m2 6h-2M7 19h10a2 2 0 002-2V7a2 2 0 00-2-2H7a2 2 0 00-2 2v10a2 2 0 002 2zM9 9h6v6H9V9z"/></svg>
                                                Admin Mapping Suggestions
                                            </span>
                                            <button type="button" @click="item.showMappingPanel = false" class="px-2 py-1 text-xs font-medium text-gray-500 dark:text-gray-400 border border-gray-300 rounded-md hover:bg-gray-100 dark:hover:bg-gray-700 transition">Close</button>
                                        </div>
                                        <div class="space-y-2">
                                            <template x-for="(mp, mi) in item.adminMappings" :key="mp.id">
                                                <div class="p-2.5 bg-white dark:bg-gray-800 rounded-lg border border-emerald-100 dark:border-emerald-800 hover:border-emerald-300 dark:hover:border-emerald-600 transition">
                                                    <div class="flex items-center justify-between mb-1.5">
                                                        <div class="flex items-center gap-2">
                                                            <span class="text-xs font-medium text-emerald-700 dark:text-emerald-300" x-text="mp.label || ('Mapping #' + (mi+1))"></span>
                                                            <span class="px-1.5 py-0.5 text-[10px] font-bold rounded-full"
                                                                :class="mp.confidence === 'high' ? 'bg-green-100 text-green-700' : (mp.confidence === 'medium' ? 'bg-yellow-100 text-yellow-700' : (mp.confidence === 'low' ? 'bg-red-100 text-red-700' : (mp.confidence === 'building' ? 'bg-blue-100 text-blue-700' : 'bg-gray-100 text-gray-500 dark:text-gray-400')))"
                                                                x-text="mp.confidence === 'high' ? 'HIGH' : (mp.confidence === 'medium' ? 'MEDIUM' : (mp.confidence === 'low' ? 'LOW' : (mp.confidence === 'building' ? 'BUILDING' : 'NEW')))"></span>
                                                            <span x-show="mp.accepted_count > 0" class="text-[10px] text-gray-400" x-text="mp.accepted_count + ' used'"></span>
                                                        </div>
                                                        <div class="flex gap-2">
                                                            <button type="button" @click="applyMapping(index, mp)" class="px-3 py-1 text-xs font-medium bg-emerald-600 text-white rounded-md hover:bg-emerald-700 transition">Use This</button>
                                                            <button type="button" @click="dismissMapping(index, mp.id, mp.hs_code)" class="px-2 py-1 text-xs font-medium text-gray-400 hover:text-gray-600 dark:text-gray-400 transition">Skip</button>
                                                        </div>
                                                    </div>
                                                    <div class="grid grid-cols-2 md:grid-cols-4 gap-1.5 text-xs">
                                                        <div><span class="text-gray-400">Sale Type:</span> <span class="font-medium text-gray-700 dark:text-gray-300" x-text="(mp.sale_type || '').replace('_',' ')"></span></div>
                                                        <div><span class="text-gray-400">Tax:</span> <span class="font-medium text-gray-700 dark:text-gray-300" x-text="mp.tax_rate + '%'"></span></div>
                                                        <div x-show="mp.sro_applicable"><span class="text-gray-400">SRO:</span> <span class="font-medium text-gray-700 dark:text-gray-300" x-text="mp.sro_number || 'Yes'"></span></div>
                                                        <div x-show="mp.serial_number_applicable"><span class="text-gray-400">Serial:</span> <span class="font-medium text-gray-700 dark:text-gray-300" x-text="mp.serial_number_value || 'Yes'"></span></div>
                                                        <div x-show="mp.mrp_required"><span class="text-gray-400">MRP:</span> <span class="font-medium text-amber-600">Required</span></div>
                                                        <div x-show="mp.buyer_type"><span class="text-gray-400">Buyer:</span> <span class="font-medium text-gray-700 dark:text-gray-300" x-text="mp.buyer_type"></span></div>
                                                    </div>
                                                    <p x-show="mp.notes" class="mt-1 text-xs text-gray-400 italic" x-text="mp.notes"></p>
                                                </div>
                                            </template>
                                        </div>
                                        <p class="mt-2 text-xs text-gray-400">These are pre-configured mappings. Use one or enter your own values.</p>
                                    </div>
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">PCT Code</label>
                                    <input type="text" :name="'items[' + index + '][pct_code]'" x-model="item.pct_code" placeholder="Auto from HS/Product"
                                        class="w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-800 dark:text-white shadow-sm text-sm bg-gray-50 dark:bg-gray-600 dark:text-gray-300 focus:ring-emerald-500/50 focus:border-emerald-500" readonly>
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Tax Rate (%)</label>
                                    <input type="number" step="0.01" min="0" max="100" x-model="item.tax_rate" @input="calcTax(index)" :readonly="!!diSpecialTax.getRule(item)" :name="'items[' + index + '][tax_rate]'"
                                        class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm text-sm focus:ring-emerald-500/50 focus:border-emerald-500">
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
                                        :class="item.requires_sro ? 'border-amber-300 bg-amber-50 focus:ring-amber-500 focus:border-amber-500' : 'border-gray-300 focus:ring-emerald-500/50 focus:border-emerald-500'"
                                        class="w-full rounded-lg shadow-sm text-sm">
                                    <template x-if="item.sroSuggestion">
                                        <div class="mt-1 p-1.5 rounded text-xs" :class="item.sroSuggestion.confidence === 'high' ? 'bg-green-50 text-green-700' : (item.sroSuggestion.confidence === 'medium' ? 'bg-yellow-50 text-yellow-700' : 'bg-gray-50 dark:bg-gray-800 text-gray-600 dark:text-gray-400')">
                                            <span class="font-medium">Suggested:</span> <span x-text="item.sroSuggestion.sro_schedule_no"></span>
                                            <span class="ml-1 opacity-70" x-text="'(' + item.sroSuggestion.confidence + ' confidence)'"></span>
                                        </div>
                                    </template>
                                </div>
                                <div x-show="item.requires_serial || item.optional_serial">
                                    <label class="block text-xs font-medium mb-1" :class="item.requires_serial ? 'text-amber-600' : 'text-gray-500 dark:text-gray-400'" x-text="item.requires_serial ? 'SRO Item Serial No *' : 'SRO Item Serial No (optional)'"></label>
                                    <input type="text" :name="'items[' + index + '][serial_no]'" :value="item.serial_no" :readonly="!!window.diSpecialTax.getRule(item)"
                                        @input="window.diManualSroInput($event.target, item, 'serial_no')"
                                        @change="window.diManualSroInput($event.target, item, 'serial_no', true)" list="dsi-item-serials" placeholder="e.g. 42"
                                        :class="item.requires_serial ? 'border-amber-300 bg-amber-50 focus:ring-amber-500 focus:border-amber-500' : 'border-gray-300 focus:ring-emerald-500/50 focus:border-emerald-500'"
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
                                <p class="mt-1 text-xs text-amber-700 dark:text-amber-300" x-show="item.schedule_type === '3rd_schedule'">3rd Schedule has been selected. Please enter the retail/MRP below.</p>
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

                            <div x-show="item.taxRecommendation" x-cloak class="mb-3 px-3 py-2 bg-purple-50 dark:bg-purple-900/30 border border-purple-200 dark:border-purple-700 rounded-lg">
                                <div class="flex items-center justify-between mb-1">
                                    <p class="text-xs font-semibold text-purple-700 dark:text-purple-300">Smart Tax Recommendation</p>
                                    <span class="text-xs px-2 py-0.5 rounded-full"
                                        :class="{
                                            'bg-green-100 text-green-700 dark:bg-green-900/50 dark:text-green-300': item.taxRecommendation?.confidence === 'high',
                                            'bg-yellow-100 text-yellow-700 dark:bg-yellow-900/50 dark:text-yellow-300': item.taxRecommendation?.confidence === 'medium',
                                            'bg-gray-100 text-gray-600 dark:bg-gray-700 dark:text-gray-300': item.taxRecommendation?.confidence === 'low'
                                        }"
                                        x-text="(item.taxRecommendation?.confidence || '') + ' confidence'"></span>
                                </div>
                                <p class="text-xs text-purple-600 dark:text-purple-400" x-text="item.taxRecommendation?.suggestion || ''"></p>
                                <template x-if="item.taxRecommendation?.recommended_rate !== undefined">
                                    <p class="text-xs mt-1 text-purple-800 dark:text-purple-200 font-medium" x-text="'Recommended rate: ' + item.taxRecommendation.recommended_rate + '% | Schedule: ' + (item.taxRecommendation.recommended_schedule || 'N/A')"></p>
                                </template>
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
                                    <input type="text" :name="'items[' + index + '][description]'" x-model="item.description" required
                                        class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm text-sm focus:ring-emerald-500/50 focus:border-emerald-500">
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">UOM</label>
                                    <select :name="'items[' + index + '][default_uom]'" x-model="item.default_uom"
                                        class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm text-sm focus:ring-emerald-500/50 focus:border-emerald-500">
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
                                    <input type="number" step="0.0001" min="0.0001" :name="'items[' + index + '][quantity]'" x-model="item.quantity" @input="calcTax(index)" required data-field="quantity"
                                        class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm text-sm focus:ring-emerald-500/50 focus:border-emerald-500">
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Unit Price (PKR)</label>
                                    <input type="number" step="0.01" min="0" :name="'items[' + index + '][price]'" x-model="item.price" @input="calcTax(index)" required data-field="price"
                                        class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm text-sm focus:ring-emerald-500/50 focus:border-emerald-500">
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">MRP / Retail Price (PKR)</label>
                                    <p x-show="diSpecialTax.getRule(item)?.retail" x-cloak class="mb-1 text-xs text-gray-600 dark:text-gray-300">Enter the printed retail price for the selected selling unit.</p>
                                    <input type="number" step="0.01" :min="tradeDiscount(item) > 0 && item.schedule_type === '3rd_schedule' ? 0.01 : 0" :name="'items[' + index + '][mrp]'" x-model="item.mrp" @input="item.mrpManual = true; calcTax(index)" :required="!!diSpecialTax.getRule(item)?.retail || (tradeDiscount(item) > 0 && item.schedule_type === '3rd_schedule')" :readonly="!!diSpecialTax.getRule(item) && !diSpecialTax.getRule(item).retail" placeholder="0.00"
                                        class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm text-sm focus:ring-emerald-500/50 focus:border-emerald-500">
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
                                        class="w-full rounded-lg border-gray-300 dark:bg-gray-700 dark:border-gray-600 dark:text-gray-100 shadow-sm text-sm focus:ring-emerald-500/50 focus:border-emerald-500">
                                </div>
                            </div>
                            @include('invoice.partials.trade-discount-input')
                            <input type="hidden" :name="'items[' + index + '][tax]'" :value="item.tax">
                            <input type="hidden" :name="'items[' + index + '][further_tax]'" :value="item.further_tax">
                            <div class="mt-2 flex flex-wrap justify-between text-sm text-gray-500 dark:text-gray-400 gap-1">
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

                <div class="premium-card p-6">
                    <div class="flex items-center justify-between mb-4">
                        <h3 class="text-sm font-extrabold text-gray-900 dark:text-white uppercase tracking-wider">Rejection Probability</h3>
                        <button type="button" @click="checkRejectionProbability()" :disabled="rejectionLoading" class="inline-flex items-center px-4 py-2 bg-orange-600 text-white rounded-lg text-sm font-medium hover:bg-orange-700 transition disabled:opacity-50">
                            <svg x-show="rejectionLoading" class="animate-spin -ml-1 mr-2 h-4 w-4 text-white" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg>
                            Analyze Risk
                        </button>
                    </div>

                    <div x-show="rejectionResult" x-cloak class="space-y-3">
                        <div class="flex items-center space-x-4">
                            <div class="flex-1">
                                <div class="flex items-center justify-between mb-1">
                                    <span class="text-sm font-medium text-gray-700 dark:text-gray-300">Rejection Probability</span>
                                    <span class="text-sm font-bold" :class="{
                                        'text-green-600': rejectionResult?.probability <= 30,
                                        'text-yellow-600': rejectionResult?.probability > 30 && rejectionResult?.probability <= 60,
                                        'text-red-600': rejectionResult?.probability > 60
                                    }" x-text="(rejectionResult?.probability || 0) + '%'"></span>
                                </div>
                                <div class="w-full bg-gray-200 dark:bg-gray-700 rounded-full h-3 overflow-hidden">
                                    <div class="h-3 rounded-full transition-all duration-500" :class="{
                                        'bg-green-500': rejectionResult?.probability <= 30,
                                        'bg-yellow-500': rejectionResult?.probability > 30 && rejectionResult?.probability <= 60,
                                        'bg-red-500': rejectionResult?.probability > 60
                                    }" :style="'width: ' + (rejectionResult?.probability || 0) + '%'"></div>
                                </div>
                            </div>
                        </div>
                        <template x-if="rejectionResult?.reasons && rejectionResult.reasons.length > 0">
                            <div class="bg-yellow-50 dark:bg-yellow-900/20 border border-yellow-200 dark:border-yellow-700 rounded-lg p-3">
                                <p class="text-xs font-semibold text-yellow-800 dark:text-yellow-300 mb-1">Risk Factors:</p>
                                <ul class="list-disc list-inside text-xs text-yellow-700 dark:text-yellow-400 space-y-0.5">
                                    <template x-for="reason in rejectionResult.reasons" :key="reason">
                                        <li x-text="reason"></li>
                                    </template>
                                </ul>
                            </div>
                        </template>
                    </div>

                    <p x-show="!rejectionResult && !rejectionLoading" class="text-sm text-gray-400 dark:text-gray-500">Click "Analyze Risk" to check rejection probability before submitting.</p>
                </div>

                <div class="flex justify-end space-x-3">
                    <a href="/invoices" class="px-6 py-2.5 border border-gray-300 dark:border-gray-600 rounded-lg text-gray-700 dark:text-gray-300 font-medium hover:bg-gray-50 dark:hover:bg-gray-800 dark:bg-gray-800 dark:hover:bg-gray-700 transition">Cancel</a>
                    <button type="submit" :disabled="submitting" class="inline-flex items-center px-6 py-2.5 bg-emerald-600 text-white rounded-lg font-medium hover:bg-emerald-700 disabled:opacity-60 disabled:cursor-not-allowed transition">
                        <svg x-show="submitting" class="w-4 h-4 mr-2 animate-spin" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path></svg>
                        <span x-text="submitting ? 'Submitting...' : 'Create Invoice'"></span>
                    </button>
                </div>

            </form>
        </div>
    </div>

    <div x-data="{ get form() { return Alpine.$data(document.querySelector('form[x-data]')) } }"
         class="fixed bottom-0 left-0 right-0 z-40 bg-white dark:bg-gray-900 border-t border-gray-200 dark:border-gray-800 shadow-lg">
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-2.5">
            <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                <div class="flex items-center space-x-4">
                    <div>
                        <span class="text-xs text-gray-400">Subtotal</span>
                        <p class="font-semibold text-gray-800 dark:text-gray-100" x-text="'PKR ' + form.totalExclST()"></p>
                    </div>
                    <div>
                        <span class="text-xs text-gray-400">Tax</span>
                        <p class="font-semibold text-emerald-600 dark:text-emerald-400" x-text="'PKR ' + form.totalSalesTax()"></p>
                    </div>
                    <div x-show="form.applyFurtherTax" x-cloak>
                        <span class="text-xs text-orange-500">Further Tax</span>
                        <p class="font-semibold text-orange-600 dark:text-orange-400" x-text="'PKR ' + form.totalFurtherTax()"></p>
                    </div>
                    <div>
                        <span class="text-xs text-gray-400">WHT</span>
                        <p class="font-semibold text-amber-600 dark:text-amber-400" x-text="'PKR ' + form.whtAmount()"></p>
                    </div>
                    <div class="pl-3 border-l border-gray-200 dark:border-gray-700">
                        <span class="text-xs text-gray-400">Grand Total</span>
                        <p class="font-bold text-base text-gray-900 dark:text-white" x-text="'PKR ' + form.grandTotal()"></p>
                    </div>
                </div>
                <div class="flex items-center space-x-3">
                    @php $fbrEnv = isset($company) ? ($company->fbr_environment ?? 'sandbox') : 'sandbox'; @endphp
                    <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium {{ $fbrEnv === 'production' ? 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' : 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400' }}">
                        {{ ucfirst($fbrEnv) }}
                    </span>
                    <div class="text-xs text-gray-400 hidden sm:block">
                        <kbd class="px-1.5 py-0.5 bg-gray-100 dark:bg-gray-800 rounded text-xs font-mono">Ctrl+S</kbd> Save
                        <kbd class="px-1.5 py-0.5 bg-gray-100 dark:bg-gray-800 rounded text-xs font-mono ml-1">Ctrl+Enter</kbd> Save
                        <kbd class="px-1.5 py-0.5 bg-gray-100 dark:bg-gray-800 rounded text-xs font-mono ml-1">Esc</kbd> Close
                    </div>
                    <button type="button" @click="document.querySelector('form[x-data]').requestSubmit()" :disabled="form.submitting" class="inline-flex items-center px-6 py-2 bg-emerald-600 text-white rounded-lg text-sm font-bold hover:bg-emerald-700 disabled:opacity-60 disabled:cursor-not-allowed shadow-sm transition">
                        <svg x-show="!form.submitting" class="w-4 h-4 mr-2" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                        <svg x-show="form.submitting" class="w-4 h-4 mr-2 animate-spin" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path></svg>
                        <span x-text="form.submitting ? 'Saving...' : 'Save Invoice'"></span>
                    </button>
                </div>
            </div>
        </div>
    </div>

    <script>
        function invoiceForm() {
            const companyStandardRate = {{ $standardTaxRate ?? 18 }};
            // Task 142: AI Invoice Reader prefill (server-sanitized, UTF-8-safe JSON; null when not in AI review mode)
            const aiPrefill = {!! $aiPrefillJson ?? 'null' !!};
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

            function newItem() {
                return {
                    product_id: '', selling_packing_id: '', price_includes_tax: false, source_invoice_item_id: '', packings: [], base_price: 0, base_mrp: 0, hs_code: '', pct_code: '', description: '',
                    quantity: 1, price: 0, discountMode: 'amount', discountInput: '', tax_rate: companyStandardRate, tax: 0, further_tax: 0,
                    schedule_type: 'standard', sro_schedule_no: '', serial_no: '', mrp: '', mrpManual: false, sroSuggestion: null,
                    default_uom: 'Numbers, pieces, units',
                    st_withheld_at_source: false, st_withheld_amount: '', petroleum_levy: '',
                    show_st_withheld: false, show_petroleum_levy: false,
                    requires_sro: false, requires_serial: false, requires_mrp: false,
                    optional_sro: false, optional_serial: false, schedule_hint: '',
                    productSearch: '', showDropdown: false, productResults: [],
                    hsLookupInfo: '',
                    hsUnmapped: false,
                    thirdScheduleRecommended: false,
                    thirdScheduleTaxRate: 18,
                    thirdScheduleOverrideAcknowledged: false,
                    taxRecommendation: null,
                    hsSuggestion: null,
                    adminMappings: null,
                    showMappingPanel: false
                };
            }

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

            return {
                // PHASE 4 — note: the merged init() lives lower in this object (after `get buyerRegType()`).
                // Property defaults below are authoritative; init() only handles side-effects (window ref + focus).
                submitting: false, // PHASE 4 — double-submit guard + spinner state
                showQuickProduct: false,
                quickProductName: '', quickProductHs: '', quickProductPrice: '', quickProductUom: 'Numbers, pieces, units',
                quickProductSchedule: 'standard', quickProductTaxRate: companyStandardRate, quickProductSaving: false, quickProductItemIndex: null,
                buyer_name: {!! json_encode(old("buyer_name", "Walk-in Customer")) !!},
                buyer_ntn: '{{ old("buyer_ntn", "") }}',
                buyer_cnic: '{{ old("buyer_cnic", "") }}',
                buyer_address: {!! json_encode(old("buyer_address", ($company->city ?: ($company->address ?? "")))) !!},
                buyer_reg_type: @js(old('buyer_registration_type', 'Unregistered')),
                document_type: '{{ old("document_type", "Sale Invoice") }}',
                reference_invoice_number: '{{ old("reference_invoice_number", "") }}',
                destination_province: '{{ old("destination_province", "Punjab") }}',
                invoice_date: '{{ old("invoice_date", now()->toDateString()) }}',
                items: [newItem()],
                customerSearch: '',
                customerResults: [],
                showCustomerDropdown: false,
                selectedCustomerId: null,
                complianceResult: null,
                complianceLoading: false,
                rejectionResult: null,
                rejectionLoading: false,
                scheduleError: '',
                applyFurtherTax: false,

                get buyerRegType() {
                    if (this.buyer_reg_type) return this.buyer_reg_type;
                    return 'Unregistered';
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

                init() {
                    // PHASE 4 — merged init: bridge to global (used by quickProduct modal lines 1421+) + post-render focus.
                    window.invoiceFormInstance = this;
                    // old('branch_id') may pre-select a branch on a validation bounce — sync services default rate.
                    const branchSel = document.getElementById('branch_id_select');
                    this.referenceBranchId = branchSel?.value || '';
                    if (branchSel && branchSel.value) defaultTaxRates.services = branchServicesRates[branchSel.value] ?? companyServicesRate;
                    this.submitting = false; // safety reset on (re)mount
                    const oldItems = Object.values(@js(old('items', [])));
                    const numberError = @js($errors->has('company_invoice_number'));
                    if ((numberError && oldItems.length) || oldItems.some(row => Number(row.discount || 0) !== 0)) {
                        this.items = oldItems.map(row => ({
                            ...newItem(), ...row, discountInput: row.discount ?? '',
                            mrpManual: Number(row.mrp || 0) > 0,
                            price_includes_tax: Boolean(row.price_includes_tax),
                        }));
                        this.applyFurtherTax = this.items.some(row => Number(row.further_tax || 0) > 0);
                        this.items.forEach((row, index) => this.calcTax(index));
                    } else if (aiPrefill && Array.isArray(aiPrefill.items) && aiPrefill.items.length) {
                        this.applyAiPrefill(aiPrefill); // Task 142: AI Invoice Reader review prefill
                    }
                    this.$nextTick(() => {
                        const errorEl = document.querySelector('.bg-red-50');
                        if (errorEl) {
                            errorEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
                            const firstErrorInput = document.querySelector('.text-red-500')?.closest('div')?.querySelector('input, select, textarea');
                            if (firstErrorInput) firstErrorInput.focus();
                        } else {
                            const firstInput = document.querySelector('input[name="buyer_name"]');
                            if (firstInput) firstInput.focus();
                        }
                    });
                },

                // Task 142: populate the form from an AI Invoice Reader parse.
                // Items ride on newItem() defaults so every expected key exists;
                // applyScheduleRules keeps SRO/MRP requirements consistent.
                applyAiPrefill(p) {
                    // On a validation bounce old() restores the user's buyer/document
                    // corrections — don't clobber them; items aren't old()-restored,
                    // so those always refill from the AI payload.
                    const hasOldInput = {{ old('buyer_name') !== null ? 'true' : 'false' }};
                    if (!hasOldInput) this.applyAiHeaderFields(p);
                    this.items = p.items.map(it => {
                        const item = Object.assign(newItem(), {
                            description: it.description || '',
                            hs_code: it.hs_code || '',
                            pct_code: it.pct_code || '',
                            quantity: it.quantity ?? 1,
                            price: it.price ?? 0,
                            tax_rate: (it.tax_rate ?? companyStandardRate),
                            tax: it.tax ?? 0,
                            schedule_type: it.schedule_type || 'standard',
                            sro_schedule_no: it.sro_schedule_no || '',
                            fbr_reference_checked: Number(it.fbr_reference_checked || 0),
                            serial_no: it.serial_no || '',
                            // AI-read printed MRP (3rd Schedule): mrpManual=true
                            // so the price->MRP auto-sync never overwrites it.
                            mrp: it.mrp || '',
                            mrpManual: !!it.mrp,
                            default_uom: it.default_uom || 'Numbers, pieces, units',
                            ai_confidence: it.ai_confidence || null,
                            ai_needs_hs: !!it.needs_hs,
                            ai_hs_source: it.hs_source || null
                        });
                        this.applyScheduleRules(item);
                        return item;
                    });
                    this.validateMixedSchedules();
                    this.items.forEach((item, index) => this.lookupHsCode(index));
                },

                applyAiHeaderFields(p) {
                    if (p.buyer) {
                        if (p.buyer.name) this.buyer_name = p.buyer.name;
                        this.buyer_ntn = p.buyer.ntn || '';
                        this.buyer_cnic = p.buyer.cnic || '';
                        if (p.buyer.address) this.buyer_address = p.buyer.address;
                    }
                    if (p.document) {
                        if (p.document.document_type) this.document_type = p.document.document_type;
                        if (p.document.reference_invoice_number) this.reference_invoice_number = p.document.reference_invoice_number;
                        if (p.document.destination_province) this.destination_province = p.document.destination_province;
                    }
                },

                focusNext($event) {
                    const inputs = Array.from(document.querySelectorAll('input:not([type=hidden]), select, textarea'));
                    const currentIndex = inputs.indexOf($event.target);
                    if (currentIndex > -1 && currentIndex < inputs.length - 1) {
                        inputs[currentIndex + 1].focus();
                    }
                },

                addItem() {
                    let item = newItem();
                    if (this.items.length > 0) {
                        item.schedule_type = this.items[0].schedule_type;
                        item.tax_rate = defaultTaxRates[item.schedule_type] ?? companyStandardRate;
                    }
                    this.applyScheduleRules(item);
                    this.items.push(item);
                },
                removeItem(index) {
                    this.items.splice(index, 1);
                    this.validateMixedSchedules();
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
                            this.fetchSroSuggestion(item);
                            this.focusItemField(index, 'quantity');
                        } else {
                            item.hsLookupInfo = '';
                        }
                    } catch(e) { item.hsLookupInfo = ''; item.hsUnmapped = false; }
                },

                async fetchSroSuggestion(item) {
                    if (item.schedule_type === 'standard') { item.sroSuggestion = null; return; }
                    try {
                        let params = 'schedule_type=' + item.schedule_type;
                        if (item.tax_rate) params += '&tax_rate=' + item.tax_rate;
                        if (item.hs_code) params += '&hs_code=' + encodeURIComponent(item.hs_code);
                        let res = await fetch('/api/sro-suggest?' + params);
                        let data = await res.json();
                        if (data.has_suggestion) {
                            item.sroSuggestion = data;
                            if (!item.fbr_reference_checked && data.auto_fill && !item.sro_schedule_no) {
                                item.sro_schedule_no = data.sro_schedule_no;
                                if (!item.serial_no) item.serial_no = data.serial_no;
                            }
                        }
                    } catch(e) {}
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
                recalcAllFurtherTax() {
                    this.items.forEach((item, index) => {
                        const subtotal = this.discountedSubtotal(item, this.effectivePrice(item) * parseFloat(item.quantity || 0));
                        if (this.applyFurtherTax) {
                            item.further_tax = this.tradeDiscount(item) > 0 ? window.diSpecialTax.round(subtotal * 0.04, 2) : Number((subtotal * 0.04).toFixed(2));
                        } else {
                            item.further_tax = 0;
                        }
                    });
                },
                itemSubtotal(index) {
                    let item = this.items[index];
                    return this.discountedSubtotal(item, this.effectivePrice(item) * parseFloat(item.quantity || 0)).toFixed(2);
                },
                itemTotal(index) {
                    let item = this.items[index];
                    const sub = this.discountedSubtotal(item, this.effectivePrice(item) * parseFloat(item.quantity || 0));
                    return (sub + parseFloat(item.tax || 0) + window.diSpecialTax.excise(item) + parseFloat(item.further_tax || 0)).toFixed(2);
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
                    return this.items.reduce((total, item) => {
                        return total + parseFloat(item.further_tax || 0);
                    }, 0).toFixed(2);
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
                    this.buyer_name = 'Walk-in Customer';
                    this.buyer_ntn = '';
                    this.buyer_cnic = '';
                    this.buyer_address = {!! json_encode($company->city ?: ($company->address ?? "")) !!};
                    this.buyer_reg_type = 'Unregistered';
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

                saveDraft() {
                    if (this.submitting) return; // PHASE 4 — block double-submit
                    let form = this.$el.closest('form');
                    if (form) {
                        let hiddenInput = form.querySelector('input[name="save_as_draft"]');
                        if (!hiddenInput) {
                            hiddenInput = document.createElement('input');
                            hiddenInput.type = 'hidden';
                            hiddenInput.name = 'save_as_draft';
                            hiddenInput.value = '1';
                            form.appendChild(hiddenInput);
                        }
                        this.submitting = true;
                        form.submit();
                    }
                },

                submitInvoice() {
                    if (this.submitting) return; // PHASE 4 — block double-submit
                    let form = this.$el.closest('form');
                    if (form) {
                        let hiddenInput = form.querySelector('input[name="save_as_draft"]');
                        if (hiddenInput) hiddenInput.remove();
                        this.submitting = true;
                        form.submit();
                    }
                },

                closeModals() {
                    this.showQuickProduct = false;
                    this.showCustomerDropdown = false;
                    this.items.forEach(i => { i.showDropdown = false; });
                },

                openQuickProduct(index) {
                    this.quickProductItemIndex = index;
                    let item = this.items[index];
                    this.quickProductHs = item.hs_code || '';
                    this.quickProductName = item.description || '';
                    this.quickProductPrice = item.price || '';
                    this.quickProductUom = item.default_uom || 'Numbers, pieces, units';
                    this.quickProductSchedule = item.schedule_type || 'standard';
                    this.quickProductTaxRate = item.tax_rate || companyStandardRate;
                    this.showQuickProduct = true;
                    this.$nextTick(() => {
                        let nameInput = document.getElementById('quickProductNameInput');
                        if (nameInput) nameInput.focus();
                    });
                },

                async saveQuickProduct() {
                    if (!this.quickProductName || !this.quickProductHs) return;
                    this.quickProductSaving = true;
                    try {
                        let res = await fetch('/api/products/quick-create', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, 'Accept': 'application/json' },
                            body: JSON.stringify({
                                name: this.quickProductName,
                                hs_code: this.quickProductHs,
                                default_price: this.quickProductPrice,
                                uom: this.quickProductUom,
                                schedule_type: this.quickProductSchedule,
                                default_tax_rate: this.quickProductTaxRate
                            })
                        });
                        if (res.ok) {
                            let product = await res.json();
                            if (this.quickProductItemIndex !== null) {
                                this.selectProduct(this.quickProductItemIndex, product);
                            }
                            this.showQuickProduct = false;
                        }
                    } catch(e) { console.error(e); }
                    this.quickProductSaving = false;
                },

                focusItemField(index, field) {
                    this.$nextTick(() => {
                        let selector = `[data-item-index="${index}"] [data-field="${field}"]`;
                        let el = document.querySelector(selector);
                        if (el) el.focus();
                    });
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
                },

                async checkRejectionProbability() {
                    this.rejectionLoading = true;
                    this.rejectionResult = null;
                    try {
                        let province = document.querySelector('select[name="destination_province"]')?.value || '';
                        let res = await fetch('/api/rejection-probability', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, 'Accept': 'application/json' },
                            body: JSON.stringify({
                                buyer_name: this.buyer_name,
                                buyer_ntn: this.buyer_ntn,
                                document_type: this.document_type,
                                destination_province: province,
                                wht_rate: this.wht_rate,
                                items: this.itemsForChecks()
                            })
                        });
                        this.rejectionResult = await res.json();
                    } catch(e) { console.error(e); }
                    this.rejectionLoading = false;
                },

                async fetchHsSuggestion(index) {
                    let item = this.items[index];
                    if (!item.hs_code || item.hs_code.length < 4) { item.hsSuggestion = null; return; }
                    try {
                        let res = await fetch('/api/hs-usage-suggestions/' + encodeURIComponent(item.hs_code));
                        if (res.ok) {
                            let data = await res.json();
                            if (data && data.schedule_type) {
                                item.hsSuggestion = data;
                            } else {
                                item.hsSuggestion = null;
                            }
                        }
                    } catch(e) { item.hsSuggestion = null; }
                },

                applySuggestion(index) {
                    let item = this.items[index];
                    let s = item.hsSuggestion;
                    if (!s) return;
                    if (s.schedule_type) item.schedule_type = s.schedule_type;
                    if (s.tax_rate !== null && s.tax_rate !== undefined) item.tax_rate = s.tax_rate;
                    if (s.sro_schedule_no) item.sro_schedule_no = s.sro_schedule_no;
                    if (s.sro_item_serial_no) item.serial_no = s.sro_item_serial_no;
                    if (s.mrp_required !== undefined) item.show_mrp = s.mrp_required;
                    this.calcTax(index);
                    this.applyScheduleRules(item);
                    item.hsSuggestion = null;
                },

                async fetchTaxRecommendation(index) {
                    let item = this.items[index];
                    if (!item.hs_code || item.hs_code.length < 4) { item.taxRecommendation = null; return; }
                    let province = document.querySelector('select[name="destination_province"]')?.value || '';
                    try {
                        let res = await fetch('/api/smart-tax-recommend?hs_code=' + encodeURIComponent(item.hs_code) + '&province=' + encodeURIComponent(province));
                        let data = await res.json();
                        if (data && data.suggestion) {
                            item.taxRecommendation = data;
                        } else {
                            item.taxRecommendation = null;
                        }
                    } catch(e) { item.taxRecommendation = null; }
                },

                async fetchMappingSuggestions(index) {
                    let item = this.items[index];
                    if (!item.hs_code || item.hs_code.length < 4) { item.adminMappings = null; item.showMappingPanel = false; return; }
                    try {
                        let buyerNtn = document.querySelector('input[name="buyer_ntn"]')?.value || '';
                        let buyerParam = buyerNtn && buyerNtn.length > 5 ? 'registered' : 'unregistered';
                        let res = await fetch('/api/hs-mapping-suggestions/' + encodeURIComponent(item.hs_code) + '?buyer_type=' + buyerParam);
                        if (res.ok) {
                            let data = await res.json();
                            if (data && data.mappings && data.mappings.length > 0) {
                                item.adminMappings = data.mappings;
                                item.showMappingPanel = true;
                            } else {
                                item.adminMappings = null;
                                item.showMappingPanel = false;
                            }
                        }
                    } catch(e) { item.adminMappings = null; item.showMappingPanel = false; }
                },

                applyMapping(index, mapping) {
                    let item = this.items[index];
                    item.schedule_type = mapping.sale_type;
                    item.tax_rate = Math.round(mapping.tax_rate);
                    if (mapping.pct_code) item.pct_code = mapping.pct_code;
                    if (mapping.default_uom) item.default_uom = mapping.default_uom;
                    if (mapping.sro_applicable && mapping.sro_number) item.sro_schedule_no = mapping.sro_number;
                    if (mapping.serial_number_applicable && mapping.serial_number_value) item.serial_no = mapping.serial_number_value;
                    this.calcTax(index);
                    this.applyScheduleRules(item);
                    this.recordMappingResponse(mapping.id, item.hs_code, 'accepted');
                    item.showMappingPanel = false;
                },

                dismissMapping(index, mappingId, hsCode) {
                    let item = this.items[index];
                    let customVals = {
                        sale_type: item.schedule_type || '',
                        tax_rate: item.tax_rate || 0,
                        sro_schedule_no: item.sro_schedule_no || '',
                        serial_no: item.serial_no || '',
                        buyer_type: this.buyerRegType === 'Registered' ? 'registered' : 'unregistered'
                    };
                    this.recordMappingResponse(mappingId, hsCode, 'custom', customVals);
                    item.showMappingPanel = false;
                },

                async recordMappingResponse(mappingId, hsCode, action, customValues) {
                    try {
                        let body = { hs_code_mapping_id: mappingId, hs_code: hsCode, action: action };
                        if (customValues) body.custom_values = customValues;
                        await fetch('/api/hs-mapping-response', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
                            body: JSON.stringify(body)
                        });
                    } catch(e) {}
                }
            };
        }
    </script>

    <div x-data="{ get form() { return Alpine.$data(document.querySelector('form[x-data]')) } }" x-cloak>
        <div x-show="form.showQuickProduct" class="fixed inset-0 z-50 flex items-center justify-center" x-transition>
            <div class="absolute inset-0 bg-black/50" @click="form.showQuickProduct = false"></div>
            <div class="relative bg-white dark:bg-gray-900 rounded-xl shadow-xl w-full max-w-md mx-4 p-6" @keydown.escape="form.showQuickProduct = false">
                <h3 class="text-lg font-bold text-gray-800 dark:text-gray-100 mb-4">Quick Product Create</h3>
                <div class="space-y-3">
                    <div>
                        <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Product Name *</label>
                        <input id="quickProductNameInput" type="text" x-model="form.quickProductName" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 text-sm focus:ring-emerald-500/50 focus:border-emerald-500" placeholder="Product name">
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">HS Code *</label>
                            <input type="text" x-model="form.quickProductHs" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 text-sm focus:ring-emerald-500/50 focus:border-emerald-500" placeholder="e.g. 12345678">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Default Price</label>
                            <input type="number" step="0.01" x-model="form.quickProductPrice" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 text-sm focus:ring-emerald-500/50 focus:border-emerald-500" placeholder="0.00">
                        </div>
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Schedule Type</label>
                            <select x-model="form.quickProductSchedule" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 text-sm focus:ring-emerald-500/50 focus:border-emerald-500">
                                <option value="standard">Standard</option>
                                <option value="reduced">Reduced</option>
                                <option value="3rd_schedule">3rd Schedule</option>
                                <option value="exempt">Exempt</option>
                                <option value="zero_rated">Zero Rated</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Tax Rate (%)</label>
                            <input type="number" step="0.01" x-model="form.quickProductTaxRate" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 text-sm focus:ring-emerald-500/50 focus:border-emerald-500">
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">UOM</label>
                        <input type="text" x-model="form.quickProductUom" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 text-sm focus:ring-emerald-500/50 focus:border-emerald-500">
                    </div>
                </div>
                <div class="flex items-center justify-end space-x-3 mt-5">
                    <button type="button" @click="form.showQuickProduct = false" class="px-4 py-2 text-sm text-gray-600 dark:text-gray-400 hover:bg-gray-100 dark:hover:bg-gray-800 rounded-lg transition">Cancel</button>
                    <button type="button" @click="form.saveQuickProduct()" :disabled="form.quickProductSaving || !form.quickProductName || !form.quickProductHs" class="px-4 py-2 bg-emerald-600 text-white text-sm font-medium rounded-lg hover:bg-emerald-700 disabled:opacity-50 transition">
                        <span x-show="!form.quickProductSaving">Save & Use</span>
                        <span x-show="form.quickProductSaving">Saving...</span>
                    </button>
                </div>
            </div>
        </div>
    </div>

    @include('invoice.partials.dsi-sro-options')
    <div x-data="sroReferenceModal()" @open-sro-modal.window="openModal($event.detail.itemIndex)" x-cloak>
        <div x-show="isOpen" class="fixed inset-0 z-50 overflow-hidden" x-transition:enter="transition ease-out duration-300" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100" x-transition:leave="transition ease-in duration-200" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0">
            <div class="absolute inset-0 bg-black/50" @click="isOpen = false"></div>
            <div class="absolute inset-y-0 right-0 max-w-xl w-full" x-show="isOpen" x-transition:enter="transition ease-out duration-300" x-transition:enter-start="translate-x-full" x-transition:enter-end="translate-x-0" x-transition:leave="transition ease-in duration-200" x-transition:leave-start="translate-x-0" x-transition:leave-end="translate-x-full">
                <div class="h-full bg-white dark:bg-gray-900 shadow-xl flex flex-col">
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
                                class="flex-1 rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 text-sm focus:ring-emerald-500/50 focus:border-emerald-500">
                            <select x-model="scheduleFilter" @change="search()" class="rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 text-sm focus:ring-emerald-500/50 focus:border-emerald-500">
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
                        <button @click="activeTab = 'learned'" :class="activeTab === 'learned' ? 'border-blue-500 text-blue-600 dark:text-blue-400' : 'border-transparent text-gray-500'" class="flex-1 px-4 py-2 text-sm font-medium border-b-2 transition relative">
                            FBR Verified
                            <span x-show="learnedResults.length > 0" class="ml-1 inline-flex items-center justify-center w-5 h-5 text-xs font-bold text-white bg-blue-600 rounded-full" x-text="learnedResults.length"></span>
                        </button>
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
                                                <span x-show="hs.serial_required" class="px-1.5 py-0.5 rounded-full bg-red-100 dark:bg-red-900/30 text-red-700 dark:text-red-400 text-xs font-medium">Serial Required</span>
                                            </div>
                                            <p class="text-xs text-gray-600 dark:text-gray-300" x-text="hs.description"></p>
                                            <div class="flex items-center gap-2 mt-1.5">
                                                <span x-show="hs.default_sro_number" class="font-mono text-xs text-emerald-700 dark:text-emerald-400" x-text="'SRO: ' + hs.default_sro_number"></span>
                                                <span x-show="hs.default_serial_no" class="font-mono text-xs text-blue-600 dark:text-blue-400" x-text="'Serial: ' + hs.default_serial_no"></span>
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

                        <div x-show="!loading && activeTab === 'learned'" class="space-y-2">
                            <div x-show="learnedResults.length > 0" class="mb-3 p-2 bg-blue-50 dark:bg-blue-900/20 border border-blue-200 dark:border-blue-700 rounded-lg">
                                <p class="text-xs text-blue-700 dark:text-blue-300">These SRO/Serial patterns were auto-approved after 3+ successful FBR submissions across all companies.</p>
                            </div>
                            <template x-for="learned in learnedResults" :key="learned.id">
                                <div @click="selectLearned(learned)" class="p-3 rounded-lg border border-blue-200 dark:border-blue-600 hover:border-blue-400 hover:bg-blue-50 dark:hover:bg-blue-900/20 cursor-pointer transition group">
                                    <div class="flex items-start justify-between">
                                        <div class="flex-1">
                                            <div class="flex items-center gap-2 mb-1">
                                                <span class="font-mono text-sm font-bold text-blue-600 dark:text-blue-400" x-text="learned.sro_number"></span>
                                                <span x-show="learned.serial_no" class="px-1.5 py-0.5 rounded bg-blue-100 dark:bg-blue-900/30 text-blue-700 dark:text-blue-400 text-xs font-mono" x-text="'Serial: ' + learned.serial_no"></span>
                                                <span class="px-1.5 py-0.5 rounded-full bg-green-100 dark:bg-green-900/30 text-green-700 dark:text-green-400 text-xs font-medium flex items-center gap-1">
                                                    <svg class="w-3 h-3" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd"></path></svg>
                                                    <span x-text="learned.success_count + 'x Verified'"></span>
                                                </span>
                                            </div>
                                            <div class="flex items-center gap-2 mt-1.5">
                                                <span class="font-mono text-xs text-gray-600 dark:text-gray-400" x-text="'HS: ' + learned.hs_code"></span>
                                                <span class="px-1.5 py-0.5 rounded-full text-xs font-medium"
                                                    :class="{
                                                        'bg-green-100 text-green-800 dark:bg-green-900/30 dark:text-green-400': learned.schedule_type === 'exempt',
                                                        'bg-blue-100 text-blue-800 dark:bg-blue-900/30 dark:text-blue-400': learned.schedule_type === 'zero_rated',
                                                        'bg-purple-100 text-purple-800 dark:bg-purple-900/30 dark:text-purple-400': learned.schedule_type === '3rd_schedule',
                                                        'bg-amber-100 text-amber-800 dark:bg-amber-900/30 dark:text-amber-400': learned.schedule_type === 'reduced',
                                                        'bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-300': learned.schedule_type === 'standard',
                                                    }" x-text="learned.schedule_type.replace('_', ' ')"></span>
                                                <span x-show="learned.tax_rate" class="text-xs text-gray-500 dark:text-gray-400" x-text="learned.tax_rate + '%'"></span>
                                            </div>
                                        </div>
                                        <span class="text-xs text-blue-600 dark:text-blue-400 opacity-0 group-hover:opacity-100 transition font-medium">Use</span>
                                    </div>
                                </div>
                            </template>
                            <div x-show="learnedResults.length === 0 && !loading" class="py-8 text-center text-gray-400 dark:text-gray-500">
                                <svg class="mx-auto h-8 w-8 mb-2" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                                <p class="text-sm">No FBR verified patterns yet</p>
                                <p class="text-xs text-gray-400 mt-1">Patterns auto-appear here after 3+ successful FBR submissions</p>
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
                isOpen: false,
                activeTab: 'sro',
                searchQuery: '',
                scheduleFilter: '',
                sroResults: [],
                hsResults: [],
                learnedResults: [],
                loading: false,
                targetItemIndex: null,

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
                        if (this.targetItemIndex !== null && window.invoiceFormInstance) {
                            let currentItem = window.invoiceFormInstance.items[this.targetItemIndex];
                            if (currentItem && currentItem.hs_code) {
                                params.set('hs_code', currentItem.hs_code);
                            }
                        }
                        let res = await fetch('/api/sro-reference/search?' + params.toString());
                        let data = await res.json();
                        this.sroResults = data.sro_rules || [];
                        this.hsResults = data.hs_items || [];
                        this.learnedResults = data.learned_patterns || [];
                    } catch(e) {
                        this.sroResults = [];
                        this.hsResults = [];
                        this.learnedResults = [];
                    }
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
                },

                selectLearned(learned) {
                    if (this.targetItemIndex !== null && window.invoiceFormInstance) {
                        let item = window.invoiceFormInstance.items[this.targetItemIndex];
                        if (item) {
                            if (learned.sro_number) item.sro_schedule_no = learned.sro_number;
                            if (learned.serial_no) item.serial_no = learned.serial_no;
                            if (learned.schedule_type) item.schedule_type = learned.schedule_type;
                            if (learned.tax_rate) item.tax_rate = learned.tax_rate;
                        }
                    }
                    this.isOpen = false;
                }
            };
        }
    </script>
</x-app-layout>

