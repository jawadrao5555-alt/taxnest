@foreach($whatsNewList as $wnu)
    <button type="button" data-notice-id="{{ $wnu->id }}" data-notice-title="{{ $wnu->customerTitle() }}"
            x-data="{ rowUnseen: {{ in_array($wnu->id, $whatsNewSeenIds) ? 'false' : 'true' }} }"
            @whats-new-seen.window="if ($event.detail.id === {{ (int) $wnu->id }}) rowUnseen = false"
            @click="bellOpen = false; window.dispatchEvent(new CustomEvent('open-whats-new-detail', { detail: { id: {{ (int) $wnu->id }} } }))"
            class="block w-full px-4 py-3 text-left {{ $blue ? 'hover:bg-blue-50 dark:hover:bg-blue-900/20' : 'hover:bg-purple-50 dark:hover:bg-purple-900/20' }} transition cursor-pointer">
        <div class="flex items-center justify-between gap-2">
            <p class="text-[13px] font-semibold text-gray-800 dark:text-gray-100">{{ $wnu->customerTitle() }} <x-wn-type-badge :update="$wnu" /></p>
            <span x-show="rowUnseen" x-cloak class="flex-shrink-0 px-1.5 py-0.5 rounded-full bg-red-500 text-white text-[9px] font-bold uppercase">{{ __('pos.new_word') }}</span>
        </div>
        <p class="text-[10px] text-gray-400 mt-0.5">{{ $wnu->created_at->format('d M Y') }}</p>
        @if($wnu->image_path ?? null)
            <img src="{{ asset('storage/' . $wnu->image_path) }}" alt="{{ __('pos.update_image_alt') }}" loading="lazy"
                 class="w-full rounded-lg border border-gray-200 dark:border-gray-700 mt-1.5 cursor-zoom-in"
                 onclick="window.open(this.src, '_blank')">
        @endif
        <ul class="mt-1.5 space-y-1">
            @foreach(($wnu->customerPoints() ?? []) as $wnp)
                <li class="flex items-start gap-1.5 text-[12px] text-gray-600 dark:text-gray-300">
                    <svg class="w-3 h-3 mt-0.5 flex-shrink-0 text-purple-600" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                    <span>{{ $wnp }}</span>
                </li>
            @endforeach
        </ul>
    </button>
@endforeach