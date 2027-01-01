@php
    [$single, $plural, $dismiss] = match (app()->getLocale()) {
        'ur' => ['نیا اعلان', 'نئے اعلانات', 'جھلک بند کریں'],
        'rur' => ['naya elaan', 'naye elaan', 'Jhalak band karein'],
        default => ['new notice', 'new notices', 'Dismiss preview'],
    };
    $prompt = !$writable || ($fbrDecisionCard ?? false) ? 'none' : ($defer ? 'preview' : 'modal');
@endphp
{{-- During billing, expand inside the existing header only. No overlay, focus
     change or read receipt. The close button dismisses just this preview. --}}
<style>
    /* Leave space for the mandatory management chip and profile action. */
    @media (min-width: 640px) {
        [data-tn-topnav="fbr"].tn-impersonated-header [data-notice-indicator] {
            max-width: 96px;
            font-size: 11px;
            line-height: 13px;
        }
    }
    @media (min-width: 1280px) {
        [data-notice-indicator] [data-notice-headline] { display: block; }
    }
    @media (max-width: 639px) {
        /* The mobile FBR management bar also carries mandatory lock/exit
           controls. Keep the count inside the bell footprint on that bar. */
        [data-tn-topnav="fbr"].tn-impersonated-header [data-notice-indicator] {
            display: none;
        }
        [data-tn-topnav="fbr"].tn-impersonated-header [data-tn-topnav-control="notification"] [x-text="unseen"] {
            position: absolute;
            top: 0;
            right: 0;
            clip: auto;
            width: auto;
            min-width: 17px;
            height: 17px;
            margin: 0;
            padding-inline: 3px;
            border-radius: 9px;
            font-size: 11px;
            font-weight: bold;
            line-height: 17px;
            background: #ffda73;
            color: #291800;
            pointer-events: none;
        }
        [data-notice-bell] [data-notice-indicator] {
            max-width: min(19vw, 74px);
            font-size: 11px;
            line-height: 13px;
        }
        [data-notice-indicator] > button { padding: 2px 3px; }
        [data-notice-indicator] > button:last-child { width: 24px; min-height: 32px; }
        [data-notice-bell] > [data-tn-topnav-control="notification"] { padding-inline: 2px; }
    }
</style>
<span data-notice-indicator x-show="unseen > 0" x-cloak
     x-data="{ previewId: null,
         get headline() {
             const id = this.previewId || this.unreadIds[0];
             return this.$el.closest('[data-notice-bell]').querySelector('[data-notice-id=&quot;' + id + '&quot;]')?.dataset.noticeTitle || '';
         }
     }"
     @notice-preview.window="if (unreadIds.includes($event.detail)) previewId = $event.detail"
     @open-whats-new-detail.window="previewId = null"
     x-effect="if (previewId && !unreadIds.includes(previewId)) previewId = null"
     class="inline-flex items-center rounded-lg text-xs font-bold leading-tight max-w-44"
     :style="{ backgroundColor: previewId ? '#fff1b5' : '#ffda73', boxShadow: previewId ? 'inset 0 0 0 2px #ed9400' : 'none' }"
     style="color:#291800;order:-1">
    <button type="button" class="min-w-0 px-2 py-1"
            data-notice-refresh="{{ route($historyRoute, ['bell' => 'live'], false) }}"
            data-context="{{ implode(':', [$panel, $noticeUser->id, $noticeCompany->id, (int) $writable]) }}"
            data-prompt="{{ $prompt }}"
            @click="bellOpen = false; window.dispatchEvent(new CustomEvent('open-whats-new-detail', { detail: { id: previewId || unreadIds[0] } }))"
            :title="headline" :aria-label="headline + ' · ' + unseen + ' ' + (unseen === 1 ? @js($single) : @js($plural))">
        <span aria-live="polite" aria-atomic="true">
            <span x-text="unseen"></span>
            <span x-text="unseen === 1 ? @js($single) : @js($plural)"></span>
            <span data-notice-headline x-text="headline" class="truncate text-[11px]" :class="previewId ? 'block' : 'hidden'"></span>
        </span>
    </button>
    <button type="button" x-show="previewId" x-cloak @click="previewId = null"
            class="shrink-0 px-2 py-1 text-lg" aria-label="{{ $dismiss }}">×</button>
</span>
<script src="{{ asset('js/whats-new-refresh.js?v=2') }}" defer></script>
