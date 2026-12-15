<x-health-layout>
    <section class="mx-auto max-w-4xl space-y-5 px-4 py-6 sm:px-6">
        <a href="{{ route('health.lab') }}" class="text-sm font-semibold text-teal-700 underline dark:text-teal-300">{{ __('health.nav_lab') }}</a>
        <h1 class="text-2xl font-bold">{{ __('lab_workflow.catalogue') }}</h1>
        <nav class="flex flex-wrap gap-4">
            <a href="{{ route('health.lab.panels') }}" class="font-semibold text-teal-700 underline dark:text-teal-300">{{ __('lab_panels.title') }}</a>
            <a href="{{ route('health.lab.collection-centres') }}" class="font-semibold text-teal-700 underline dark:text-teal-300">{{ __('lab_centres.title') }}</a>
        </nav>

        <form method="POST" action="{{ $editTest ? route('health.lab.catalogue.update', $editTest) : route('health.lab.catalogue.store') }}" class="space-y-3 rounded-xl border border-gray-300 p-4 dark:border-gray-700">
            @csrf
            @if($editTest)
                @method('PATCH')
            @endif
            <h2 class="font-semibold">{{ __('lab_workflow.'.($editTest ? 'edit_test' : 'new_test')) }}</h2>
            <div class="grid gap-3 sm:grid-cols-3">
                <label class="text-sm font-medium">
                    {{ __('lab_workflow.test_code') }}
                    <input name="code" value="{{ old('code', $editTest?->code) }}" maxlength="32" class="mt-1 block w-full rounded-lg border-gray-300 bg-white dark:border-gray-600 dark:bg-gray-800" dir="ltr" required>
                </label>
                <label class="text-sm font-medium">
                    {{ __('lab_workflow.test_name') }}
                    <input name="name" value="{{ old('name', $editTest?->name) }}" maxlength="120" class="mt-1 block w-full rounded-lg border-gray-300 bg-white dark:border-gray-600 dark:bg-gray-800" required>
                </label>
                <label class="text-sm font-medium">
                    {{ __('lab_workflow.price') }}
                    <input name="price" value="{{ old('price', $editTest ? number_format($editTest->price_paisa / 100, 2, '.', '') : '') }}" inputmode="decimal" class="mt-1 block w-full rounded-lg border-gray-300 bg-white dark:border-gray-600 dark:bg-gray-800" dir="ltr" required>
                </label>
                @if($canEditCost)
                    <label class="text-sm font-medium">
                        {{ __('lab_operations.unit_cost') }}
                        <input name="unit_cost" value="{{ old('unit_cost', $editTest?->unit_cost_paisa !== null ? number_format($editTest->unit_cost_paisa / 100, 2, '.', '') : '') }}" inputmode="decimal" class="mt-1 block w-full rounded-lg border-gray-300 bg-white dark:border-gray-600 dark:bg-gray-800" dir="ltr">
                        <span class="text-xs text-gray-600 dark:text-gray-300">{{ __('lab_operations.unit_cost_hint') }}</span>
                        @error('unit_cost')
                            <span role="alert" class="block text-sm text-red-700 dark:text-red-400">{{ $message }}</span>
                        @enderror
                    </label>
                @endif
            </div>
            <fieldset class="space-y-2 rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                <legend class="px-1 text-sm font-semibold">{{ __('lab_workflow.reference_range_settings') }}</legend>
                <p class="text-xs text-gray-600 dark:text-gray-300">{{ __('lab_workflow.reference_range_hint') }}</p>
                <div class="grid gap-3 sm:grid-cols-5">
                    @foreach([
                        'range_low' => 'range_low',
                        'range_high' => 'range_high',
                        'critical_low' => 'critical_low',
                        'critical_high' => 'critical_high',
                    ] as $field => $label)
                        <label class="text-sm font-medium">
                            {{ __('lab_workflow.'.$label) }}
                            <input name="{{ $field }}" value="{{ old($field, data_get($editTest?->reference_range, str_replace('range_', '', $field))) }}"
                                   inputmode="decimal" class="mt-1 block w-full rounded-lg border-gray-300 bg-white dark:border-gray-600 dark:bg-gray-800" dir="ltr">
                            @error($field)
                                <span role="alert" class="block text-sm text-red-700 dark:text-red-400">{{ $message }}</span>
                            @enderror
                        </label>
                    @endforeach
                    <label class="text-sm font-medium">
                        {{ __('lab_workflow.range_unit') }}
                        <input name="range_unit" value="{{ old('range_unit', data_get($editTest?->reference_range, 'unit')) }}" maxlength="50"
                               class="mt-1 block w-full rounded-lg border-gray-300 bg-white dark:border-gray-600 dark:bg-gray-800">
                    </label>
                </div>
                @php($demographicRulesInput = old('demographic_rules', data_get($editTest?->reference_range, 'demographic_rules', [])))
                @php($demographicRules = is_array($demographicRulesInput) ? $demographicRulesInput : [])
                <div class="space-y-2 border-t border-gray-200 pt-3 dark:border-gray-700">
                    <h3 class="text-sm font-semibold">{{ __('lab_workflow.demographic_ranges') }}</h3>
                    <p class="text-xs text-gray-600 dark:text-gray-300">{{ __('lab_workflow.demographic_ranges_hint') }}</p>
                    @for($index = 0; $index < max(10, count($demographicRules)); $index++)
                        @php($rule = $demographicRules[$index] ?? [])
                        <div class="grid gap-2 rounded-lg border border-gray-200 p-2 dark:border-gray-700 sm:grid-cols-5">
                            <label class="text-xs font-medium">
                                {{ __('lab_workflow.demographic_sex') }}
                                <select name="demographic_rules[{{ $index }}][sex]" class="mt-1 block w-full rounded-lg border-gray-300 bg-white dark:border-gray-600 dark:bg-gray-800">
                                    <option value="">—</option>
                                    @foreach(['male', 'female'] as $sex)
                                        <option value="{{ $sex }}" @selected(old("demographic_rules.$index.sex", data_get($rule, 'sex')) === $sex)>{{ __('health.gender_'.$sex) }}</option>
                                    @endforeach
                                </select>
                            </label>
                            @foreach([
                                'min_age_years' => 'demographic_min_age',
                                'max_age_years' => 'demographic_max_age',
                                'low' => 'range_low',
                                'high' => 'range_high',
                                'critical_low' => 'critical_low',
                                'critical_high' => 'critical_high',
                            ] as $field => $label)
                                <label class="text-xs font-medium">
                                    {{ __('lab_workflow.'.$label) }}
                                    <input name="demographic_rules[{{ $index }}][{{ $field }}]"
                                           value="{{ old("demographic_rules.$index.$field", data_get($rule, $field)) }}"
                                           inputmode="decimal" class="mt-1 block w-full rounded-lg border-gray-300 bg-white dark:border-gray-600 dark:bg-gray-800" dir="ltr">
                                </label>
                            @endforeach
                            @error("demographic_rules.$index.*")
                                <span role="alert" class="text-sm text-red-700 dark:text-red-400 sm:col-span-5">{{ $message }}</span>
                            @enderror
                        </div>
                    @endfor
                    @error('demographic_rules')
                        <span role="alert" class="block text-sm text-red-700 dark:text-red-400">{{ $message }}</span>
                    @enderror
                </div>
            </fieldset>
            <fieldset class="space-y-2 rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                <legend class="px-1 text-sm font-semibold">{{ __('lab_workflow.formula_settings') }}</legend>
                <p class="text-xs text-gray-600 dark:text-gray-300">{{ __('lab_workflow.formula_hint') }}</p>
                <label class="block text-sm font-medium">
                    {{ __('lab_workflow.formula_expression') }}
                    <textarea name="formula_expression" maxlength="500" rows="2" dir="ltr"
                              class="mt-1 block w-full rounded-lg border-gray-300 bg-white font-mono dark:border-gray-600 dark:bg-gray-800">{{ old('formula_expression', data_get($editTest?->formula_definition, 'expression')) }}</textarea>
                    @error('formula_expression')
                        <span role="alert" class="block text-sm text-red-700 dark:text-red-400">{{ $message }}</span>
                    @enderror
                </label>
                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="text-sm font-medium">
                        {{ __('lab_workflow.formula_scale') }}
                        <input name="formula_scale" type="number" min="0" max="6"
                               value="{{ old('formula_scale', data_get($editTest?->formula_definition, 'scale', 2)) }}"
                               class="mt-1 block w-full rounded-lg border-gray-300 bg-white dark:border-gray-600 dark:bg-gray-800" dir="ltr">
                    </label>
                    <label class="text-sm font-medium">
                        {{ __('lab_workflow.formula_unit') }}
                        <input name="formula_unit" maxlength="50"
                               value="{{ old('formula_unit', data_get($editTest?->formula_definition, 'unit')) }}"
                               class="mt-1 block w-full rounded-lg border-gray-300 bg-white dark:border-gray-600 dark:bg-gray-800">
                    </label>
                </div>
            </fieldset>
            <label class="flex items-center gap-2 text-sm">
                <input type="hidden" name="is_active" value="0">
                <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $editTest?->is_active ?? true))>
                {{ __('lab_workflow.active_test') }}
            </label>
            <button class="rounded-lg bg-teal-700 px-4 py-2 font-semibold text-white">{{ __('lab_workflow.save_test') }}</button>
        </form>

        <ul class="divide-y divide-gray-200 overflow-hidden rounded-xl border border-gray-300 dark:divide-gray-700 dark:border-gray-700">
            @forelse($tests as $test)
                <li class="flex flex-wrap items-center justify-between gap-2 p-4">
                    <span>
                        <bdi>{{ $test->code }}</bdi> · {{ $test->name }} · <bdi dir="ltr">PKR {{ number_format($test->price_paisa / 100, 2) }}</bdi>
                        @if($test->reference_range)
                            · {{ __('lab_workflow.reference_range') }}
                            <bdi dir="ltr">{{ $test->reference_range['low'] }}–{{ $test->reference_range['high'] }} {{ $test->reference_range['unit'] ?? '' }}</bdi>
                            @if(data_get($test->reference_range, 'demographic_rules'))
                                · {{ trans_choice('lab_workflow.demographic_rule_count', count($test->reference_range['demographic_rules']), ['count' => count($test->reference_range['demographic_rules'])]) }}
                            @endif
                        @endif
                        @if($test->formula_definition)
                            · {{ __('lab_workflow.derived_formula') }}
                            <bdi dir="ltr">{{ $test->formula_definition['expression'] }}</bdi>
                        @endif
                        @unless($test->is_active) · {{ __('lab_workflow.inactive') }} @endunless
                    </span>
                    <a href="{{ route('health.lab.catalogue.edit', $test) }}" class="font-semibold text-teal-700 underline dark:text-teal-300">{{ __('lab_workflow.edit_test') }}</a>
                </li>
            @empty
                <li class="p-4">{{ __('lab_workflow.no_tests') }}</li>
            @endforelse
        </ul>
        {{ $tests->links() }}
    </section>
</x-health-layout>
