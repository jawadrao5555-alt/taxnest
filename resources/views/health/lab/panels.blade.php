<x-health-layout>
    <section class="mx-auto max-w-4xl space-y-5 px-4 py-6 sm:px-6">
        <a href="{{ route('health.lab.catalogue') }}" class="text-sm font-semibold text-teal-700 underline dark:text-teal-300">{{ __('lab_workflow.catalogue') }}</a>
        <h1 class="text-2xl font-bold">{{ __('lab_panels.title') }}</h1>
        <p>{{ __('lab_panels.price_note') }}</p>
        @foreach($errors->all() as $error)
            <p role="alert" class="text-red-800 dark:text-red-300">{{ $error }}</p>
        @endforeach
        @if($tests->isNotEmpty())
            <form method="POST" action="{{ $editPanel ? route('health.lab.panels.update', $editPanel) : route('health.lab.panels.store') }}" class="space-y-4 rounded-xl border border-gray-300 p-4 dark:border-gray-700">
                @csrf
                @if($editPanel) @method('PATCH') @endif
                <h2 class="font-semibold">{{ __('lab_panels.'.($editPanel ? 'edit' : 'new')) }}</h2>
                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="text-sm font-medium">
                        {{ __('lab_panels.code') }}
                        <input name="code" value="{{ old('code', $editPanel?->code) }}" maxlength="32" class="mt-1 block w-full rounded-lg border-gray-300 bg-white dark:border-gray-600 dark:bg-gray-800" dir="ltr" required>
                    </label>
                    <label class="text-sm font-medium">
                        {{ __('lab_panels.name') }}
                        <input name="name" value="{{ old('name', $editPanel?->name) }}" maxlength="120" class="mt-1 block w-full rounded-lg border-gray-300 bg-white dark:border-gray-600 dark:bg-gray-800" required>
                    </label>
                </div>
                <fieldset>
                    <legend class="font-semibold">{{ __('lab_workflow.select_tests') }}</legend>
                    <ul class="grid gap-2 sm:grid-cols-2">
                        @foreach($tests as $test)
                            <li><label class="flex items-start gap-2">
                                <input type="checkbox" name="test_ids[]" value="{{ $test->id }}" @checked(in_array($test->id, (array) old('test_ids', $members)))>
                                <span><bdi>{{ $test->code }}</bdi> · {{ $test->name }} @unless($test->is_active) · {{ __('lab_workflow.inactive') }} @endunless</span>
                            </label></li>
                        @endforeach
                    </ul>
                </fieldset>
                <label class="flex items-center gap-2">
                    <input type="hidden" name="is_active" value="0">
                    <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $editPanel?->is_active ?? true))> {{ __('lab_panels.active') }}
                </label>
                <button class="rounded-lg bg-teal-700 px-4 py-2 font-semibold text-white">{{ __('lab_panels.save') }}</button>
                @if($editPanel)
                    <a href="{{ route('health.lab.panels') }}" class="text-sm font-semibold text-teal-700 underline dark:text-teal-300">{{ __('lab_panels.new') }}</a>
                @endif
            </form>
        @else
            <p>{{ __('lab_workflow.no_tests') }}</p>
        @endif

        <ul class="divide-y divide-gray-200 rounded-xl border border-gray-300 dark:divide-gray-700 dark:border-gray-700">
            @forelse($panels as $panel)
                <li class="flex flex-wrap items-center justify-between gap-2 p-4">
                    <span><bdi>{{ $panel->code }}</bdi> · {{ $panel->name }} · {{ __('lab_panels.count', ['count' => $panel->tests_count]) }} @unless($panel->is_active) · {{ __('lab_workflow.inactive') }} @endunless</span>
                    <a href="{{ route('health.lab.panels.edit', $panel) }}" class="font-semibold text-teal-700 underline dark:text-teal-300">{{ __('lab_panels.edit') }}</a>
                </li>
            @empty
                <li class="p-4">{{ __('lab_panels.empty') }}</li>
            @endforelse
        </ul>
        {{ $panels->links() }}
    </section>
</x-health-layout>
