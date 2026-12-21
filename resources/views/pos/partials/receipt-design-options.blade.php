<section class="rd-pick" aria-label="Receipt and kitchen designs">
    <div class="rd-choices">
        <div role="group" aria-label="Document">
            <button type="button" data-kind="receipt" aria-pressed="true">Receipt</button>
            <button type="button" data-kind="kot" aria-pressed="false">KOT</button>
        </div>
        <div role="group" aria-label="Billing stream">
            <button type="button" data-receipt-tab="local" aria-pressed="false" @click="tab = 'local'">Local</button>
            <button type="button" data-receipt-tab="pra" aria-pressed="true" @click="tab = 'pra'">PRA</button>
        </div>
        <div role="group" aria-label="Paper width">
            <button type="button" data-width="58mm">58 mm</button>
            <button type="button" data-width="80mm">80 mm</button>
        </div>
    </div>
    <input type="hidden" name="rp_kot_paper" value="{{ \App\Support\PosPrintDesigns::kotPaper($company) }}">
    <select hidden aria-label="Receipt roll" name="rp_printer_size">
        @foreach(['58mm', '80mm'] as $paper)
            <option value="{{ $paper }}" @selected(($company->receipt_printer_size ?? '80mm') === $paper)>{{ $paper }}</option>
        @endforeach
    </select>
    <div class="rd-hint" data-scope-note>Paper width applies to both receipt streams.</div>
    @foreach(['pra', 'local'] as $stream)
        @php($designPrefs = \App\Support\PosReceiptOptions::saved($company, $stream))
        @foreach(['design' => 'receipt', 'kot_design' => 'kot'] as $key => $kind)
            <fieldset class="rd-grid" data-gallery="{{ $stream }}-{{ $kind }}" @if($stream !== 'pra' || $kind !== 'receipt') hidden @endif>
                <legend class="sr-only">{{ strtoupper($stream).' '.$kind }} design</legend>
                @foreach(\App\Support\PosReceiptOptions::CHOICES[$key] as $value => $label)
                    <label>
                        <input type="radio" name="receipt_options_{{ $stream }}[{{ $key }}]" value="{{ $value }}"
                               @checked(old('receipt_options_'.$stream.'.'.$key, $designPrefs[$key] ?? 'inherit') === $value)>
                        <span>
                            <svg aria-hidden="true" viewBox="0 0 68 52" class="rd-{{ $value }}">
                                <rect x="9" y="1" width="50" height="50" rx="2" fill="white" stroke="#bec6d3"/>
                                <path d="M15 16h38M15 38h38" stroke="#9199a5" stroke-dasharray="2 1"/>
                                <text x="34" y="11" text-anchor="middle" class="rd-header">{{ $kind === 'receipt' ? 'SHOP' : ($value === 'table_first' ? 'T–07' : 'KOT') }}</text>
                                <path class="rd-lines" d="M16 22h22m8 0h6M16 28h17m13 0h6M16 34h19m11 0h6"/>
                                <text x="34" y="46" text-anchor="middle" class="rd-sum">{{ $kind === 'receipt' ? 'Rs 580' : '2 × Tea' }}</text>
                                @if($value === 'grid' || $value === 'boxed')
                                    <path d="{{ $value === 'grid' ? 'M14 16h40v22H14zM42 16v22M14 25h40M14 31h40' : 'M13 4h42v10H13zM13 39h42v9H13z' }}" fill="none" stroke="currentColor"/>
                                @endif
                            </svg>
                            {{ $value === 'inherit' ? 'Existing / current' : $label }}
                        </span>
                    </label>
                @endforeach
            </fieldset>
        @endforeach
    @endforeach
    <div class="rd-actions">
        <button type="submit" class="rd-save" disabled>{{ __('pos.save_receipt_settings') }}</button>
        <button type="button" data-discard disabled>Discard changes</button>
        <span role="status" data-dirty></span>
    </div>
    <noscript>Enable JavaScript to preview and save print settings.</noscript>
</section>
<aside class="rd-proof" aria-label="Print sample">
    <div class="rd-caption"><strong data-preview-label>Preview</strong><span data-progress role="status"></span></div>
    <div data-paper-view></div>
</aside>
