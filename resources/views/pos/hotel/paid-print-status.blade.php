<x-pos-layout>
<main class="max-w-3xl mx-auto p-6 space-y-4">
    <h1 class="text-xl font-semibold">{{ __('hotel_billing.title') }} · {{ __('pos.tr_print_in_parts') }}</h1>
    @if($row->status === 'ready')
        <a class="rounded bg-indigo-700 text-white px-3 py-2" href="{{ route('pos.hotel.paid-print.download', [$row->id, 1]) }}">{{ __('pos.download_pdf') }}</a>
    @elseif($row->status === 'revoked')
        <p role="alert">{{ __('pos.custom_access_denied') }}</p>
    @else
        <p role="status">{{ __('pos.hotel_print_queued') }}</p>
        @if($retry)
        <form method="POST" action="{{ route('pos.hotel.paid-print.retry', $row->id) }}">
            @csrf
            <button class="rounded bg-indigo-700 text-white px-3 py-2">{{ __('pos_history.archive_continue') }}</button>
        </form>
        @endif
        <a class="underline" href="{{ route('pos.hotel.paid-print.status', $row->id) }}">{{ __('pos_history.archive_refresh') }}</a>
    @endif
    <p><a class="underline" href="{{ route('pos.hotel.folios') }}">{{ __('hotel_billing.title') }}</a></p>
</main>
</x-pos-layout>
