@php
    [$single, $plural, $dismiss] = match (app()->getLocale()) {
        'ur' => ['نیا اعلان', 'نئے اعلانات', 'جھلک بند کریں'],
        'rur' => ['naya elaan', 'naye elaan', 'Jhalak band karein'],
        default => ['new announcement', 'new announcements', 'Dismiss preview'],
    };
    $prompt = !$writable || ($fbrDecisionCard ?? false) ? 'none' : ($defer ? 'preview' : 'modal');
@endphp
{{-- During billing, expand inside the existing header only. No overlay, focus
     change or read receipt. The close button dismisses just this preview. --}}
<div x-show="unseen > 0" x-cloak
     x-data="{ previewId: null,
         get headline() {
             const id = this.previewId || this.unreadIds[0];
             return this.$el.closest('[data-notice-bell]').querySelector('[data-notice-id=&quot;' + id + '&quot;]')?.dataset.noticeTitle || '';
         }
     }"
     @notice-preview.window="if (unreadIds.includes($event.detail)) previewId = $event.detail"
     @open-whats-new-detail.window="previewId = null"
     x-effect="if (previewId && !unreadIds.includes(previewId)) previewId = null"
     class="inline-flex items-center rounded-lg text-xs font-bold leading-tight"
     :style="{ backgroundColor: previewId ? '#fff1b5' : '#ffda73', boxShadow: previewId ? 'inset 0 0 0 2px #ed9400' : 'none' }"
     style="color:#291800;max-width:clamp(7rem,32vw,11rem)">
    <button type="button" class="min-w-0 px-2 py-1"
            data-notice-refresh="{{ route($historyRoute, ['bell' => 'live'], false) }}"
            data-context="{{ implode(':', [$panel, $noticeUser->id, $noticeCompany->id, (int) $writable]) }}"
            data-prompt="{{ $prompt }}"
            @click="bellOpen = false; window.dispatchEvent(new CustomEvent('open-whats-new-detail', { detail: { id: previewId || unreadIds[0] } }))"
            :title="headline" :aria-label="headline + ' · ' + unseen + ' ' + (unseen === 1 ? @js($single) : @js($plural))">
        <span role="status" aria-atomic="true">
            <span x-text="unseen"></span>
            <span x-text="unseen === 1 ? @js($single) : @js($plural)"></span>
            <span x-text="headline" class="truncate text-[11px]" :class="previewId ? 'block' : 'hidden xl:block'"></span>
        </span>
    </button>
    <button type="button" x-show="previewId" x-cloak @click="previewId = null"
            class="shrink-0 px-2 py-1 text-lg" aria-label="{{ $dismiss }}">×</button>
</div>
<script src="{{ asset('js/whats-new-refresh.js?v=2') }}" defer></script>
