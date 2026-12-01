<x-health-layout>
    <section class="mx-auto max-w-3xl space-y-5 px-4 py-6 sm:px-6">
        <a href="{{ route('health.lab') }}" class="text-sm font-semibold text-teal-700 underline dark:text-teal-300">{{ __('health.nav_lab') }}</a>
        <h1 class="text-2xl font-bold">{{ __('lab_ims_receipt.title') }}</h1>
        <form method="GET" action="{{ route('health.lab.ims-receipts') }}" class="flex flex-wrap items-end gap-2">
            <label class="grow text-sm font-medium">
                {{ __('lab_ims_receipt.bill_id') }}
                <input name="bill" value="{{ $bill }}" required maxlength="64" dir="ltr"
                       class="mt-1 block w-full rounded-lg border-gray-300 bg-white dark:border-gray-600 dark:bg-gray-800">
            </label>
            <button class="rounded-lg bg-teal-700 px-4 py-2 font-semibold text-white">{{ __('lab_workflow.search') }}</button>
            @error('bill')
                <p role="alert" class="w-full text-sm text-red-700 dark:text-red-400">{{ $message }}</p>
            @enderror
        </form>

        @if($bill !== '')
            <ul class="divide-y divide-gray-200 rounded-lg border border-gray-300 dark:divide-gray-700 dark:border-gray-700">
                @forelse($matches as $match)
                    <li class="flex flex-wrap items-center justify-between gap-3 p-4">
                        <div>
                            <p class="font-semibold">{{ __('lab_ims_receipt.'.$match['environment']) }} · {{ __('lab_ims_receipt.'.$match['status']) }}</p>
                            <p class="text-sm">{{ __('lab_ims_receipt.branch', ['id' => $match['branchId']]) }}</p>
                            <p class="break-all text-sm" dir="ltr">{{ $match['reference'] }}</p>
                        </div>
                        @if($match['status'] === 'ims_local_accepted')
                            <a href="{{ route('health.lab.ims-receipts.show', $match['reference']) }}" class="font-semibold text-teal-700 underline dark:text-teal-300">{{ __('lab_ims_receipt.open') }}</a>
                        @endif
                    </li>
                @empty
                    <li class="p-4">{{ __('lab_ims_receipt.no_match') }}</li>
                @endforelse
            </ul>
        @endif
    </section>
</x-health-layout>
