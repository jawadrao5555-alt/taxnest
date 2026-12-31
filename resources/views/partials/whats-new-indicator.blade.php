@php
    [$single, $plural] = match (app()->getLocale()) {
        'ur' => ['نیا اعلان', 'نئے اعلانات'],
        'rur' => ['naya elaan', 'naye elaan'],
        default => ['new announcement', 'new announcements'],
    };
@endphp
<button type="button" x-show="unseen > 0" x-cloak
        data-notice-refresh="{{ route($historyRoute, ['bell' => 'live'], false) }}"
        data-context="{{ implode(':', [$panel, $noticeUser->id, $noticeCompany->id, (int) $writable]) }}"
        data-defer="{{ (int) ($defer || !$writable) }}"
        @click="bellOpen = false; window.dispatchEvent(new CustomEvent('open-whats-new-detail', { detail: { id: unreadIds[0] } }))"
        :title="noticeTitle" :aria-label="noticeTitle + ' · ' + unseen + ' ' + (unseen === 1 ? @js($single) : @js($plural))"
        class="rounded-lg bg-amber-300 text-gray-950 font-bold px-2 py-1 text-xs leading-tight"
        style="color:#291800;background:#ffda73;max-width:9rem">
    <span aria-live="polite" aria-atomic="true"><span x-text="unseen"></span>
        <span x-text="unseen === 1 ? @js($single) : @js($plural)"></span></span>
    <span x-text="noticeTitle" class="hidden xl:block truncate text-[11px]"></span>
</button>
<script src="{{ asset('js/whats-new-refresh.js') }}" defer></script>
