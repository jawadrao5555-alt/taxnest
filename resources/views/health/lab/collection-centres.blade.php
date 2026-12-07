<x-health-layout>
    <section class="mx-auto max-w-4xl space-y-5 px-4 py-6 sm:px-6">
        <a href="{{ route('health.lab.catalogue') }}" class="text-sm font-semibold text-teal-700 underline dark:text-teal-300">{{ __('lab_workflow.catalogue') }}</a>
        <h1 class="text-2xl font-bold">{{ __('lab_centres.title') }}</h1>
        @foreach($errors->all() as $error)
            <p role="alert" class="text-red-800 dark:text-red-300">{{ $error }}</p>
        @endforeach
        <form method="POST" action="{{ $editCentre ? route('health.lab.collection-centres.update', $editCentre) : route('health.lab.collection-centres.store') }}" class="space-y-4 rounded-xl border border-gray-300 p-4 dark:border-gray-700">
            @csrf
            @if($editCentre)
                @method('PATCH')
            @endif
            <h2 class="font-semibold">{{ __('lab_centres.'.($editCentre ? 'edit' : 'new')) }}</h2>
            <div class="grid gap-3 sm:grid-cols-2">
                <label class="text-sm font-medium">
                    {{ __('lab_centres.code') }}
                    <input name="code" value="{{ old('code', $editCentre?->code) }}" maxlength="32" class="mt-1 block w-full rounded-lg border-gray-300 bg-white dark:border-gray-600 dark:bg-gray-800" dir="ltr" required>
                </label>
                <label class="text-sm font-medium">
                    {{ __('lab_centres.name') }}
                    <input name="name" value="{{ old('name', $editCentre?->name) }}" maxlength="120" class="mt-1 block w-full rounded-lg border-gray-300 bg-white dark:border-gray-600 dark:bg-gray-800" required>
                </label>
            </div>
            @if($branches->isNotEmpty())
                <label class="block text-sm font-medium">
                    {{ __('lab_workflow.branch') }}
                    <select name="branch_id" class="mt-1 block w-full rounded-lg border-gray-300 bg-white dark:border-gray-600 dark:bg-gray-800" required>
                        <option value="">{{ __('lab_workflow.choose') }}</option>
                        @foreach($branches as $branch)
                            <option value="{{ $branch->id }}" @selected(old('branch_id', $editCentre?->branch_id) == $branch->id)>{{ $branch->name }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <label class="flex items-center gap-2 text-sm">
                <input type="hidden" name="is_active" value="0">
                <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $editCentre?->is_active ?? true))>
                {{ __('lab_centres.active') }}
            </label>
            <div class="flex flex-wrap items-center gap-3">
                <button class="rounded-lg bg-teal-700 px-4 py-2 font-semibold text-white">{{ __('lab_centres.save') }}</button>
                @if($editCentre)
                    <a href="{{ route('health.lab.collection-centres') }}" class="font-semibold text-teal-700 underline dark:text-teal-300">{{ __('lab_centres.new') }}</a>
                @endif
            </div>
        </form>
        <ul class="divide-y divide-gray-200 rounded-xl border border-gray-300 dark:divide-gray-700 dark:border-gray-700">
            @forelse($centres as $centre)
                <li class="flex flex-wrap items-center justify-between gap-2 p-4">
                    <span><bdi>{{ $centre->code }}</bdi> · {{ $centre->name }}@if($centre->branch) · {{ $centre->branch->name }}@endif @unless($centre->is_active) · {{ __('lab_workflow.inactive') }} @endunless</span>
                    <a href="{{ route('health.lab.collection-centres.edit', $centre) }}" class="font-semibold text-teal-700 underline dark:text-teal-300">{{ __('lab_centres.edit') }}</a>
                </li>
            @empty
                <li class="p-4">{{ __('lab_centres.empty') }}</li>
            @endforelse
        </ul>
        {{ $centres->links() }}
    </section>
</x-health-layout>
