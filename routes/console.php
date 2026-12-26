<?php
// Derived source-presence evidence only. No source deletion, invoice replay or messages.
\Illuminate\Support\Facades\Schedule::command('diagnostics:observe-sources')->dailyAt('03:15')->withoutOverlapping();
// Durable, bounded drain. Overlapping runners also take per-record database locks.
\Illuminate\Support\Facades\Schedule::command('pos:federal-outbox')->everyMinute()->withoutOverlapping();

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Jobs\NightlyComplianceCronJob;
use App\Jobs\CheckFbrTokenExpiryJob;
use App\Jobs\SyncPosOfflineInvoicesJob;
use App\Jobs\SyncFbrPosOfflineInvoicesJob;
use App\Jobs\CheckTrialExpiryJob;

Schedule::command('pos:whatsapp-drain --limit=5')->everyMinute()->withoutOverlapping(5);

// This background command never publishes a build or changes tenant settings.
Artisan::command('agent:refresh-download', function () {
    \App\Services\AgentReleaseInventory::refresh();
})->purpose('Refresh an active Windows download cache from verified published assets');
Schedule::command('agent:refresh-download')->everyMinute()->withoutOverlapping(2)->runInBackground();

// Optional support copies: expiry reads deny immediately; cleanup uses bounded idempotent batches.
Schedule::command('local-support-copies:cleanup --limit=100')->everyFiveMinutes()->withoutOverlapping(5);
Schedule::command('caller-id:prune')->everyFiveMinutes()
    ->when(fn () => config('features.enable_caller_id_pruning') === true)
    ->withoutOverlapping(5);
Schedule::command('audit-packs:prune --limit=100')->everyFiveMinutes()->withoutOverlapping(5);
Schedule::call(function () {
    if (\Illuminate\Support\Facades\Schema::hasTable(\App\Services\PosReconciliationArchive::TABLE)) {
        \App\Services\PosReconciliationArchive::prune();
    }
})->everyFifteenMinutes()->name('pos-reconciliation-archive-retention')->withoutOverlapping(5);
Schedule::call(function () {
    if (\Illuminate\Support\Facades\Schema::hasTable(\App\Services\HotelPaidPrintSnapshot::TABLE)) {
        \App\Services\HotelPaidPrintSnapshot::prune();
    }
})->everyFifteenMinutes()->name('hotel-paid-print-retention')->withoutOverlapping(5);

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Bounded diagnostic retention; no print jobs or customer data are modified.
Schedule::call(function () {
    if (\Illuminate\Support\Facades\Schema::hasTable('pos_print_evidence')) {
        \App\Services\PrintJobEvidence::prune(1000);
    }
})->everyFiveMinutes()->name('print-evidence-retention')->withoutOverlapping();

Schedule::call(fn () => \App\Services\PraAgentDiagnosticEvidence::prune())
    ->everyFiveMinutes()->name('pra-diagnostic-sample-retention')->withoutOverlapping();

// Keep a bounded, non-identifying history even when nobody opens Daily Ops.
Schedule::call(fn () => app(\App\Services\LiveOps\PlatformSamples::class)->capture())
    ->everyFiveMinutes()->name('live-ops-platform-samples')->withoutOverlapping(4);

// Scheduler heartbeat: records the last time the cron actually fired so the
// admin System Control page can show whether background jobs run on prod.
Schedule::call(function () {
    \App\Models\SystemSetting::set(
        'scheduler_last_heartbeat',
        now()->toDateTimeString(),
        'Last time the Laravel scheduler (schedule:run cron) executed.'
    );
})->everyFifteenMinutes()->name('scheduler-heartbeat');

// Queue heartbeat: dispatched to the database queue every five minutes; the
// timestamp is only written when a queue WORKER processes the job, so the
// admin System Control page can detect a dead worker even while cron is fine.
Schedule::job(new \App\Jobs\QueueHeartbeatJob)->everyFiveMinutes()->name('queue-heartbeat');

// Stale-heartbeat watchdog: if the queue worker dies while cron is still
// alive, email every admin (synchronously — the dead queue can't deliver it).
// Throttled to once per 12h; the admin-panel banner covers the rest.
Schedule::call(function () {
    try {
        $warn = \App\Services\HeartbeatHealth::warning();
        if (!$warn || !$warn['queue_stale'] || !\App\Services\HeartbeatHealth::shouldNotify()) {
            return;
        }

        $emails = \App\Models\AdminUser::whereNotNull('email')
            ->where('email', '!=', '')
            ->pluck('email')->unique()->values();
        if ($emails->isEmpty()) {
            return;
        }

        $lastBeat = $warn['queue_at'] ? $warn['queue_at']->format('Y-m-d H:i') . ' (' . $warn['queue_at']->diffForHumans() . ')' : 'never recorded';
        $body = "The queue worker on the live server appears to have stopped.\n\n"
            . "Last queue heartbeat: {$lastBeat}\n"
            . "Queued emails (consultant alerts, invoice shares) are silently piling up in the jobs table until the worker runs again.\n\n"
            . "Check the crontab on the live server (cPanel -> Cron Jobs): the queue-worker entry must exist alongside the every-minute schedule:run entry.\n"
            . 'System status: ' . route('saas.admin.system') . "\n\n"
            . 'TaxNest';

        \Illuminate\Support\Facades\Mail::raw($body, function ($m) use ($emails) {
            $m->to($emails->all())->subject('WARNING: TaxNest queue worker has stopped');
        });

        \App\Services\MailHealth::recordSuccess();
        \App\Services\HeartbeatHealth::markNotified();
    } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::warning('Heartbeat watchdog email failed', ['error' => $e->getMessage()]);
        \App\Services\MailHealth::recordFailure('Queue-worker stale-heartbeat alert', $e);
    }
})->everyFifteenMinutes()->name('heartbeat-watchdog');

// Support-mailbox health probe: try an IMAP connect every 15 min so the admin
// banner appears/clears proactively even when nobody opens the Support Inbox.
// Only runs when SUPPORT_MAIL_PASSWORD is configured; the service records
// SupportMailHealth failure/success internally and this never throws.
Schedule::call(function () {
    try {
        $svc = app(\App\Services\SupportMailService::class);
        if ($svc->isConfigured()) {
            $svc->probeConnection();
        }
    } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::warning('Support mailbox health probe failed unexpectedly', ['error' => $e->getMessage()]);
    }
})->everyFifteenMinutes()->name('support-mail-health-probe');

// Support-mailbox prolonged-outage watchdog: if the support@ IMAP mailbox has
// been failing for 6h+ (banner alone only helps admins who open the panel),
// email every admin synchronously via the noreply SMTP (no queue dependency).
// Throttled to once per 12h; throttle resets when the mailbox recovers.
Schedule::call(function () {
    try {
        if (!\App\Services\SupportMailHealth::shouldNotify()) {
            return;
        }

        $failure = \App\Services\SupportMailHealth::current();
        if (!$failure) {
            return;
        }

        $emails = \App\Models\AdminUser::whereNotNull('email')
            ->where('email', '!=', '')
            ->pluck('email')->unique()->values();
        if ($emails->isEmpty()) {
            return;
        }

        $since = $failure['at']
            ? \Illuminate\Support\Carbon::parse($failure['at'])->format('Y-m-d H:i') . ' (' . ($failure['ago'] ?? '') . ')'
            : 'unknown';
        $body = "The support@ mailbox (IMAP) on the live server has been unreachable for several hours.\n\n"
            . "Failing since: {$since}\n"
            . "Consecutive failed checks: {$failure['count']}\n"
            . 'Last error: ' . ($failure['error'] !== '' ? $failure['error'] : 'n/a') . "\n\n"
            . "New customer support emails are NOT reaching the Support Inbox until this is fixed.\n"
            . "Most common cause: the cPanel mailbox password changed (update SUPPORT_MAIL_PASSWORD) or the mail server is down.\n"
            . 'Support inbox: ' . route('saas.admin.support-inbox') . "\n\n"
            . 'TaxNest';

        \Illuminate\Support\Facades\Mail::raw($body, function ($m) use ($emails) {
            $m->to($emails->all())->subject('WARNING: TaxNest support mailbox has been down for hours');
        });

        \App\Services\MailHealth::recordSuccess();
        \App\Services\SupportMailHealth::markNotified();
    } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::warning('Support-mailbox watchdog email failed', ['error' => $e->getMessage()]);
        \App\Services\MailHealth::recordFailure('Support-mailbox outage alert', $e);
    }
})->everyFifteenMinutes()->name('support-mail-watchdog');

// Fix C: withoutOverlapping(120) — prevents a second queue:work from picking up a
// new dispatch while the job is still running (live cache store = database, which
// supports locks via cache_locks table, so no Redis needed).
// Fix D: moved from 02:00 to 02:30 to separate from the hourly pos:auto-dayclose
// (02:00) and CheckTrialExpiryJob (03:00), reducing concurrent connection load.
Schedule::job(new NightlyComplianceCronJob)->daily()->at('02:30')->withoutOverlapping(120);
Schedule::job(new CheckFbrTokenExpiryJob)->daily()->at('06:00');
Schedule::job(new SyncPosOfflineInvoicesJob)->everyTwoMinutes();
Schedule::job(new SyncFbrPosOfflineInvoicesJob)->everyTwoMinutes();
Schedule::command('pos:clean-zombie-tables')->everyFifteenMinutes();
// Overdue local-KOT handoff watchdog: recover a shop-PC slip the agent never
// acknowledged without waiting for the next claim poll.
Schedule::command('print:expire-local-handoffs')->everyMinute()->withoutOverlapping();
// DRAP medicine catalogue (Task 1579): weekly re-sync keeps notified MRPs and
// effective dates current. The command only QUEUES the crawl (bulk queue, chunked
// self-requeue, cursor in medicine_catalogue_syncs) — live needs both the
// schedule:run cron and the taxnest-queue worker; idempotent to re-run.
Schedule::command('catalogue:sync-drap')->weeklyOn(0, '01:30');
// Watchdog: a deploy restarts taxnest-queue and drops the in-flight slice;
// --resume re-dispatches a stalled active run from its cursor (no-op otherwise).
Schedule::command('catalogue:sync-drap --resume')->everyFifteenMinutes();
Schedule::job(new CheckTrialExpiryJob)->dailyAt('03:00');
Schedule::command('trial:reminders')->dailyAt('08:00');
// Admin nudge: pending payment proofs whose auto-granted 10-day access ends
// within 2 days — verify before the reconciler locks a paying customer out.
Schedule::command('payment-proofs:expiry-reminders')->dailyAt('08:10');
// Storage hygiene: delete receipt FILES of proofs verified/rejected >12 months
// ago (DB rows kept for audit, file_pruned_at flagged). Rows stay reviewable.
Schedule::command('payment-proofs:prune')->dailyAt('04:30');
// DB hygiene: NULL the heavy rows_json/result_json of invoice import batches
// older than 30 days (summary counts stay for the import-history page).
Schedule::command('import-batches:prune')->dailyAt('04:45');
// Bulk AI photos are private temporary inputs; retain only the result metadata.
Schedule::command('bulk-ai-images:prune')->dailyAt('04:50');
// Bulk invoice ZIPs are multi-gigabyte and always rebuildable — the disk
// quota matters far more than keeping yesterday's archive around.
Schedule::command('invoice-zips:prune')->hourly();
// DomPDF only tidies away its image scratch files when a render finishes; a
// render that throws leaves them in the account's private /tmp forever, where
// nothing in the project can see them. Half a million of them once reached
// 7.9 GB. The known leaks are closed, so this should normally find nothing —
// it exists so the next unnoticed failure costs disk for an hour, not a week.
Schedule::command('pdf:prune-temp')->hourly()->withoutOverlapping();
// Rendering is the only slow part of a bulk invoice download, so it happens
// quietly in the background instead: by the time a shop asks for its archive
// the PDFs are already on disk and the download starts at once. The command
// stands aside while invoices are being filed, and does nothing once it has
// caught up.
Schedule::command('invoices:cache-pdfs --seconds=45')->everyFiveMinutes()->withoutOverlapping();
// Auto-close prior POS trading days for companies that opted into auto day-close.
// Each company picks its own auto-close time (never before its business-day cutoff).
// Inpatient bed-day and nursing charges. A ward that stops accruing is silent
// — the patient is still in the bed, the discharge bill is just short — so the
// run stamps its own timestamp and the pilot-readiness command reads THAT.
// Wrapped in a closure on purpose: the stamp can then only be written by the
// scheduler itself, so a hand-run of the command cannot fake a working cron.
Schedule::call(function () {
    // Only a SUCCESSFUL run may stamp. Artisan::call returns a status, it does
    // not throw, so stamping unconditionally would let a poster that failed
    // every night keep the readiness check green — the readiness check would
    // then be reporting healthy accrual precisely while charges are not
    // posting, which is the one thing it exists to catch.
    $exit = Artisan::call('health:ipd-daily-charges');

    if ($exit !== 0) {
        \Illuminate\Support\Facades\Log::error('health:ipd-daily-charges failed', ['exit' => $exit]);

        return;
    }

    \App\Models\SystemSetting::set(
        'health_ipd_daily_charges_last_run',
        now()->toDateTimeString(),
        'Last time the scheduler successfully posted inpatient bed-day and nursing charges.'
    );
})->dailyAt('00:20')->name('health-ipd-daily-charges')->withoutOverlapping(120);

Schedule::command('pos:auto-dayclose')->hourly()->withoutOverlapping();
// Task 676 — FBR twin: auto-close FBR POS trading days (same checkbox flag,
// product_type='fbrpos'), with the ZFC undispatched-deliveries skip.
Schedule::command('fbrpos:auto-dayclose')->hourly()->withoutOverlapping();
// Owner-facing agent-offline alert (Task 630, Frost & Brew): silent-print POS
// shops whose Desktop Agent has been offline >2h get ONE email per outage
// ("PC/agent chalu karein") — dedup via agent_offline_notified_at, cleared on
// the next heartbeat. Every 30 min keeps detection prompt without hammering.
Schedule::command('pos:agent-offline-alerts')->everyThirtyMinutes()->withoutOverlapping();
// Only Cloudflare-managed sites opt into zone monitoring and automatic repairs.
if (config('services.cloudflare.monitoring_enabled')) {
    Schedule::command('cloudflare:check-rocket-loader')->everyThirtyMinutes();
    Schedule::command('cloudflare:check-settings')->dailyAt('05:20');
}
// Logging-health watchdog: deploy-live.sh only checks LOG_LEVEL/laravel.log at
// deploy time — between deploys a quiet LOG_LEVEL=error or dead log file would
// go unnoticed for weeks. Daily end-to-end probe (Log::warning nonce must land
// in laravel.log); failures raise the LogHealth admin banner and email admins
// synchronously (Log:: alerts are useless when logging itself is dead).
Schedule::command('logs:health-check')->dailyAt('07:20');
// Task 1275 — FBR fail-queue threshold push: 5+ bills stuck unreported →
// admin/manager phones get "N bills FBR ko report nahi huay". Throttled to
// one alert per company per 6h inside the command.
Schedule::command('fbrpos:fail-queue-alerts')->everyThirtyMinutes()->withoutOverlapping();
// Task 1275 — FBR day-close reminder: shops that traded today but haven't
// closed by 21:30 get an evening nudge (auto-dayclose companies skipped;
// once-per-day guard inside the command).
Schedule::command('fbrpos:dayclose-reminders')->dailyAt('21:30');
// MySQL connection headroom guard (Task 1107): on 17 Aug 2026 Threads_connected
// hit 401/400 with no warning. Every 5 minutes: if Threads_connected / max_connections
// > 70 %, log a warning and email all admins (throttled to once per hour).
// Best-effort — any failure is caught inside the command, never bubbles up.
Schedule::command('app:mysql-conn-health')->everyFiveMinutes()->withoutOverlapping();
// Uptime watchdog (Aug 2026): a shop hit Cloudflare's "SSL handshake failed"
// (525) at 03:08 AM and nobody knew until the owner photographed the screen
// hours later. Every 2 minutes: probe the live URL through Cloudflare AND
// straight at the origin, so an outage is classified as a Cloudflare↔hosting
// link failure vs a real origin outage. One alert email per incident + one
// recovery email; full probe history in storage/logs/uptime-watch.log.
Schedule::command('site:uptime-watch')->everyTwoMinutes()->withoutOverlapping();
// Sep 2026 DI restructure — fair-use watch on the "Unlimited" package. The
// shop is NEVER blocked or warned; the office simply hears once a month when
// an account runs past the fair-use figure printed on its package, so a custom
// arrangement can be discussed instead of it surfacing months later.
Schedule::command('di:fair-use-alerts')->dailyAt('06:40')->withoutOverlapping();

// Dated source prices become catalogue candidates when due, never automatic shop repricing.
Schedule::command('catalogue:apply-effective-prices')->hourly()->timezone('Asia/Karachi')->withoutOverlapping();

// Greetings require global release plus explicit company and recipient consent.
\Illuminate\Support\Facades\Schedule::command('greetings:dispatch')->hourly()->withoutOverlapping();
