<script src="{{ asset('js/kot-alerts.js') }}?v=1"></script>
<aside @keydown.enter.stop @keydown.space.stop x-cloak data-kot-status-banner aria-label="Kitchen printer notifications"
       x-data="kotAlerts('{{ auth('pos')->user()?->company_id }}.{{ auth('pos')->id() }}', '{{ route('pos.api.kot-slip-received') }}', '{{ csrf_token() }}')"
       x-show="kotStatusJobs.length || kotActionRequired.length || $refs.details?.open"
       class="flex shrink-0 items-center gap-2 px-2 text-xs bg-white dark:bg-gray-900">
    <button type="button" aria-haspopup="dialog" aria-controls="kot-details"
            class="rounded-lg px-3 py-2 font-bold" x-ref="badge"
            :class="unresolved.length || kotActionRequired.length ? 'bg-amber-100 text-amber-950' : 'bg-gray-100 text-gray-800'"
            @click="dismiss(); $refs.details.showModal()">
        KOT · <span x-text="unresolved.length || kotActionRequired.length || 'Status'"></span>
    </button>
    <span role="status" class="truncate" x-text="notice ? 'Check kitchen printer' : ''"></span>
    <button type="button" x-show="notice" class="px-3 py-2 font-bold" aria-label="Dismiss KOT warning"
            @click="dismiss(); $refs.badge.focus()">×</button>
    <dialog id="kot-details" x-ref="details" aria-labelledby="kot-title" @keydown.stop
            @close="$refs.badge.focus()" style="margin:auto;width:min(94vw,30rem);max-height:78dvh;overflow:auto"
            class="rounded-xl bg-white text-gray-900 shadow-xl">
        <div class="sticky top-0 bg-white flex items-center justify-between p-3">
            <h2 id="kot-title" class="font-bold">Kitchen print jobs</h2>
            <button type="button" class="p-2" @click="$refs.details.close()">Close</button>
        </div>
        <p role="status" class="px-3" x-text="message"></p>
        <ul class="p-3 space-y-2">
            <template x-for="job in kotStatusJobs" :key="job.fingerprint">
                <li class="rounded-lg p-2 break-words" :class="received(job) || job.state !== 'action_required' ? 'bg-gray-100' : 'bg-amber-100'">
                    <strong x-text="'#' + job.id + ' · ' + (job.printer || 'Unassigned') + (job.restaurant_order_id ? ' · Order #' + job.restaurant_order_id : '') + (job.branch_id ? ' · Branch #' + job.branch_id : '')"></strong>
                    <p x-text="job.label"></p>
                    <p x-show="received(job)">Slip received by staff · printer result unchanged</p>
                    <button type="button" class="p-2 underline font-semibold" :disabled="busy"
                            x-show="job.can_confirm && !received(job)" @click="confirmSlip(job)"
                            :aria-label="'I received this slip for job #' + job.id + ' on ' + job.printer">I received this slip</button>
                </li>
            </template>
        </ul>
        @include('pos.partials.kot-action-required-banner', ['canOfferKotReprint' => $canOfferKotReprint])
    </dialog>
</aside>
