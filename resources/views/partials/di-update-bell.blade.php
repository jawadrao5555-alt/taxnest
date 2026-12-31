                        @if(isset($diUpdateState))
                        {{-- What's New bell — opening history does NOT mark anything seen. --}}
                        <div class="relative flex items-center" data-notice-bell
                             @notice-snapshot="unreadIds = $event.detail; unseen = unreadIds.length"
                             x-data="{ bellOpen: false, unseen: {{ (int) $whatsNewUnseenCount }}, unreadIds: {{ Js::from($whatsNewUnseenIds) }},
                                }" @click.outside="bellOpen = false" @whats-new-seen.window="unreadIds = unreadIds.filter(id => Number(id) !== Number($event.detail.id)); unseen = unreadIds.length">
                            @include('partials.whats-new-indicator', [
                                'historyRoute' => 'di.whats-new.history', 'panel' => 'di',
                                'noticeUser' => $diUpdateUser, 'noticeCompany' => $diUpdateCompany,
                                'writable' => $diUpdateCanAcknowledge, 'defer' => $tnInvoiceEditor || $tnInvoiceHeaderInPage,
                            ])
                            <button type="button" data-tn-topnav-control="notification" @click="bellOpen = !bellOpen" title="{{ __('pos.ti_app_updates') }}" class="relative p-2 rounded-xl text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-800 transition cursor-pointer">
                                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/></svg>
                                {{-- Keep the list action's count accessible independently of the latest-detail action. --}}
                                <span class="sr-only">{{ __('pos.ti_app_updates') }}</span>
                                <span x-show="unseen > 0" x-cloak x-text="unseen" class="sr-only"></span>
                            </button>

                            <div data-notice-menu x-show="bellOpen" x-cloak
                                 x-transition:enter="transition ease-out duration-150"
                                 x-transition:enter-start="opacity-0 -translate-y-2 scale-95"
                                 x-transition:enter-end="opacity-100 translate-y-0 scale-100"
                                 x-transition:leave="transition ease-in duration-100"
                                 x-transition:leave-start="opacity-100"
                                 x-transition:leave-end="opacity-0 scale-95"
                                 class="profile-dropdown absolute right-0 top-full mt-2 w-80 bg-white dark:bg-gray-900 rounded-xl shadow-2xl shadow-black/20 border border-gray-200/80 dark:border-gray-700/80 overflow-hidden z-[100]">
                                <div class="px-4 py-3 border-b border-gray-100 dark:border-gray-800" style="background: linear-gradient(to right, hsla(var(--accent-h), var(--accent-s), 95%, 1), hsla(var(--accent-h), var(--accent-s), 92%, 1))">
                                    <p class="text-sm font-bold text-gray-900 dark:text-white">{{ __('pos.app_updates_heading') }}</p>
                                    <p class="text-[11px] text-gray-500 dark:text-gray-400">{{ __('pos.app_updates_subtitle') }}</p>
                                </div>
                                <div data-notice-rows class="max-h-96 overflow-y-auto divide-y divide-gray-100 dark:divide-gray-800">
                                    @include('partials.whats-new-rows', ['blue' => false])
                                </div>
                                <a href="{{ route('di.whats-new.history') }}" class="block px-4 py-3 text-sm font-semibold text-purple-700 dark:text-purple-300">
                                    {{ __('pos.view_all_arrow') }}
                                </a>
                            </div>
                        </div>
                        @endif
