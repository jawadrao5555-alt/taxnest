<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use App\Models\Company;
use App\Models\PosTransaction;
use App\Models\FbrPosTransaction;
use App\Models\FbrPosCallbackDiagnostic;
use App\Services\PraIntegrationService;
use App\Services\FbrService;
use App\Services\TaxNestConnect\ImsSaleProfile;
use App\Services\TaxNestConnect\NativeCollectionBinding;
use App\Services\FbrPosSubmissionEvidenceService;
use App\Support\PrinterIdentity;
use App\Services\LiveOps\CounterObservations;

class AgentController extends Controller
{
    /**
     * pos_print_jobs.error texts written by printJobsHousekeeping(). Each
     * starts with a stable machine-readable code (UI/greps key on it) followed
     * by the operator-facing explanation shown on the Printer Settings
     * "recent failed prints" strip.
     */
    public const UNCONFIRMED_AFTER_FETCH_ERROR = 'unconfirmed_after_print_content_fetched: the counter fetched this job for printing but never confirmed the outcome. Check the printer tray — reprint from the bill/order screen only if nothing came out.';
    public const EXPIRED_UNCLAIMED_ERROR = 'expired_unclaimed: no counter claimed this job within the expiry window, so it was not printed. Reprint from the bill/order screen if it is still needed.';

    /**
     * Agent TELEMETRY writes (last-seen beats, printer inventory) must NEVER
     * bump companies.updated_at: the sale screen's boot fingerprint hashes
     * that timestamp, so a beating agent made every cached sale screen look
     * "stale" → endless reload loop on agent-running shops (ZFC, 30 Jul 2026
     * "NestPOS bar bar load ho raha hai").
     */
    private function telemetryUpdate($company, array $attrs): void
    {
        $company->timestamps = false;
        try {
            $company->update($attrs);
        } finally {
            $company->timestamps = true;
        }
    }

    /**
     * Telemetry variant of Company::mergeJsonColumn(): the agent only owns a
     * few keys of pos_printer_settings (available_printers, printers_reported_at,
     * setup-form activation) and must never overwrite the routing the admin
     * saved on the panel between two reports. Same updated_at freeze as
     * telemetryUpdate(); $also = extra telemetry columns for the same UPDATE.
     */
    private function telemetryMergeJson($company, string $column, callable $mutator, array $also = []): array
    {
        $company->timestamps = false;
        try {
            return $company->mergeJsonColumn($column, $mutator, $also);
        } finally {
            $company->timestamps = true;
        }
    }

    /**
     * Task 1166 — per-counter printer routing. Column/table guards for the
     * multi-counter device registry, cached per request (deploy window where
     * code lands before the migration must never 500 an agent call).
     */
    public static function deviceRoutingReady(): bool
    {
        static $ready = null;
        // Tests share one PHP process across many Schema::dropAllTables()
        // rebuilds — a cached answer from another suite's schema would poison
        // every later test. Production is one process per request: cache there.
        if ($ready === null || app()->runningUnitTests()) {
            try {
                $ready = \Illuminate\Support\Facades\Schema::hasTable('pos_agent_devices')
                    && \Illuminate\Support\Facades\Schema::hasColumn('pos_print_jobs', 'device_uid');
            } catch (\Throwable $e) {
                $ready = false;
            }
        }
        return $ready;
    }

    /**
     * Duplicate-print guard column guard: pos_print_jobs.content_fetched_at
     * (migration 2026_11_25). Same deploy-window/test-process caveats as
     * deviceRoutingReady(). Missing column → legacy stale-requeue behaviour.
     */
    public static function contentFetchTrackingReady(): bool
    {
        static $ready = null;
        if ($ready === null || app()->runningUnitTests()) {
            try {
                $ready = \Illuminate\Support\Facades\Schema::hasColumn('pos_print_jobs', 'content_fetched_at');
            } catch (\Throwable $e) {
                $ready = false;
            }
        }
        return $ready;
    }

    /**
     * Sanitized device UID from an agent request (query or body), or null.
     * Old agents send nothing → null → exact legacy behavior everywhere.
     */
    private function requestDeviceUid(Request $request): ?string
    {
        $uid = trim((string) $request->input('device_uid', $request->query('device_uid', '')));
        if ($uid === '' || strlen($uid) > 64 || !preg_match('/^[A-Za-z0-9._-]+$/', $uid)) {
            return null;
        }
        return $uid;
    }

    /**
     * Stateless credential exchange for the local realtime gateway. The
     * company agent key is not enough to authorize a device namespace: bind it
     * to a registered row owned by that same authenticated company.
     */
    public function realtimeAuth(Request $request)
    {
        $company = $request->attributes->get('agent_company');
        $deviceUid = $this->requestDeviceUid($request);

        if (!$deviceUid) {
            return response()->json(['error' => 'A valid device_uid is required'], 422);
        }

        try {
            if (!\Illuminate\Support\Facades\Schema::hasTable('pos_agent_devices')) {
                return response()->json(['error' => 'Unknown device'], 403);
            }

            $registered = \App\Models\PosAgentDevice::query()
                ->where('company_id', $company->id)
                ->where('device_uid', $deviceUid)
                ->exists();
        } catch (\Throwable $e) {
            // Do not reveal schema/database details to an agent caller.
            return response()->json(['error' => 'Unknown device'], 403);
        }

        if (!$registered) {
            return response()->json(['error' => 'Unknown device'], 403);
        }

        return response()->json([
            'ok' => true,
            'company_id' => (string) $company->id,
            'device_uid' => $deviceUid,
        ]);
    }

    /**
     * Upsert this agent install's device row (multi-counter registry).
     * Fire-and-forget telemetry: plain claim polls are throttled to one write per 60s.
     * Keep each 30s heartbeat distinct so missing readings take effect. Any
     * failure is swallowed — a registry hiccup must never break printing.
     */
    private function syncAgentDevice($company, Request $request, array $extra = [], bool $heartbeat = false): ?\App\Models\PosAgentDevice
    {
        $uid = $this->requestDeviceUid($request);
        if (!$uid || !self::deviceRoutingReady()) {
            return null;
        }
        $throttleKey = 'agent_device_beat_' . $company->id . '_' . md5($uid);
        $identity = ['company_id' => $company->id, 'device_uid' => $uid];
        try {
            if (!$heartbeat && empty($extra) && !\Illuminate\Support\Facades\Cache::add($throttleKey, 1, 60)) {
                if (!$request->filled('version')) return null;
                // Reuse the registry read needed by idle polling. A change inside
                // the throttle interval still invalidates evidence, even if the
                // next poll flips back. Never refresh last_seen or the heartbeat.
                $device = \App\Models\PosAgentDevice::where($identity)->first();
                if ($device?->notice_version_at && $device->device_uid === $uid
                    && $device->agent_version !== $request->input('version')) {
                    // Compare-and-clear only the observed pair, not a newer heartbeat.
                    DB::table('pos_agent_devices')->where($identity)->where('id', $device->id)
                        ->where('agent_version', $device->agent_version)
                        ->where('notice_version_at', $device->notice_version_at)
                        ->update(['notice_version_at' => null]);
                }
                return $device;
            }
            $attrs = ['last_seen_at' => now()] + $extra;
            if ($request->has('local_fbr_ims') && \Illuminate\Support\Facades\Schema::hasColumn('pos_agent_devices', 'local_fbr_ims')) {
                $candidates = [];
                foreach (array_slice((array)$request->input('local_fbr_ims'), 0, 16) as $candidate) {
                    $url = is_array($candidate) ? ($candidate['url'] ?? '') : '';
                    if (is_string($url) && preg_match('~^http://127\.0\.0\.1:([0-9]{4,5})/TcpService/IMSHttp$~', $url, $m) && (int)$m[1]>=1024 && (int)$m[1]<=65535) $candidates[] = ['protocol'=>'soap','url'=>$url];
                }
                $attrs['local_fbr_ims'] = $candidates;
            }
            if ($request->filled('hostname')) {
                $attrs['hostname'] = mb_substr(trim((string) $request->input('hostname')), 0, 120);
            }
            if ($request->filled('version')) {
                $attrs['agent_version'] = mb_substr((string) $request->input('version'), 0, 32);
            }
            // PC Name (v1.9.0): shopkeeper-given friendly label sent by the agent.
            // Only stored when non-blank — a blank/absent pc_name must never
            // wipe a name that the admin set via the Printer Settings page.
            $pcName = trim((string) $request->input('pc_name', ''));
            if ($pcName !== '') {
                $attrs['name'] = mb_substr($pcName, 0, 60);
            }
            $previous = \App\Models\PosAgentDevice::where('company_id', $company->id)->where('device_uid', $uid)->first();
            if ($heartbeat && (! $previous || $previous->device_uid === $uid)
                && Schema::hasColumn('pos_agent_devices', 'counter_observations')) {
                $attrs['counter_observations'] = CounterObservations::heartbeat($request, $previous?->counter_observations ?? []);
            }
            if ($previous?->last_seen_at && $previous->last_seen_at->lt(now()->subSeconds(120))) {
                \App\Services\PrintJobEvidence::record($company->id, 'device_seen_after_gap', null, null,
                    ['device_uid' => $uid, 'gap_seconds' => (int) $previous->last_seen_at->diffInSeconds(now()), 'agent_version' => $attrs['agent_version'] ?? $previous->agent_version]);
            }
            if (isset($attrs['printers']) && json_encode($attrs['printers']) !== json_encode($previous?->printers)) {
                \App\Services\PrintJobEvidence::record($company->id, 'device_printer_list_changed', null, null,
                    ['device_uid' => $uid, 'printer_names' => collect($attrs['printers'])->pluck('name')->all()]);
            }
            if (isset($attrs['agent_version']) && $attrs['agent_version'] !== $previous?->agent_version) {
                \App\Services\PrintJobEvidence::record($company->id, 'device_version_changed', null, null,
                    ['device_uid' => $uid, 'agent_version' => $attrs['agent_version']]);
            }
            $versioned = ($heartbeat || isset($attrs['agent_version']))
                && Schema::hasColumn('pos_agent_devices', 'notice_version_at');
            if (!$versioned) {
                \App\Models\PosAgentDevice::updateOrCreate($identity, $attrs);
                return null;
            }
            DB::transaction(function () use ($identity, $attrs, $heartbeat, $request, $previous) {
                // Compare against the locked row, never copy a timestamp from
                // the earlier diagnostics read over a concurrent version change.
                $device = \App\Models\PosAgentDevice::lockForUpdate()->firstOrNew($identity);
                if ($device->exists && $device->device_uid !== $identity['device_uid']) return;
                $sameObservation = $device->agent_version === $previous?->agent_version
                    && $device->notice_version_at === $previous?->notice_version_at;
                if (!$sameObservation || $device->last_seen_at?->gt($attrs['last_seen_at'])) {
                    unset($attrs['agent_version'], $attrs['last_seen_at']);
                } elseif ($heartbeat) {
                    $attrs['notice_version_at'] = isset($attrs['agent_version'])
                        && $request->input('version') === $attrs['agent_version'] ? $attrs['last_seen_at'] : null;
                } elseif ($device->agent_version !== $request->input('version')) {
                    $attrs['notice_version_at'] = null;
                }
                $device->fill($identity + $attrs)->save();
            });
        } catch (\Throwable $e) {
            // Unique-key race between two first beats, or transient DB issue —
            // the next beat self-heals. Never block the agent call.
        }
        return null;
    }

    /**
     * Authenticated Local Core discovery contract consumed by the desktop
     * lifecycle gate. A company-level opt-in alone is deliberately insufficient:
     * the response must bind the exact registered device namespace to the
     * company resolved by AgentAuth.
     */
    private function localCoreHeartbeat(Company $company, Request $request): array
    {
        $deviceUid = $this->requestDeviceUid($request);
        $registered = false;
        if ($deviceUid && self::deviceRoutingReady()) {
            try {
                $registered = \App\Models\PosAgentDevice::query()
                    ->where('company_id', $company->id)
                    ->where('device_uid', $deviceUid)
                    ->exists();
            } catch (\Throwable $e) {
                $registered = false;
            }
        }

        $companyEnabled = (bool) $company->agent_core_enabled;
        $killSwitch = !$companyEnabled;

        return [
            // Legacy discovery remains the company opt-in flag.
            'local_core_enabled' => $companyEnabled,
            'local_core_kill_switch' => $killSwitch,
            'local_core' => [
                'enabled' => $companyEnabled && $registered,
                'device_registered' => $registered,
                'company_id' => (string) $company->id,
                'device_uid' => $deviceUid,
                'kill_switch' => $killSwitch,
            ],
        ];
    }

    /**
     * Self-update advertisement for v1.3.0+ agents, piggybacked on the
     * heartbeat response. Reuses the cached GitHub latest-release info so
     * agents never hit api.github.com directly (shared-ISP rate limits).
     * Only tags that look like an AGENT semver (major <= 99) are advertised —
     * date-style tags like v2026.2.0 are ignored so a mis-tagged release can
     * never trigger a downgrade/update loop.
     */
    private function agentUpdateInfo(?string $agentVersion = null): ?array
    {
        try {
            $info = AgentManagementController::latestReleaseInfo();
            $tag = $info['tag'] ?? null;
            if (!($info['available'] ?? false) || !$tag || !preg_match('/^v?(\d{1,2})\.(\d+)\.(\d+)$/', $tag, $m)) {
                return null;
            }

            // 25 Aug 2026 (shop: "agent roz update maangta hai") — pehle server
            // HAR heartbeat par latest release advertise karta tha aur "purana
            // hai ya nahi" ka faisla poori tarah client par chhorta tha. Yani ek
            // already-updated agent ko bhi update payload milta rehta tha; agar
            // kisi bhi surface ne us payload ki MAUJOODGI ko "update available"
            // samajh liya to shop ko roz prompt dikhta raha, chahe wo latest par
            // hi kyun na ho. Ab faisla server par bhi lagta hai: version pata ho
            // aur latest se kam na ho to kuch bhejte hi nahi. (Version na batane
            // wale purane agents ke liye purana rawaiya barqarar — unka faisla
            // client hi karega.)
            $latest = $m[1] . '.' . $m[2] . '.' . $m[3];
            if ($agentVersion
                && preg_match('/^v?(\d+)\.(\d+)\.(\d+)/', trim($agentVersion), $cv)
                && version_compare("{$cv[1]}.{$cv[2]}.{$cv[3]}", $latest, '>=')) {
                return null;
            }

            $zip = $info['zip'] ?? null;
            if (!$zip) {
                return null;
            }
            $zipUrl = $zip['url'];

            // Transition shim (Aug 2026): releases moved to the public releases-only
            // repo (nestpos-releases) so the main source repo can go private.
            // Agents < 1.7.0 host-pin ONLY the old taxnest repo and silently reject
            // any other zip_url, so for them we rewrite the download URL back to the
            // OLD repo, where every transition release is published with identical assets.
            //
            // Remove this shim once every live agent (companies.agent_version where
            // agent_last_seen is recent) is >= 1.7.0. While the shim is active, the
            // old taxnest repo MUST remain public (or the transition releases republished
            // elsewhere) — agents < 1.7.0 download directly from that URL.
            // Shops to watch: ZFC PIZZA POINT (company 28, v1.6.2) and X-WAY SHOES
            // (company 27, v1.6.1).
            $legacy = true;
            if ($agentVersion && preg_match('/^v?(\d+)\.(\d+)\.(\d+)/', trim($agentVersion), $av)) {
                $legacy = version_compare("{$av[1]}.{$av[2]}.{$av[3]}", '1.7.0', '<');
            }
            $newPrefix = 'https://github.com/jawadrao5555-alt/nestpos-releases/releases/download/';
            $oldPrefix = 'https://github.com/jawadrao5555-alt/taxnest/releases/download/';
            if ($legacy && str_starts_with($zipUrl, $newPrefix)) {
                $legacyZip = $info['legacy_zip'] ?? null;
                if (!is_array($legacyZip)
                    || ($legacyZip['sha256'] ?? null) !== ($zip['sha256'] ?? null)
                    || ($legacyZip['size'] ?? null) !== ($zip['size'] ?? null)
                    || !str_starts_with((string) ($legacyZip['url'] ?? ''), $oldPrefix)) {
                    // Preserve legacy clients by withholding an unverifiable
                    // update, not by quietly pointing them at a possibly
                    // different mirror asset.
                    return null;
                }
                $zipUrl = $legacyZip['url'];
            }

            return [
                'product' => $info['product'],
                'version' => $m[1] . '.' . $m[2] . '.' . $m[3],
                'tag' => $tag,
                'asset_name' => $zip['name'],
                'zip_url' => $zipUrl,
                'zip_size' => (int) ($zip['size'] ?? 0),
                'zip_sha256' => $zip['sha256'],
                'source_sha' => $info['source_sha'],
                'build_sha' => $info['build_sha'],
                'min_agent_version' => $info['compatibility']['min_agent_version'],
                'max_agent_version' => $info['compatibility']['max_agent_version'],
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function heartbeat(Request $request)
    {
        $company = $request->attributes->get('agent_company');

        $update = [
            'agent_last_seen' => now(),
            'agent_version' => $request->input('version', $company->agent_version),
        ];

        // NestPOS Desktop Offline Mode telemetry (Jul 2026): agents v1.5.3+
        // report the toggle + snapshot freshness. Column-guarded so a deploy
        // window where code lands before the migration can never 500 a beat.
        static $telemetryCols = null;
        if ($telemetryCols === null) {
            $telemetryCols = \Illuminate\Support\Facades\Schema::hasColumn('companies', 'agent_offline_mode')
                && \Illuminate\Support\Facades\Schema::hasColumn('companies', 'agent_snapshot_at');
        }
        if ($telemetryCols && $request->has('offline_mode')) {
            $update['agent_offline_mode'] = (bool) $request->input('offline_mode');
            $snapAt = null;
            if ($request->filled('snapshot_saved_at')) {
                try {
                    $snapAt = \Carbon\Carbon::parse($request->input('snapshot_saved_at'));
                    // A wrong PC clock must never post-date the snapshot.
                    if ($snapAt->gt(now())) {
                        $snapAt = now();
                    }
                } catch (\Throwable $e) {
                    $snapAt = null;
                }
            }
            $update['agent_snapshot_at'] = $snapAt;
        }

        // Self-update telemetry (Task 1062): agents v1.8.0+ report the LAST
        // update attempt (target version, failure stage, error) so a shop
        // stuck on an old version is visible in saas-admin instead of silent.
        // Column-guarded (deploy-before-migration safe) AND only written when
        // the agent actually sent the fields — old agents omitting them must
        // never wipe stored values.
        static $updateTelemetryCols = null;
        if ($updateTelemetryCols === null) {
            $updateTelemetryCols = \Illuminate\Support\Facades\Schema::hasColumn('companies', 'agent_update_target')
                && \Illuminate\Support\Facades\Schema::hasColumn('companies', 'agent_update_stage')
                && \Illuminate\Support\Facades\Schema::hasColumn('companies', 'agent_update_error')
                && \Illuminate\Support\Facades\Schema::hasColumn('companies', 'agent_update_at');
        }
        if ($updateTelemetryCols && $request->filled('update_target')) {
            $update['agent_update_target'] = mb_substr((string) $request->input('update_target'), 0, 32);
            $update['agent_update_stage'] = $request->filled('update_stage')
                ? mb_substr((string) $request->input('update_stage'), 0, 40) : null;
            $update['agent_update_error'] = $request->filled('update_error')
                ? mb_substr((string) $request->input('update_error'), 0, 800) : null;
            $updAt = null;
            if ($request->filled('update_attempted_at')) {
                try {
                    $updAt = \Carbon\Carbon::parse($request->input('update_attempted_at'));
                    if ($updAt->gt(now())) {
                        $updAt = now(); // wrong PC clock guard
                    }
                } catch (\Throwable $e) {
                    $updAt = null;
                }
            }
            $update['agent_update_at'] = $updAt ?: now();
        }

        // Task 1209: clear stale update telemetry once the agent has actually
        // reached (or passed) the previously stored target version. After a
        // successful self-update the NEW agent never re-sends the old attempt's
        // telemetry (only-sent-after-an-attempt rule), so a past failure row
        // (e.g. the v1.9.0 EPERM temp-dir trap) would otherwise sit in
        // saas-admin forever looking like the shop is still stuck.
        if ($updateTelemetryCols
            && !$request->filled('update_target')
            && $company->agent_update_target
            && preg_match('/^v?(\d+)\.(\d+)\.(\d+)/', trim((string) $request->input('version')), $cv)
            && preg_match('/^v?(\d+)\.(\d+)\.(\d+)/', trim((string) $company->agent_update_target), $tv)
            && version_compare("{$cv[1]}.{$cv[2]}.{$cv[3]}", "{$tv[1]}.{$tv[2]}.{$tv[3]}", '>=')) {
            $update['agent_update_target'] = null;
            $update['agent_update_stage'] = null;
            $update['agent_update_error'] = null;
            $update['agent_update_at'] = null;
        }

        $this->syncHeartbeatDiagnostics($company, $request);
        $diagnosticAck = app(\App\Services\PraAgentDiagnosticEvidence::class)->ingest(
            $company, $request->input('device_uid'), $request->input('diagnostic_evidence'));

        $this->telemetryUpdate($company, $update);

        // Task 1166: multi-counter registry — agents v1.9.0+ identify their
        // counter PC with a persistent device_uid + hostname on every beat.
        $this->syncAgentDevice($company, $request, heartbeat: true);

        // ===== FBR POS Fiscal Device company =====
        if ($company->agentServesFbr()) {
            return $this->fbrHeartbeat($company, $request);
        }

        // ===== PRA POS company (default) =====
        // Phase 5a — self-heal: rows that already have a fiscal # but never got their status flipped.
        $healed = DB::table('pos_transactions')
            ->where('company_id', $company->id)
            ->whereNotNull('pra_invoice_number')
            ->where('pra_invoice_number', '!=', '')
            // Task 1475: a whitespace-only number is no number — self-healing on it
            // would promote the row to 'submitted' with nothing to print a QR from.
            ->whereRaw("TRIM(pra_invoice_number) <> ''")
            ->whereIn('pra_status', ['offline', 'pending', 'failed'])
            ->update([
                'pra_status' => 'submitted',
                'updated_at' => now(),
            ]);

        // Phase 1b — auto-promote any stale 'offline' rows back to 'pending' so the agent re-picks them up.
        $repromoted = DB::table('pos_transactions')
            ->where('company_id', $company->id)
            ->where('pra_status', 'offline')
            // Same rule as the self-heal above: whitespace counts as "no number", so
            // such a row is still eligible to be re-queued instead of sitting stuck.
            ->where(function ($q) {
                $q->whereNull('pra_invoice_number')->orWhereRaw("TRIM(pra_invoice_number) = ''");
            })
            ->update([
                'pra_status' => 'pending',
                'updated_at' => now(),
            ]);

        // Phase 5b — provide a snapshot of stuck rows so the agent can confirm none are forgotten.
        $stuckIds = DB::table('pos_transactions')
            ->where('company_id', $company->id)
            ->whereIn('pra_status', ['pending', 'failed', 'offline'])
            ->whereNull('pra_invoice_number')
            ->orderByDesc('id')
            ->limit(50)
            ->pluck('id');

        if ($healed > 0 || $repromoted > 0) {
            Log::info('Agent heartbeat: self-heal sweep', [
                'company_id' => $company->id,
                'healed_count' => $healed,
                'repromoted_count' => $repromoted,
                'stuck_count' => $stuckIds->count(),
            ]);
        }

        $deviceUid = $this->requestDeviceUid($request);
        if ($request->has('local_kot_interrupted_order_ids')) {
            try {
                \App\Services\KotPrintService::reportInterruptedLocalPrints(
                    $company, $deviceUid, $request->input('local_kot_interrupted_order_ids')
                );
            } catch (\Throwable $e) {
                Log::warning('Agent interrupted KOT report failed', [
                    'company_id' => $company->id, 'error_class' => get_class($e),
                ]);
            }
        }
        $liveOpsExtras = $this->liveOpsHeartbeatExtras($company, $deviceUid, $request->input('version'));
        $offer = $this->agentUpdateInfo($request->input('version'));
        // 1.13.64 can quit on receipt of an offer. Even zero pending events
        // proves nothing about an unsaved counter cart or a printer callback.
        // Keep this one offline transition on the verified manual download path.
        if (in_array(trim((string) $request->input('version')), ['1.13.64', 'v1.13.64'], true)
            && ($offer['version'] ?? null) === '1.13.65'
            && (!in_array($request->input('offline_mode'), [0, '0', false], true)
                || $request->filled('local_core_pending')
                || $request->filled('local_kot_interrupted_order_ids'))) {
            $offer = null;
        }

        return response()->json([
            'ok' => true,
            'company' => [
                'id' => $company->id,
                'name' => $company->name,
                'pra_pos_id' => $company->pra_pos_id,
                'pra_environment' => $company->pra_environment,
                // Additive, authenticated UI identity. Old agents ignore these
                // fields; new agents never infer FBR from a listening port.
                'product_type' => $company->product_type,
                'pra_connection_mode' => $company->pra_connection_mode ?? 'cloud',
                'fbr_alongside_pra' => \Illuminate\Support\Facades\Schema::hasTable('pos_ims_profiles') && \App\Models\PosImsProfile::where('company_id',$company->id)->where('enabled',true)->where('connection_mode','fiscal_device')->exists(),
                'fbr_connection_mode' => $company->fbr_connection_mode ?? 'cloud',
            ],
            'healed' => $healed,
            'repromoted' => $repromoted,
            'stuck_transaction_ids' => $stuckIds,
            'server_time' => now()->toIso8601String(),
            'diagnostic_evidence_ack' => $diagnosticAck,
            'agent_update' => $offer,
            // Additive discovery for Local TaxNest Core-aware agents. Legacy
            // agents ignore unknown response keys; the database flag defaults off.
        ] + $this->localCoreHeartbeat($company, $request) + $liveOpsExtras);
    }

    /**
     * Store only bounded, non-sensitive operational diagnostics under the
     * telemetry-owned key. Existing printer routing/settings are merged from a
     * locked fresh row and old agents that omit the additive object remain
     * unchanged.
     */
    private function syncHeartbeatDiagnostics(Company $company, Request $request): void
    {
        $raw = $request->input('agent_diagnostics');
        if (!is_array($raw)) {
            return;
        }
        try {
            if (!\Illuminate\Support\Facades\Schema::hasColumn('companies', 'pos_printer_settings')) {
                return;
            }
            $allowedStates = ['unknown', 'reachable', 'unreachable'];
            $printer = is_array($raw['printer'] ?? null) ? $raw['printer'] : [];
            $fiscal = is_array($raw['fiscal_connectivity'] ?? null) ? $raw['fiscal_connectivity'] : [];
            $queue = is_array($raw['queue'] ?? null) ? $raw['queue'] : [];
            [$pendingCallbacks, $queueSampledAt] = CounterObservations::queueSample($queue);
            $state = in_array($fiscal['state'] ?? null, $allowedStates, true) ? $fiscal['state'] : 'unknown';
            $diagnostics = [
                'process_online' => true,
                'reported_at' => now()->toIso8601String(),
                'printer' => [
                    'printing_enabled' => (bool) ($printer['printing_enabled'] ?? false),
                    'printers_reported' => min(100, max(0, (int) ($printer['printers_reported'] ?? 0))),
                    'healthy' => (bool) ($printer['healthy'] ?? false),
                ],
                'fiscal_connectivity' => [
                    'state' => $state,
                    'checked_at' => $this->safeAgentDiagnosticTime($fiscal['checked_at'] ?? null),
                ],
                'queue' => [
                    'pending_callbacks' => $pendingCallbacks,
                    'sampled_at' => $queueSampledAt?->toIso8601String(),
                    'last_sync_at' => $this->safeAgentDiagnosticTime($queue['last_sync_at'] ?? null),
                ],
            ];
            $this->telemetryMergeJson($company, 'pos_printer_settings', function (array $settings) use ($diagnostics) {
                $settings['agent_diagnostics'] = $diagnostics;
                return $settings;
            });
        } catch (\Throwable $e) {
            Log::warning('Agent heartbeat diagnostics not persisted', [
                'company_id' => $company->id,
                'error_class' => get_class($e),
            ]);
        }
    }

    private function safeAgentDiagnosticTime(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            $at = \Carbon\CarbonImmutable::parse($value);
            return $at->gt(now()->addMinutes(5)) ? null : $at->toIso8601String();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Live Ops pending-command channel + optional force_update advertise.
     * Additive keys only — older agents ignore them safely.
     */
    private function liveOpsHeartbeatExtras(Company $company, ?string $deviceUid, $agentVersion = null): array
    {
        $extras = [
            'pending_commands' => [],
            'force_update' => false,
        ];

        try {
            if (\Illuminate\Support\Facades\Schema::hasColumn('companies', 'agent_force_update_at')
                && $company->agent_force_update_at
                && $company->agent_force_update_at->gt(now()->subDays(2))) {
                $extras['force_update'] = true;
            }
        } catch (\Throwable $e) {
            // never break heartbeat
        }

        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('live_ops_agent_commands')) {
                $extras['pending_commands'] = app(\App\Services\LiveOps\LiveOpsAgentCommandService::class)
                    ->pendingForAgent((int) $company->id, $deviceUid, 5);
            }
        } catch (\Throwable $e) {
            $extras['pending_commands'] = [];
        }

        return $extras;
    }

    /**
     * Desktop Agent ACK / result for a Live Ops pending command.
     */
    public function commandResult(Request $request)
    {
        $company = $request->attributes->get('agent_company');
        $validated = $request->validate([
            'command_id' => 'required|string|max:64',
            'acked' => 'nullable|boolean',
            'ok' => 'nullable|boolean',
            'result' => 'nullable|array',
        ]);

        try {
            $svc = app(\App\Services\LiveOps\LiveOpsAgentCommandService::class);
            if (!empty($validated['acked']) && !array_key_exists('ok', $validated)) {
                $cmd = $svc->ack((int) $company->id, $validated['command_id']);

                return response()->json(['ok' => true, 'status' => $cmd->status]);
            }
            $cmd = $svc->complete(
                (int) $company->id,
                $validated['command_id'],
                is_array($validated['result'] ?? null) ? $validated['result'] : [],
                array_key_exists('ok', $validated) ? (bool) $validated['ok'] : true
            );

            return response()->json(['ok' => true, 'status' => $cmd->status]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'error' => 'command_result_failed'], 500);
        }
    }

    /** FBR POS equivalent of the PRA self-heal sweep, operating on fbr_pos_transactions. */
    private function fbrHeartbeat(Company $company, Request $request)
    {
        // Self-heal only a historically explicit Code 100 acceptance. A fiscal
        // number by itself is not proof: a malformed/missing-code callback is
        // deliberately held at verification_pending so heartbeat can never
        // turn that ambiguous state into "submitted".
        $healQuery = DB::table('fbr_pos_transactions')
            ->where('company_id', $company->id)
            ->whereNotNull('fbr_invoice_number')
            ->whereRaw("TRIM(fbr_invoice_number) <> ''")
            ->where('fbr_response_code', '100')
            ->whereIn('fbr_status', ['offline', 'pending', 'failed']);

        // New callbacks carry a safe evidence row. Historical Code-100 rows
        // predate the table, so "no evidence row" remains backward compatible;
        // an existing non-accepted evidence row always blocks self-heal.
        if (app(FbrPosSubmissionEvidenceService::class)->available()) {
            $healQuery->where(function ($query) {
                $query->whereExists(function ($sub) {
                    $sub->selectRaw('1')
                        ->from(FbrPosSubmissionEvidenceService::TABLE . ' as fse')
                        ->whereColumn('fse.transaction_id', 'fbr_pos_transactions.id')
                        ->where('fse.result_state', 'local_accepted');
                })->orWhereNotExists(function ($sub) {
                    $sub->selectRaw('1')
                        ->from(FbrPosSubmissionEvidenceService::TABLE . ' as fse_any')
                        ->whereColumn('fse_any.transaction_id', 'fbr_pos_transactions.id');
                });
            });
        }

        $healed = $healQuery->update([
                'fbr_status' => 'submitted',
                'updated_at' => now(),
            ]);

        // Re-promote stale 'offline' finals back to 'pending' (never touches 'local' provisionals).
        $repromoted = DB::table('fbr_pos_transactions')
            ->where('company_id', $company->id)
            ->where('fbr_status', 'offline')
            ->whereNull('fbr_invoice_number')
            ->update([
                'fbr_status' => 'pending',
                'updated_at' => now(),
            ]);

        $stuckIds = DB::table('fbr_pos_transactions')
            ->where('company_id', $company->id)
            ->whereIn('fbr_status', ['pending', 'failed', 'offline'])
            ->whereNull('fbr_invoice_number')
            ->where(function ($q) {
                $q->whereNull('invoice_mode')->orWhere('invoice_mode', '!=', 'local');
            })
            ->orderByDesc('id')
            ->limit(50)
            ->pluck('id');

        if ($healed > 0 || $repromoted > 0) {
            Log::info('Agent heartbeat (FBR): self-heal sweep', [
                'company_id' => $company->id,
                'healed_count' => $healed,
                'repromoted_count' => $repromoted,
                'stuck_count' => $stuckIds->count(),
            ]);
        }

        return response()->json([
            'ok' => true,
            'company' => [
                'id' => $company->id,
                'name' => $company->name,
                'pra_pos_id' => $company->fbr_pos_id,
                'pra_environment' => $company->fbr_pos_environment,
                // The local-FBR branch returns early from heartbeat(). Keep the
                // authenticated IMS UI identity here too; legacy Agent fields
                // above intentionally retain their existing FBR values.
                'product_type' => $company->product_type,
                'pra_connection_mode' => $company->pra_connection_mode ?? 'cloud',
                'fbr_alongside_pra' => \Illuminate\Support\Facades\Schema::hasTable('pos_ims_profiles') && \App\Models\PosImsProfile::where('company_id',$company->id)->where('enabled',true)->where('connection_mode','fiscal_device')->exists(),
                'fbr_connection_mode' => $company->fbr_connection_mode ?? 'cloud',
            ],
            'healed' => $healed,
            'repromoted' => $repromoted,
            'stuck_transaction_ids' => $stuckIds,
            'server_time' => now()->toIso8601String(),
            'agent_update' => $this->agentUpdateInfo($request->input('version')),
        ] + $this->localCoreHeartbeat($company, $request)
          + $this->liveOpsHeartbeatExtras($company, $this->requestDeviceUid($request), $request->input('version')));
    }

    public function pendingInvoices(Request $request)
    {
        $company = $request->attributes->get('agent_company');

        // Agents poll this endpoint much more often than they heartbeat. Do not
        // turn every poll into a write against the shared companies table; the
        // regular heartbeat already refreshes this value, and a 30-second
        // freshness window preserves the online/offline signal.
        if (!$company->agent_last_seen
            || $company->agent_last_seen->lt(now()->subSeconds(30))) {
            $this->telemetryUpdate($company, ['agent_last_seen' => now()]);
        }

        // ===== FBR POS Fiscal Device company =====
        if ($company->agentServesFbr()) {
            return $this->fbrPendingInvoices($company, $request);
        }

        // ===== PRA POS company (default) =====
        // Direct Production mode: the SERVER submits to PRA — hand the agent nothing,
        // or we'd race the server into a double submission. The agent stays connected
        // purely for silent printing (and heartbeat/self-update).
        if (!$company->agentHandlesPra()) {
            return response()->json([
                'count' => 0,
                'invoices' => [],
                'pra_endpoint' => null,
                'pra_mode' => 'direct_server',
                'pra_token' => null,
                'pra_pos_id' => $company->pra_pos_id,
            ]);
        }

        $pending = PosTransaction::where('company_id', $company->id)
            ->whereIn('pra_status', ['offline', 'pending', 'failed'])
            ->whereNull('pra_invoice_number')
            ->orderBy('id', 'asc')
            ->limit(20)
            ->get();

        $praService = new PraIntegrationService($company);

        $invoices = [];
        foreach ($pending as $txn) {
            try {
                // Live runs with strict lazy-loading: touching $txn->items without an
                // eager load throws, killing payload generation on EVERY poll (bills
                // stuck 'pending' forever). Mirror the FBR loop's loadMissing pattern.
                $txn->loadMissing(['items', 'company']);

                // Do not hand a cooked-return resale to the desktop agent in
                // the same poll as its credit note. The next poll will include
                // it after the dependency has a real PRA number.
                if (\Illuminate\Support\Facades\Schema::hasColumn('pos_transactions', 'pra_dependency_transaction_id')
                    && $txn->pra_dependency_transaction_id) {
                    $dependency = PosTransaction::withoutGlobalScope('hide_archived')
                        ->where('company_id', $company->id)
                        ->find($txn->pra_dependency_transaction_id);
                    if (!$dependency || $dependency->pra_status !== 'submitted' || !$dependency->pra_invoice_number) {
                        continue;
                    }
                }

                // Task 760 (owner, 15 Aug 2026): exempt items are zero-rated —
                // generatePayload now includes them at TaxRate 0 / TaxCharged 0,
                // so all-exempt bills go to the agent like any other bill (the
                // old exempt_internal skip is gone; historical exempt_internal
                // rows never match the pending-status query above anyway).
                $payload = $praService->generatePayload($txn);
                $invoices[] = [
                    'transaction_id' => $txn->id,
                    'invoice_number' => $txn->invoice_number,
                    'payload' => $payload,
                    'created_at' => $txn->created_at?->toIso8601String(),
                ];
            } catch (\Throwable $e) {
                Log::warning('Agent: payload generation failed', [
                    'transaction_id' => $txn->id,
                    'error' => $e->getMessage(),
                ]);
                // Surface the reason in the F11 Failed Bills modal (Task 624 line)
                // instead of leaving the bill silently stuck in 'pending'.
                try {
                    if (\Illuminate\Support\Facades\Schema::hasColumn('pos_transactions', 'pra_error_message')) {
                        $txn->pra_error_message = 'Bill ka PRA payload nahi ban saka — ' . mb_substr($e->getMessage(), 0, 200);
                        $txn->save();
                    }
                } catch (\Throwable $saveErr) {
                    Log::warning('Agent: could not persist payload-generation error', [
                        'transaction_id' => $txn->id,
                        'error' => $saveErr->getMessage(),
                    ]);
                }
            }
        }

        // PRA Fiscal Device mode (new POS IDs): PRAL retired the cloud Live/PostData API (Code 112).
        // The agent must POST each invoice to PRAL's local IMS Fiscal Device service running
        // on the SAME shop PC as the agent (installed via PRA registration).
        $fiscalDevice = ($company->pra_connection_mode ?? 'cloud') === 'fiscal_device';

        return response()->json([
            'count' => count($invoices),
            'invoices' => $invoices,
            'pra_endpoint' => $fiscalDevice
                ? 'http://localhost:8524/api/IMSFiscal/GetInvoiceNumberByModel'
                : ($company->pra_environment === 'production'
                    ? 'https://ims.pral.com.pk/ims/production/api/Live/PostData'
                    : 'https://ims.pral.com.pk/ims/sandbox/api/Live/PostData'),
            'pra_mode' => $fiscalDevice ? 'fiscal_device' : 'cloud',
            'pra_token' => $company->pra_production_token,
            'pra_pos_id' => $company->pra_pos_id,
        ]);
    }

    /**
     * FBR POS pending invoices for the Desktop Sync Agent. Same response shape as the PRA
     * path so the agent needs zero changes: it POSTs each `payload` to `pra_endpoint`
     * (the local FBR IMS component on localhost:8524) and reports back via /submit-result.
     */
    private function fbrPendingInvoices(Company $company, Request $request)
    {
        \App\Services\FbrPosAgentClaim::quarantineExpired((int) $company->id);
        $identity = app(\App\Services\FbrPosIdentity::class);
        $deviceUid = $this->requestDeviceUid($request);
        $labIms = \App\Services\LabImsOnboarding::eligible($company);
        $noLabQueue = $labIms && (!$deviceUid || !$company->fbr_reporting_enabled
            || !Schema::hasTable('lab_ims_dispatch_links'));
        $query = $noLabQueue || ($company->isLocalCollectionPilot() && !$company->fbr_reporting_enabled)
            ? null
            : $identity->route(FbrPosTransaction::where('company_id', $company->id), (int) $company->id, $deviceUid)
            ->whereIn('fbr_status', ['offline', 'pending', 'failed'])
            ->when($labIms, fn ($query) => $query->whereIn('fbr_status', ['pending', 'offline'])->whereExists(function ($linked) use ($company, $deviceUid) {
                $linked->selectRaw('1')->from('lab_ims_dispatch_links')
                    ->whereColumn('lab_ims_dispatch_links.transaction_id', 'fbr_pos_transactions.id')
                    ->whereColumn('lab_ims_dispatch_links.branch_id', 'fbr_pos_transactions.branch_id')
                    ->where('lab_ims_dispatch_links.company_id', $company->id)
                    ->where('lab_ims_dispatch_links.device_uid', $deviceUid);
                \App\Services\LabImsTransport::restrictAgentDispatch($linked);
            }))
            ->whereNull('fbr_invoice_number')
            ->whereNull('fbr_submission_hash')
            ->where(function ($q) {
                // Never hand the agent a deliberate 'local' provisional bill.
                $q->whereNull('invoice_mode')->orWhere('invoice_mode', '!=', 'local');
            })
            ->orderBy('id', 'asc');
        $pending = collect();
        if ($query) {
            // Preserve a full batch for ordinary POS work even when a Connect
            // invoice is held for review. Never release more than 20 actual claims.
            $marked = Schema::hasColumn('fbr_pos_transactions', 'connect_collection_intent_id');
            $pending = (clone $query)->when($marked, fn ($q) => $q->whereNull('connect_collection_intent_id'))
                ->where(fn ($q) => $q->whereNull('invoice_mode')->orWhere('invoice_mode', '!=', ImsSaleProfile::MODE))->limit(20)->get();
            if ($marked && $deviceUid && $company->isLocalCollectionPilot() && Schema::hasTable(NativeCollectionBinding::TABLE)
                && Schema::hasTable(FbrPosSubmissionEvidenceService::TABLE)) {
                $native = (clone $query)->whereNotNull('connect_collection_intent_id')->where('fbr_status', 'pending')
                    ->whereExists(fn ($q) => $q->selectRaw('1')->from(NativeCollectionBinding::TABLE.' as cb')
                        ->whereColumn('cb.id', 'fbr_pos_transactions.connect_collection_intent_id')
                        ->whereColumn('cb.mirror_id', 'fbr_pos_transactions.id')->whereColumn('cb.branch_id', 'fbr_pos_transactions.branch_id')
                        ->where('cb.company_id', $company->id)->where('cb.device_uid', $deviceUid))
                    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from(FbrPosSubmissionEvidenceService::TABLE.' as existing_dispatch')
                        ->whereColumn('existing_dispatch.transaction_id', 'fbr_pos_transactions.id'))
                    ->limit(20)->get();
                $pending = $pending->concat($native)->sortBy('id');
            }
            $branches = [];
            foreach (ImsSaleProfile::branches((int) $company->id) as $branch => $entry) {
                if ($deviceUid && is_array($entry) && ($entry['device_uid'] ?? null) === $deviceUid
                    && ImsSaleProfile::reviewed($company, (int) $branch)) {
                    $branches[] = (int) $branch;
                }
            }
            if ($branches) {
                $sales = $query->where('invoice_mode', ImsSaleProfile::MODE)->where('fbr_status', 'pending')
                    ->whereIn('branch_id', $branches)->limit(20)->get();
                $pending = $pending->concat($sales)->sortBy('id');
            }
        }

        $fbrService = new FbrService();

        $invoices = [];
        foreach ($pending as $txn) {
            if (count($invoices) >= 20) break;
            try {
                // Never infer a historical queued bill's environment from mutable company settings.
                if (\Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions','fbr_requested_environment_snapshot')
                    && (!$txn->fbr_requested_environment_snapshot || $txn->fbr_requested_environment_snapshot !== ($company->fbr_pos_environment ?? 'sandbox'))) {
                    $txn->update(['fbr_status'=>'verification_pending']);
                    continue;
                }
                $txn->loadMissing(['items', 'company']);
                $boundCollection = NativeCollectionBinding::owns($txn);
                if (! $boundCollection && $company->isLocalCollectionPilot() && !\App\Services\CollectionFbrSubmission::canSubmit($txn)) {
                    continue;
                }
                $linkedIms = $boundCollection || $labIms || $txn->invoice_mode === ImsSaleProfile::MODE;
                if ($linkedIms) {
                    $dispatch = DB::transaction(function () use ($company, $txn, $deviceUid, $fbrService, $request, $boundCollection) {
                        $current = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
                        if ($boundCollection || $txn->invoice_mode === ImsSaleProfile::MODE
                            || $txn->fbr_requested_environment_snapshot === 'production') {
                            $txn = FbrPosTransaction::where('company_id', $current->id)->lockForUpdate()->findOrFail($txn->id);
                            $txn->setRelation('items', $txn->items()->orderBy('id')->lockForUpdate()->get());
                        }
                        if ($boundCollection ? ! NativeCollectionBinding::canClaim($current, $txn, $deviceUid)
                            : ! \App\Services\LabImsTransport::allowedAgentBill($current, $txn, $deviceUid)) {
                            return null;
                        }
                        $payload = $fbrService->buildFbrPosPayload($txn);
                        $claim = \App\Services\FbrPosAgentClaim::acquire($txn, $deviceUid, $boundCollection);

                        if ($claim === null) return null;
                        app(FbrPosSubmissionEvidenceService::class)->recordDispatch(
                            $current, $txn, $request->input('version'), $deviceUid, $claim
                        );
                        $recorded = DB::table(FbrPosSubmissionEvidenceService::TABLE)->where('company_id', $company->id)
                            ->where('transaction_id', $txn->id)->where('device_uid', $deviceUid)
                            ->where('submission_claim_hash', hash('sha256', $claim))
                            ->whereNotNull('reviewed_device_proof_id')->when($boundCollection, fn ($q) =>
                                $q->where('reviewed_device_proof_id', NativeCollectionBinding::reviewedProofId($txn))
                                    ->where('requested_environment', 'sandbox')->where('dispatch_count', 1)
                                    ->where('pos_id_fingerprint', hash('sha256', (string) $txn->fbr_pos_id_snapshot)))
                            ->exists();
                        if (! $recorded) {
                            throw new \RuntimeException('IMS dispatch evidence could not be verified.');
                        }

                        return [$payload, $claim];
                    }, 3);
                    if ($dispatch === null) continue;
                    [$payload, $claim] = $dispatch;
                } else {
                    $payload = $fbrService->buildFbrPosPayload($txn);
                    if ($txn->fbr_device_uid_snapshot && $txn->fbr_device_uid_snapshot !== $deviceUid) continue;
                    $claim = \App\Services\FbrPosAgentClaim::acquire($txn, $deviceUid);
                    if ($claim === null) continue;
                }
                if (!$linkedIms) {
                    app(FbrPosSubmissionEvidenceService::class)->recordDispatch(
                        $company,
                        $txn,
                        $request->input('version'), $deviceUid, $claim
                    );
                }
                $invoices[] = [
                    'transaction_id' => $txn->id,
                    'invoice_number' => $txn->invoice_number,
                    'payload' => $payload,
                    'submission_claim' => $claim,
                    'requested_environment' => $txn->fbr_requested_environment_snapshot ?? ($company->fbr_pos_environment ?? 'sandbox'),
                    'created_at' => $txn->created_at?->toIso8601String(),
                ];
            } catch (\Throwable $e) {
                Log::warning('Agent: FBR payload generation failed', [
                    'transaction_id' => $txn->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // FBR retired cloud bulk PostData (Code 112) → the agent posts to the LOCAL FBR IMS
        // fiscal component. The local service is authenticated by its own on-PC installation,
        // so no bearer token is needed (sent blank).
        return response()->json([
            'count' => count($invoices),
            'invoices' => $invoices,
            'pra_endpoint' => 'http://localhost:8524/api/IMSFiscal/GetInvoiceNumberByModel',
            'pra_mode' => 'fiscal_device',
            'pra_token' => '',
            'pra_pos_id' => $company->fbr_pos_id,
            // Requested by TaxNest; never presented as proof of the installed
            // shop-PC IMS environment or central FBR receipt.
            'pra_environment' => $company->fbr_pos_environment ?? 'sandbox',
            'requested_environment' => $company->fbr_pos_environment ?? 'sandbox',
            'local_ims_environment_proof' => 'unknown',
            'central_verification' => 'unknown',
            'fiscal_product' => 'fbrpos',
        ]);
    }

    public function submitResult(Request $request)
    {
        $company = $request->attributes->get('agent_company');

        $request->validate([
            'transaction_id' => 'required|integer',
            'success' => 'required|boolean',
            'pra_invoice_number' => 'nullable|string',
            // FBR must be able to receive and quarantine malformed legacy-agent
            // callbacks instead of Laravel rejecting them before evidence is
            // recorded. Both result writers already treat non-arrays as unsafe.
            'response' => 'nullable',
            'error' => 'nullable|string',
            // Agent >= Jul 2026: true when the failure was transport-level (IMS service
            // down / no internet / timeout) — the bill stays QUEUED, never 'failed'.
            'offline' => 'nullable|boolean',
            'outcome_unknown' => 'nullable|boolean',
            'submission_claim' => 'nullable|string|size:64',
            // Additive Agent telemetry. Older agents omit it and remain valid.
            'agent_version' => 'nullable|string|max:40',
            // Additive fiscal-device evidence. These fields are diagnostic only
            // and never authorize or retry an FBR submission.
            'version' => 'nullable|string|max:32',
            'ims_version' => 'nullable|string|max:64',
            'requested_environment' => 'nullable|string|max:20',
            'environment' => 'nullable|string|max:20',
            'client_environment' => 'nullable|string|max:20',
        ]);

        // ===== FBR POS Fiscal Device company =====
        if ($company->agentServesFbr()) {
            return $this->fbrSubmitResult($request, $company);
        }

        // An attempted native collection remains an original FBR read/ack even if today's company mode changed.
        // Do not interpret its numeric transaction ID as an unrelated PRA bill.
        if (Schema::hasTable(NativeCollectionBinding::TABLE)) {
            $original = FbrPosTransaction::where('company_id', $company->id)->find($request->input('transaction_id'));
            if ($original && NativeCollectionBinding::owns($original)) {
                return $this->fbrSubmitResult($request, $company);
            }
        }
        // ===== PRA POS company (default) =====
        $txnId = $request->input('transaction_id');

        $txn = DB::table('pos_transactions')
            ->where('id', $txnId)
            ->where('company_id', $company->id)
            ->first();

        if (!$txn) {
            return response()->json(['error' => 'Transaction not found'], 404);
        }

        // Task 1475: whitespace is NOT a fiscal number. !empty('   ') is true, so a
        // blank number from the agent would have stamped pra_status='submitted' with
        // an unusable number — and this is a query-builder write, so the model's
        // saving() backstop never sees it. Normalise once, here.
        $praInvoiceNumber = trim((string) $request->input('pra_invoice_number', ''));
        $treatAsSuccess = $request->boolean('success') || ($praInvoiceNumber !== '' && preg_match('/^\d{6}[A-Z]{4,6}\d{4,}$/', $praInvoiceNumber));

        // IDEMPOTENT RESULT WRITE. A bill that already carries a fiscal number is
        // settled: PRA holds it under THAT number and the receipt/QR were built
        // from it. A second result for the same row — the agent re-posting after
        // a lost ack, a stale queue entry, or a parallel server-side sender that
        // won the race — must never overwrite the stored number with a different
        // one, nor demote the row to failed/offline. Acknowledge so the agent
        // drops the item, and leave the row exactly as it is.
        $storedNumber = trim((string) ($txn->pra_invoice_number ?? ''));
        if ($storedNumber !== '') {
            Log::info('Agent: result for an already-fiscalised bill ignored (idempotent ack)', [
                'company_id' => $company->id,
                'transaction_id' => $txnId,
                'stored_pra_invoice' => $storedNumber,
                'incoming_pra_invoice' => $praInvoiceNumber !== '' ? $praInvoiceNumber : null,
                'incoming_success' => $request->boolean('success'),
                'conflicting_number' => $praInvoiceNumber !== '' && $praInvoiceNumber !== $storedNumber,
            ]);
            $this->telemetryUpdate($company, ['agent_last_seen' => now()]);

            return response()->json([
                'ok' => true,
                'already_submitted' => true,
                'pra_invoice_number' => $storedNumber,
            ]);
        }

        if ($treatAsSuccess && $praInvoiceNumber !== '') {
            $response = $request->input('response');
            $code = is_array($response) ? ($response['Code'] ?? $response['response_code'] ?? $response['code'] ?? '100') : '100';

            $successUpdate = [
                'pra_status' => 'submitted',
                'pra_invoice_number' => $praInvoiceNumber,
                'pra_response_code' => substr((string) $code, 0, 250),
                'updated_at' => now(),
            ];
            // Task 624: clear stale failure reason once the bill goes through.
            if (\Illuminate\Support\Facades\Schema::hasColumn('pos_transactions', 'pra_error_message')) {
                $successUpdate['pra_error_message'] = null;
            }
            DB::table('pos_transactions')->where('id', $txnId)->update($successUpdate);

            // A transport response or replay alone never establishes fiscal acceptance.
            if ($company->pra_environment === 'production' && is_array($response)
                && \App\Services\FbrPosFiscalResult::explicitAcknowledgement(
                    $response, $request->boolean('success'), $praInvoiceNumber
                ) !== null) {
                CounterObservations::acknowledge($company->id, $this->requestDeviceUid($request), 'pra_ack_at');
            }

            Log::info('Agent: PRA submission success', [
                'company_id' => $company->id,
                'transaction_id' => $txnId,
                'pra_invoice' => $praInvoiceNumber,
                'full_response' => $response,
            ]);
        } else {
            $errMsg = (string) $request->input('error', 'PRA submission failed');

            // Task 1475: the agent claimed success but sent no usable fiscal number.
            // Route it through the ordinary failure handling with a reason the cashier
            // can act on, rather than recording a submission that never happened.
            if ($request->boolean('success') && $praInvoiceNumber === '') {
                $errMsg = 'Agent ne success bheja magar PRA fiscal invoice number nahi diya — bill report nahi hua. Retry karein.';
            }

            // IMS-contact-optional (owner rule Jul 2026): transport-level failures
            // (IMS Fiscal Device service down, no internet, timeout) are NOT PRA
            // rejections — keep the bill QUEUED as 'offline' so it auto-syncs the
            // moment the service/net is back. Pattern rescue covers OLD installed
            // agents that don't send the `offline` flag yet.
            $transportError = $request->boolean('offline')
                || $this->isTransportError($errMsg);
            $newStatus = $transportError ? 'offline' : 'failed';

            $failUpdate = [
                'pra_status' => $newStatus,
                'pra_response_code' => substr($errMsg, 0, 250),
                'updated_at' => now(),
            ];
            // Task 624: store a short cashier-readable reason for the F11 modal.
            if (\Illuminate\Support\Facades\Schema::hasColumn('pos_transactions', 'pra_error_message')) {
                $failUpdate['pra_error_message'] = \App\Services\PraIntegrationService::shortTransportError($errMsg);
            }
            DB::table('pos_transactions')->where('id', $txnId)->update($failUpdate);

            Log::log($transportError ? 'info' : 'warning', 'Agent: PRA submission ' . ($transportError ? 'deferred (offline/IMS unreachable — queued)' : 'failed'), [
                'company_id' => $company->id,
                'transaction_id' => $txnId,
                'error' => $errMsg,
                'response' => $request->input('response'),
            ]);
        }

        $this->telemetryUpdate($company, ['agent_last_seen' => now()]);

        return response()->json(['ok' => true]);
    }

    /**
     * True when an agent-reported error is a TRANSPORT failure (IMS Fiscal Device
     * service not running, no internet, DNS/timeout) rather than a regulator
     * rejection. Covers old installed agents that predate the `offline` flag —
     * their messages contain the raw axios/network error codes.
     */
    private function isTransportError(string $errMsg): bool
    {
        return (bool) preg_match(
            '/ECONNREFUSED|ENOTFOUND|ETIMEDOUT|ECONNABORTED|EHOSTUNREACH|ENETUNREACH|ECONNRESET|socket hang up|Network Error|timeout of \d+ms|localhost:8524 unreachable|NOT running on this PC/i',
            $errMsg
        );
    }

    private function recordFbrCallbackDiagnostic(
        Request $request,
        Company $company,
        FbrPosTransaction $txn
    ): void {
        try {
            if (!\Illuminate\Support\Facades\Schema::hasTable('fbr_pos_callback_diagnostics')) {
                return;
            }

            $response = $request->input('response');
            $response = is_array($response) ? $response : [];
            $reportedFiscalNumber = trim((string) $request->input('pra_invoice_number', ''));
            $safeResponse = FbrService::sanitizeAgentCallbackResponse($response, $reportedFiscalNumber);
            $central = FbrService::callbackCentralFields($response);

            $clientEnvironment = strtolower(trim((string) (
                $request->input('client_environment')
                ?: $request->input('environment', '')
            )));
            if (!in_array($clientEnvironment, ['test', 'production'], true)) {
                $clientEnvironment = null;
            }
            $requestedEnvironment = strtolower(trim((string) $request->input('requested_environment', '')));
            if (!in_array($requestedEnvironment, ['test', 'production'], true)) {
                $requestedEnvironment = null;
            }
            $error = trim((string) $request->input('error', 'FBR submission failed'));
            $safeError = $error === ''
                ? null
                : (FbrService::sanitizeAgentCallbackResponse(['error' => $error])['error'] ?? '[redacted]');

            FbrPosCallbackDiagnostic::create([
                'company_id' => $company->id,
                'transaction_id' => $txn->id,
                'source' => 'fiscal_device_agent',
                'agent_version' => mb_substr((string) (
                    $request->input('agent_version')
                    ?: $request->input('version', '')
                ), 0, 32) ?: null,
                'ims_version' => mb_substr(trim((string) $request->input('ims_version', '')), 0, 64) ?: null,
                'requested_environment' => $requestedEnvironment,
                'client_environment' => $clientEnvironment,
                'callback_received_at' => now(),
                'success' => $request->boolean('success'),
                'offline' => $request->has('offline') ? $request->boolean('offline') : null,
                'response_code' => mb_substr((string) (
                    $response['Code']
                    ?? $response['response_code']
                    ?? $response['code']
                    ?? ''
                ), 0, 64) ?: null,
                'invoice_number_field' => FbrService::callbackInvoiceNumberField($response),
                'central_sync_status' => $central['central_sync_status'],
                'central_reference' => $central['central_reference'],
                'response_diagnostics' => $safeResponse ?: null,
                'error_message' => $safeError ? mb_substr($safeError, 0, 1000) : null,
            ]);
        } catch (\Throwable $e) {
            // Diagnostics must never make an otherwise valid agent result fail.
            Log::warning('Agent: FBR callback diagnostic could not be persisted', [
                'company_id' => $company->id,
                'transaction_id' => $txn->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** Already inside the company-and-mirror transaction. No callback can authorize a second send. */
    private function nativeCollectionResult(Request $request, Company $company, FbrPosTransaction $bill)
    {
        $uid = $this->requestDeviceUid($request);
        abort_unless($uid && NativeCollectionBinding::matchesOriginalDevice($bill, $uid), 404);
        $proof = NativeCollectionBinding::reviewedProofId($bill);
        $claim = $request->input('submission_claim');
        abort_unless($proof && is_string($claim) && preg_match('/\A[0-9a-f]{64}\z/', $claim), 409);
        $evidence = DB::table(FbrPosSubmissionEvidenceService::TABLE)->where('company_id', $company->id)
            ->where('transaction_id', $bill->id)->where('requested_environment', 'sandbox')
            ->where('channel', 'local_fiscal_device')->where('endpoint_class', 'local_fbr_ims')
            ->where('reviewed_device_proof_id', $proof)->where('dispatch_count', 1)->lockForUpdate()->first();
        abort_unless($evidence && $evidence->device_uid === $uid && $bill->fbr_requested_environment_snapshot === 'sandbox'
            && $bill->fbr_device_uid_snapshot === $uid && hash_equals((string) $evidence->submission_claim_hash, hash('sha256', $claim))
            && hash_equals((string) $evidence->pos_id_fingerprint, hash('sha256', (string) $bill->fbr_pos_id_snapshot)), 409);
        $activeProof = \App\Services\ReviewedDeviceProof::reviewedProof((int) $company->id, $uid, (string) $bill->fbr_pos_id_snapshot, 'sandbox');
        $device = DB::table('pos_agent_devices')->where(['company_id' => $company->id, 'device_uid' => $uid])->lockForUpdate()->first(['device_uid']);
        abort_unless($device?->device_uid === $uid && (int) $activeProof?->id === $proof, 404);
        $body = $request->input('response');
        $body = is_array($body) ? $body : null;
        $code = \App\Services\FbrPosFiscalResult::code($body);
        $number = trim((string) $request->input('pra_invoice_number', ''));
        // The native Agent calls sandbox "test". Missing diagnostics do not prove an
        // environment; an explicitly contradictory environment cannot prove acceptance.
        $consistent = true;
        foreach (['requested_environment', 'client_environment', 'environment'] as $key) {
            if ($request->filled($key) && !in_array(strtolower(trim((string) $request->input($key))), ['sandbox', 'test', 'testing'], true)) {
                $consistent = false;
            }
        }
        $accepted = $consistent && ! $request->boolean('offline') && ! $request->boolean('outcome_unknown')
            && \App\Services\FbrPosFiscalResult::explicitAcknowledgement($body, $request->boolean('success'), $number) !== null
            && NativeCollectionBinding::permitsFiscalNumber($bill, $number);
        if ($bill->fbr_invoice_number !== null) {
            // A replay only acknowledges the already-verified original. It must not repair or manufacture evidence.
            abort_unless($accepted && $bill->fbr_invoice_number === $number && $bill->fbr_status === 'submitted'
                && $bill->fbr_response_code === '100' && $evidence->result_state === 'local_accepted'
                && $evidence->response_code === '100' && $evidence->callback_at && NativeCollectionBinding::hasAcknowledgement($bill, $number)
                && hash_equals((string) $evidence->fiscal_number_fingerprint, hash('sha256', $number)), 409);
            return response()->json(['ok' => true, 'already_submitted' => true, 'pra_invoice_number' => $number]);
        }
        abort_unless(hash_equals((string) $bill->fbr_submission_hash, $claim)
            && in_array($bill->fbr_status, ['pending', 'verification_pending'], true)
            && in_array($evidence->result_state, ['dispatched', 'verification_pending'], true), 409);

        // The existing reviewed rejection is deliberately narrower than the general legacy callback.
        $rejected = $consistent && ! $request->boolean('success') && ! $request->boolean('outcome_unknown') && ! $request->boolean('offline')
            && $number === '' && $body && ! \App\Services\FbrPosFiscalResult::hasInvoiceEvidence($body)
            && in_array($code, ['102'], true);
        if ($accepted) {
            $accepted = NativeCollectionBinding::reserveAcknowledgement($bill, $number);
        }
        $state = $accepted ? 'local_accepted' : ($rejected ? 'rejected' : 'verification_pending');
        $safeCode = $accepted ? '100' : ($rejected ? $code : null);
        $safeNumber = $accepted ? $number : null;
        $bill->update(array_merge([
            'fbr_status' => $accepted ? 'submitted' : ($rejected ? 'failed' : 'verification_pending'),
            'fbr_invoice_number' => $safeNumber, 'fbr_response_code' => $safeCode,
            'fbr_response' => $accepted ? ['Code' => '100'] : null,
            'fbr_submission_hash' => $accepted ? null : $claim,
        ], FbrService::fbrErrorPatch($accepted ? null : ($rejected ? 'IMS rejected the original payment.' : 'Original IMS payment requires verification.'))));
        app(FbrPosSubmissionEvidenceService::class)->recordResult($company, $bill, $body, $safeCode, $safeNumber,
            $state, $request->input('agent_version'));
        // The legacy evidence service tolerates unavailable schemas. Bound Connect acknowledgements may not.
        $written = DB::table(FbrPosSubmissionEvidenceService::TABLE)->where('id', $evidence->id)
            ->where('result_state', $state)->where('submission_claim_hash', hash('sha256', $claim))
            ->where('response_code', $safeCode)->whereNotNull('callback_at')
            ->where('fiscal_number_fingerprint', $safeNumber ? hash('sha256', $safeNumber) : null)->lockForUpdate()->first();
        abort_unless($written, 503);
        \App\Services\CollectionFbrSubmission::reconcile($bill);
        $this->telemetryUpdate($company, ['agent_last_seen' => now()]);
        return response()->json(['ok' => true, 'verification_pending' => $state === 'verification_pending']);
    }

    /**
     * FBR POS submit-result callback. Writes to fbr_pos_transactions. Success requires the
     * agent to report success=true WITH a non-empty invoice number — the PRA-specific
     * fiscal-number regex is deliberately NOT applied (FBR IMS invoice formats differ).
     */
    private function fbrSubmitResult(Request $request, Company $company)
    {
        return DB::transaction(function () use ($request, $company) {
        // Serialize reviewed proof revocation with acknowledgement authority.
        Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
        $txnId = $request->input('transaction_id');

        $txn = FbrPosTransaction::where('id', $txnId)
            ->where('company_id', $company->id)
            // Serialize competing callbacks so an already-issued fiscal
            // identity can never be observed as empty by two workers.
            ->lockForUpdate()
            ->first();

        if (!$txn) {
            return response()->json(['error' => 'Transaction not found'], 404);
        }
        if (NativeCollectionBinding::owns($txn)) {
            return $this->nativeCollectionResult($request, $company, $txn);
        }
        $labIms = \App\Services\LabImsOnboarding::eligible($company) || $txn->invoice_mode === ImsSaleProfile::MODE;
        if ($labIms) {
            $link = \App\Services\LabImsTransport::link($company, $txn);
            $deviceUid = $this->requestDeviceUid($request);
            if (! $link || $link->device_uid !== $deviceUid) {
                return response()->json(['error' => 'Transaction not found'], 404);
            }
            $claim = (string) $request->input('submission_claim');
            $dispatch = DB::table(FbrPosSubmissionEvidenceService::TABLE)->where('company_id', $company->id)
                ->where('transaction_id', $txn->id)->where('device_uid', $deviceUid)
                ->where('requested_environment', $link->environment)->first();
            if (! $claim || ! $dispatch?->submission_claim_hash
                || ! hash_equals($dispatch->submission_claim_hash, hash('sha256', $claim))) {
                return response()->json(['error' => 'stale_submission_claim'], 409);
            }
        }

        $fbrInvoiceNumber = trim((string) $request->input('pra_invoice_number', ''));
        $this->recordFbrCallbackDiagnostic($request, $company, $txn);
        $response = $request->input('response');
        $code = \App\Services\FbrPosFiscalResult::code(is_array($response) ? $response : null);
        $explicitCode100 = $code === '100';
        $treatAsSuccess = \App\Services\FbrPosFiscalResult::explicitAcknowledgement(
            is_array($response) ? $response : null,
            $request->boolean('success'),
            $fbrInvoiceNumber
        ) !== null;
        $evidence = app(FbrPosSubmissionEvidenceService::class);
        $numberOnly = false;
        $reportedClaim = $request->input('submission_claim');
        $deviceUid = $this->requestDeviceUid($request);
        if (!$treatAsSuccess && $code === null && $reportedClaim && $deviceUid
            && $txn->fbr_status === 'pending' && $txn->fbr_submission_hash
            && $txn->fbr_agent_claimed_at && \Illuminate\Support\Carbon::parse($txn->fbr_agent_claimed_at)->gt(now()->subMinutes(3))
            && hash_equals((string)$txn->fbr_submission_hash,(string)$reportedClaim)
            && $txn->fbr_requested_environment_snapshot === 'production'
            && \Illuminate\Support\Facades\Schema::hasColumn(FbrPosSubmissionEvidenceService::TABLE,'reviewed_device_proof_id')) {
            $dispatch = DB::table(FbrPosSubmissionEvidenceService::TABLE)->where('company_id',$company->id)->where('transaction_id',$txn->id)->first();
            $proof = app(\App\Services\ReviewedDeviceProof::class)->reviewedProof((int)$company->id,$deviceUid,(string)$txn->fbr_pos_id_snapshot,'production');
            $number = \App\Services\ImsNumberOnlyAcknowledgement::number($response,(string)$txn->fbr_pos_id_snapshot,$request->input('ims_diagnostic'),(array)$request->input('ims_response_fields',[]));
            $numberOnly = $dispatch && $proof && (int)$dispatch->reviewed_device_proof_id === (int)$proof->id
                && $dispatch->device_uid === $deviceUid && $dispatch->requested_environment === 'production'
                && hash_equals((string)$dispatch->submission_claim_hash,hash('sha256',(string)$reportedClaim))
                && $number && hash_equals($number,$fbrInvoiceNumber);
            $treatAsSuccess = (bool)$numberOnly;
        }


        // Idempotent callback: once an explicit Code-100 result stamped this
        // row, a late/stale callback must not replace its fiscal number or
        // demote it. The agent receives an ack and drops the queued callback.
        $storedNumber = trim((string) ($txn->fbr_invoice_number ?? ''));
        if ($storedNumber !== '') {
            $storedWasAccepted = in_array((string)$txn->fbr_response_code, ['100','NUMBER_ONLY_REVIEWED'], true);
            $evidence->recordResult(
                $company,
                $txn,
                $storedWasAccepted ? ($txn->fbr_response ?? $response) : $response,
                $storedWasAccepted ? ($txn->fbr_response_code === '100' ? '100' : null) : $code,
                $storedNumber,
                $storedWasAccepted ? 'local_accepted' : 'verification_pending',
                $request->input('agent_version')
            );
            $this->telemetryUpdate($company, ['agent_last_seen' => now()]);

            return response()->json([
                'ok' => true,
                'already_submitted' => true,
                'pra_invoice_number' => $storedNumber,
            ]);
        }

        $reportedClaim = $request->input('submission_claim');
        if ($reportedClaim !== null && !hash_equals((string) ($txn->fbr_submission_hash ?? ''), (string) $reportedClaim)) {
            return response()->json(['error' => 'stale_submission_claim'], 409);
        }
        if ($reportedClaim && \Illuminate\Support\Facades\Schema::hasColumn(FbrPosSubmissionEvidenceService::TABLE,'device_uid')) {
            $bound = DB::table(FbrPosSubmissionEvidenceService::TABLE)->where('company_id',$company->id)->where('transaction_id',$txn->id)->first();
            if ($bound?->device_uid && $bound->device_uid !== $deviceUid) return response()->json(['error'=>'wrong_dispatch_device'],409);
        }
        if ($txn->fbr_status === 'verification_pending' && !$treatAsSuccess) {
            return response()->json(['ok' => true, 'verification_pending' => true]);
        }

        if ($treatAsSuccess) {
            $safeResponse = is_array($response)
                ? FbrService::sanitizeAgentCallbackResponse($response, $fbrInvoiceNumber)
                : null;

            $txn->update(array_merge([
                'fbr_status' => 'submitted',
                'fbr_invoice_number' => $fbrInvoiceNumber,
                'fbr_response_code' => $numberOnly ? 'NUMBER_ONLY_REVIEWED' : '100',
                'fbr_response' => $safeResponse,
                'fbr_submission_hash' => null,
            ], \App\Services\FbrService::fbrErrorPatch(null)));

            $evidence->recordResult(
                $company,
                $txn,
                $response,
                $numberOnly ? null : '100',
                $fbrInvoiceNumber,
                'local_accepted',
                $request->input('agent_version')
            );

            if ($company->isLocalCollectionPilot()) {
                \App\Services\CollectionFbrSubmission::reconcile($txn);
            }

            if ($reportedClaim && $deviceUid && isset($bound) && $bound->device_uid === $deviceUid
                && $bound->requested_environment === 'production') {
                CounterObservations::acknowledge($company->id, $deviceUid, 'ims_local_ack_at');
            }

            Log::info('Agent: FBR submission success', [
                'company_id' => $company->id,
                'transaction_id' => $txnId,
                'fbr_invoice' => $fbrInvoiceNumber,
            ]);
        } else {
            $errMsg = (string) $request->input('error', 'FBR submission failed');

            // A success claim with a number but no explicit Code 100 is not a
            // rejection and is not safe to retry automatically: local IMS may
            // have allocated a number. Hold it for reconciliation without
            // stamping the transaction's fiscal-number field.
            $ambiguousSuccess = $request->boolean('success')
                && $fbrInvoiceNumber !== ''
                && !$treatAsSuccess;

            $unknownOutcome = ($txn->invoice_mode === ImsSaleProfile::MODE && $code === null)
                || $request->boolean('outcome_unknown')
                || ($explicitCode100 && !$treatAsSuccess)
                || ($code === null && $response !== null)
                || preg_match('/timed?\s*out|timeout|ECONNABORTED|ECONNRESET|socket hang up/i', $errMsg);

            if ($ambiguousSuccess || $unknownOutcome) {
                $reason = !is_array($response)
                    ? 'Agent success callback had a malformed response; explicit FBR IMS Code 100 was not proven.'
                    : ($code === null
                        ? 'Agent success callback omitted the FBR IMS response code; explicit Code 100 was not proven.'
                        : ($explicitCode100
                            ? 'FBR IMS fiscal number was missing, invalid or did not match the callback.'
                            : 'Agent success callback carried FBR IMS code ' . mb_substr($code, 0, 40) . ', not Code 100.'));
                if ($unknownOutcome) $reason = 'FBR IMS may have accepted this invoice; reconcile its existing USIN before any retry.';
                $txn->update(array_merge([
                    'fbr_status' => 'verification_pending',
                    'fbr_response_code' => $code === null ? null : mb_substr($code, 0, 250),
                    'fbr_submission_hash' => $labIms ? $txn->fbr_submission_hash : null,
                ], \App\Services\FbrService::fbrErrorPatch($reason)));
                $evidence->recordResult(
                    $company,
                    $txn,
                    $response,
                    $code,
                    $fbrInvoiceNumber,
                    'verification_pending',
                    $request->input('agent_version')
                );
                $this->telemetryUpdate($company, ['agent_last_seen' => now()]);

                return response()->json(['ok' => true, 'verification_pending' => true]);
            }

            // Same IMS-contact-optional rule as PRA: transport failures stay QUEUED
            // ('offline') and auto-retry; only real FBR rejections become 'failed'.
            $transportError = $request->boolean('offline')
                || $this->isTransportError($errMsg);
            $newStatus = $transportError ? 'offline' : 'failed';

            // Task 627: asal wajah bill par save (F11 modal) — transport errors get the
            // short Roman-Urdu reason, real FBR rejections keep the raw message.
            $txn->update(array_merge([
                'fbr_status' => $newStatus,
                'fbr_response_code' => substr($errMsg, 0, 250),
                'fbr_submission_hash' => null,
            ], \App\Services\FbrService::fbrErrorPatch(
                $transportError ? \App\Services\FbrService::shortFbrTransportError($errMsg) : $errMsg
            )));

            $evidence->recordResult(
                $company,
                $txn,
                $response,
                $code,
                $fbrInvoiceNumber ?: null,
                $transportError ? 'transport_deferred' : 'rejected',
                $request->input('agent_version')
            );

            Log::log($transportError ? 'info' : 'warning', 'Agent: FBR submission ' . ($transportError ? 'deferred (offline/IMS unreachable — queued)' : 'failed'), [
                'company_id' => $company->id,
                'transaction_id' => $txnId,
                'error' => $errMsg,
                'response' => $request->input('response'),
            ]);
        }

        $this->telemetryUpdate($company, ['agent_last_seen' => now()]);

        return response()->json(['ok' => true]);
        });
    }

    // =====================================================
    // SILENT PRINTER ROUTING (Desktop Sync Agent print jobs)
    // =====================================================

    /**
     * Agent reports the shop PC's installed printers (on start + every 5 min).
     * Stored inside companies.pos_printer_settings so the Printer Settings page
     * can offer real dropdowns.
     */
    /**
     * Task 1075: Detect a Windows text-only/generic driver from the printer queue
     * name or display name.  Conservative patterns only — known thermal model names
     * (POS-80, XP-80, TM-T88, RP-80, etc.) are deliberately NOT flagged because
     * those are valid thermal queues.  Only flag strings that unmistakably identify
     * a plain-text driver (no ESC/POS, no graphics, no bold).
     */
    private static function detectTextOnlyPrinter(string $name, string $displayName): bool
    {
        foreach ([$name, $displayName] as $candidate) {
            $lower = strtolower($candidate);
            // "Generic / Text Only", "Generic Text Only", "Generic Text"
            if (str_contains($lower, 'generic text') || str_contains($lower, 'generic/text') || str_contains($lower, 'generic / text')) {
                return true;
            }
            // "Text Only", "Text-Only", "TextOnly"
            if (str_contains($lower, 'text only') || str_contains($lower, 'text-only') || str_contains($lower, 'textonly')) {
                return true;
            }
            // "Raw Text" (some legacy PostScript / text-passthrough drivers)
            if (str_contains($lower, 'raw text')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Task 1187 — Agent setup printer picker.
     *
     * Called when the shopkeeper explicitly picks a printer from the agent setup
     * form and saves. Two effects:
     *  1. Stores the choice on this device's row (pos_agent_devices.receipt_printer)
     *     so the Printer Settings page reflects it without extra admin work.
     *  2. When explicit=true (real thermal printer, not PDF/XPS/OneNote):
     *     enables company-level silent receipt printing the same way the
     *     one-click enable prompt does — prompt_dismissed_at is stamped so the
     *     shop is never nagged afterwards.
     *
     * Precedence rules (owner voice note):
     *  - explicit=true  → device printer + activate company silent print
     *  - explicit=false → device printer only (restart carrying saved choice,
     *                     dropdown was never changed — precedence preserved)
     *  - blank printer  → no-op (never wipe an existing choice on either side)
     *  - admin edit from Printer Settings survives agent restarts because an
     *    unchanged dropdown sends explicit=false (no activation, no wipe).
     *  - a deliberately-OFF shop is only re-enabled by a fresh explicit pick,
     *    never by an unchanged re-save.
     */
    public function setDevicePrinter(Request $request)
    {
        $company = $request->attributes->get('agent_company');

        $validated = $request->validate([
            'receipt_printer' => 'nullable|string|max:255',
            'explicit'        => 'nullable|boolean',
        ]);

        $printer  = trim((string) ($validated['receipt_printer'] ?? ''));
        $explicit = (bool) ($validated['explicit'] ?? false);

        // Blank printer = never wipe; return current state and exit.
        if ($printer === '') {
            return response()->json([
                'ok'                    => true,
                'silent_print_enabled'  => $company->printerSettings()['silent_print_enabled'],
            ]);
        }

        // 1. Update per-device receipt_printer so Printer Settings page reflects
        //    the agent-side pick without any admin action.
        // Remember the device's previously-saved printer BEFORE the upsert —
        // an unchanged re-save (same printer posted again, e.g. the setup form
        // reopened and Saved without touching the dropdown) must never count
        // as a fresh explicit pick for a deliberately-OFF shop (see step 2).
        $priorDevicePrinter = null;
        if (self::deviceRoutingReady()) {
            $uid = $this->requestDeviceUid($request);
            if ($uid) {
                try {
                    $priorDevicePrinter = \App\Models\PosAgentDevice::where('company_id', $company->id)
                        ->where('device_uid', $uid)
                        ->value('receipt_printer');
                } catch (\Throwable $e) {
                    // Registry hiccup — fall through with null (legacy behavior).
                }
                try {
                    \App\Models\PosAgentDevice::updateOrCreate(
                        ['company_id' => $company->id, 'device_uid' => $uid],
                        [
                            'receipt_printer' => $printer,
                            'last_seen_at'    => now(),
                            // Keep hostname/name in sync (heartbeat may not have
                            // run yet if the shopkeeper saves on first launch).
                            ...(trim((string) $request->input('hostname', '')) !== ''
                                ? ['hostname' => mb_substr(trim((string) $request->input('hostname')), 0, 120)]
                                : []),
                        ]
                    );
                } catch (\Throwable $e) {
                    // Race on first beat — next save self-heals; never block.
                }
            }
        }

        // 2. Explicit real-printer pick → enable company-level silent printing.
        //    "Silent print OFF by default" shops get printing in one step from
        //    the agent setup form — no separate panel visit required.
        $silentNowEnabled = $company->printerSettings()['silent_print_enabled'];

        // Unchanged re-save guard: the shop is silent-OFF and this device posted
        // the exact printer it already had saved — that is a Save-button reflex,
        // not a fresh deliberate pick. Never reactivate an OFF shop from it.
        // (A genuinely new/changed real-printer pick still activates below.)
        if ($explicit && !$silentNowEnabled
            && $priorDevicePrinter !== null && trim((string) $priorDevicePrinter) === $printer) {
            $explicit = false;
            Log::info('Agent: unchanged printer re-save ignored (shop silent-OFF)', [
                'company_id'      => $company->id,
                'receipt_printer' => $printer,
            ]);
        }

        if ($explicit) {
            // Fresh-row merge — the admin's panel picks saved meanwhile survive.
            // telemetryMergeJson: does NOT bump companies.updated_at (sale-screen boot
            // fingerprint must not flap on every agent save — same guard as heartbeat).
            $this->telemetryMergeJson($company, 'pos_printer_settings', function (array $current) use ($printer): array {
                $settings = \App\Models\Company::printerSettingsFrom($current);
                $settings['silent_print_enabled'] = true;
                // Stamp dismiss so the one-click banner never re-appears (deliberate
                // human choice from the agent setup form = same semantic as the banner).
                $settings['prompt_dismissed_at'] = now()->toIso8601String();
                // Single-counter shops: set the company-level receipt_printer too so
                // bills route correctly even before the admin visits Printer Settings.
                // Multi-counter shops already have per-device routing; company-level
                // stays as-is if already set by the admin (most-recent-deliberate-
                // choice rule: the admin panel wins if they set it explicitly there).
                if (empty($settings['receipt_printer'])) {
                    $settings['receipt_printer'] = $printer;
                }
                return $settings;
            });
            $silentNowEnabled = true;

            Log::info('Agent: silent print activated from setup form', [
                'company_id'      => $company->id,
                'receipt_printer' => $printer,
            ]);
        }

        return response()->json([
            'ok'                   => true,
            'silent_print_enabled' => $silentNowEnabled,
        ]);
    }

    public function reportPrinters(Request $request)
    {
        $company = $request->attributes->get('agent_company');

        $validated = $request->validate([
            'printers' => 'required|array|max:50',
            'printers.*.name' => 'required|string|max:255',
            'printers.*.displayName' => 'nullable|string|max:255',
            'printers.*.isDefault' => 'nullable|boolean',
        ]);

        $printers = collect($validated['printers'])->map(fn ($p) => [
            'name' => $p['name'],
            'displayName' => $p['displayName'] ?? $p['name'],
            'isDefault' => (bool) ($p['isDefault'] ?? false),
            // Task 1075: flag text-only/generic drivers so the Printer Settings
            // page can warn before garbled receipts happen. Conservative patterns
            // only — known thermal model names (POS-80, XP-80, TM-T88…) are never
            // flagged even though they can look similar.
            'isTextOnly' => self::detectTextOnlyPrinter($p['name'], $p['displayName'] ?? $p['name']),
        ])->values()->all();

        // The agent owns ONLY available_printers + printers_reported_at. Merging
        // onto the FRESH row (row lock) means a report that started before the
        // admin saved receipt/KOT picks on the panel can no longer erase them.
        $settings = $this->telemetryMergeJson($company, 'pos_printer_settings', function (array $current) use ($printers): array {
            $settings = \App\Models\Company::printerSettingsFrom($current);
            $settings['available_printers'] = $printers;
            $settings['printers_reported_at'] = now()->toIso8601String();
            return $settings;
        }, ['agent_last_seen' => now()]);

        // Task 1166: also store THIS counter's own printer list on its device
        // row, so the Printer Settings page can offer a per-device dropdown.
        // Company-wide list above stays exactly as before (legacy fallback —
        // last reporter wins, same as today).
        $this->syncAgentDevice($company, $request, [
            'printers' => $settings['available_printers'],
            'printers_reported_at' => now(),
        ]);

        return response()->json(['ok' => true, 'count' => count($settings['available_printers'])]);
    }

    /**
     * Atomically claim up to 10 pending print jobs for this company.
     * Two-step token claim (UPDATE ... LIMIT, then SELECT by token) — race-safe
     * without lockForUpdate, matching the fail-safe patterns used elsewhere.
     */
    public function claimPrintJobs(Request $request)
    {
        $company = $request->attributes->get('agent_company');

        // Task 1166 — per-counter routing. Claim visibility rules:
        //   agent WITH device_uid    → its own stamped jobs + unstamped (legacy) jobs
        //   agent WITHOUT device_uid → unstamped jobs ONLY (a legacy agent must
        //                              never race another counter's stamped bill)
        // Column-guarded: pre-migration prod behaves exactly as before.
        $deviceUid = self::deviceRoutingReady() ? $this->requestDeviceUid($request) : null;
        $deviceAware = self::deviceRoutingReady();
        if ($deviceAware) {
            // Poll beats keep the device row's last_seen fresh (throttled) so
            // the Printer Settings page and enqueue-time routing see it online.
            $registry = $this->syncAgentDevice($company, $request);
        }

        // An unstamped job is company-wide, but it is not printer-agnostic.
        // Once this device has reported an authoritative printer list, let it
        // compete only for unstamped jobs whose target queue it actually has.
        // This preserves shared-printer failover between capable counters while
        // preventing an unrelated company Agent from winning the claim and then
        // failing with "Invalid deviceName provided". Devices that have never
        // reported printers retain the legacy scope until their first report.
        $reportedPrinterNames = null;
        if ($deviceAware && $deviceUid) {
            try {
                $device = $registry ?? \App\Models\PosAgentDevice::query()
                    ->where('company_id', $company->id)
                    ->where('device_uid', $deviceUid)
                    ->first(['printers', 'printers_reported_at']);
                if ($device?->printers_reported_at) {
                    $reportedPrinterNames = collect($device->printers ?? [])
                        ->pluck('name')
                        ->filter(fn ($name) => is_string($name) && trim($name) !== '')
                        ->map(fn ($name) => trim($name))
                        ->unique()
                        ->values()
                        ->all();
                }
            } catch (\Throwable $e) {
                // Registry reads are best-effort. A schema/transient failure
                // keeps the established claim behavior rather than stopping
                // all company printing.
                $reportedPrinterNames = null;
            }
        }

        // Housekeeping (stale requeue + purge) is throttled to once per 30s per
        // company — with long-polling agents this endpoint runs far more often
        // and the maintenance queries must not run on every pass.
        if (\Illuminate\Support\Facades\Cache::add('print_jobs_housekeeping_' . $company->id, 1, 30)) {
            $this->printJobsHousekeeping($company);
        }

        // Long-poll (agent v1.6.2+, ZFC "instant print" request Aug 2026):
        // ?wait=N holds this request up to N seconds (capped) checking for
        // pending jobs every 250ms, so a job enqueued mid-hold is claimed near
        // instantly instead of waiting out a fixed poll interval. Older agents
        // send no wait param and behave exactly as before. `held` in the
        // response tells the new agent whether the server actually waited —
        // if not (old server / instant answer), the agent adds its own delay
        // so it never tight-loops.
        $wait = min(max((int) $request->query('wait', 0), 0), max(0, (int) config('print.longpoll_max_wait', 8)));
        // PHP's built-in dev server (artisan serve) handles few/one request(s)
        // at a time — a held long-poll would block the whole dev site. Keep
        // holds very short there; production runs PHP-FPM.
        if ($wait > 0 && PHP_SAPI === 'cli-server') {
            $wait = min($wait, 2);
        }
        $held = false;
        $pendingExists = fn () => $this->eligiblePendingPrintJobIds(
            $company,
            $deviceAware,
            $deviceUid,
            $reportedPrinterNames,
            1
        ) !== [];
        $hasPending = $pendingExists();

        // Activity gate (Aug 2026 — "server bohat slow" incident). A held poll
        // occupies one PHP worker for up to $wait seconds. The shared cPanel
        // host runs a TINY lsphp pool (observed: 4), so agents that long-poll
        // around the clock were sleeping on most of it while a counter's own
        // page request queued behind them — invisible to the slow-request log,
        // because the wait happens BEFORE PHP boots.
        //
        // Holding is therefore allowed only while a company is actually
        // printing: the marker is (re)armed whenever a poll sees a real job,
        // and expires after a quiet spell. An idle/closed shop short-polls
        // instead, which costs ~40ms of worker time per poll instead of 8s.
        // Cost to print latency is at most one short-poll interval on the
        // FIRST job after a quiet spell — that job is picked up by the very
        // next short-poll anyway, and the rush that follows prints instantly.
        $activeKey = 'print_recent_activity_' . $company->id;
        $activeMinutes = max(1, (int) config('print.active_window_minutes', 20));
        if ($hasPending) {
            \Illuminate\Support\Facades\Cache::put($activeKey, 1, now()->addMinutes($activeMinutes));
        }
        if ($wait > 0 && !$hasPending && !\Illuminate\Support\Facades\Cache::has($activeKey)) {
            $wait = 0; // quiet shop — never tie up a worker
        }
        if ($wait > 0 && !$hasPending) {
            // Bounded admission: each held long-poll occupies one PHP worker
            // (sleeping) for up to $wait seconds. Cap concurrent holds so a
            // fleet of agents can never crowd out normal POS traffic — over
            // the cap we answer instantly (held:false) and the agent falls
            // back to its own 1.5s short-poll delay. Slot acquisition is
            // ATOMIC: MySQL GET_LOCK per slot (auto-released if the
            // connection/worker dies — leak-proof), Cache::add slot keys on
            // other drivers (tests).
            $slot = $this->acquireLongPollSlot();
            if ($slot === null) {
                // Trip visibility (throttled): if this fires often, the cap /
                // hold strategy needs revisiting before more shops enable it.
                if (\Illuminate\Support\Facades\Cache::add('print_jobs_longpoll_cap_log', 1, 60)) {
                    \Log::info('PRINT_LONGPOLL cap reached — answering short-poll', [
                        'max' => $this->longPollMaxHolds(), 'company_id' => $company->id,
                    ]);
                }
            } else {
                try {
                    $held = true;
                    $deadline = microtime(true) + $wait;
                    while (microtime(true) < $deadline) {
                        $this->longPollPause();
                        if ($hasPending = $pendingExists()) {
                            break;
                        }
                    }
                } finally {
                    $this->releaseLongPollSlot($slot);
                }
            }
        }

        if (!$hasPending) {
            return response()->json(['ok' => true, 'jobs' => [], 'count' => 0, 'held' => $held]);
        }

        $token = (string) \Illuminate\Support\Str::uuid();
        $claimIds = $this->eligiblePendingPrintJobIds(
            $company,
            $deviceAware,
            $deviceUid,
            $reportedPrinterNames,
            10
        );
        if ($claimIds === []) {
            return response()->json(['ok' => true, 'jobs' => [], 'count' => 0, 'held' => $held]);
        }
        $claimFields = ['status' => 'printing', 'claim_token' => $token,
            'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()];
        if (Schema::hasColumn('pos_print_jobs', 'result_outcome')) {
            $claimFields += ['result_outcome' => null, 'result_received_at' => null, 'no_document_reason' => null];
        }
        DB::table('pos_print_jobs')
            ->where('company_id', $company->id)
            ->where('status', 'pending')
            ->when($deviceAware, fn ($q) => $q->where(fn ($route) =>
                $route->whereNull('device_uid')->when($deviceUid, fn ($assigned) => $assigned->orWhere('device_uid', $deviceUid))))
            ->whereIn('id', $claimIds)
            ->update($claimFields);

        $jobs = DB::table('pos_print_jobs')
            ->where('company_id', $company->id)
            ->where('claim_token', $token)
            ->orderBy('id')
            ->get([
                'id', 'type', 'target_printer', 'transaction_id',
                'restaurant_order_id', 'render_query', 'printed_item_ids', 'created_at', 'claim_token', 'attempts',
            ]);

        foreach ($jobs as $claimedJob) {
            \App\Services\PrintJobEvidence::record($company->id, 'claimed', $claimedJob->id, $claimedJob->attempts,
                ['device_uid' => $deviceUid, 'agent_version' => $request->input('version'),
                    'target_printer' => $claimedJob->target_printer, 'type' => $claimedJob->type]);
        }

        return response()->json(['ok' => true, 'jobs' => $jobs, 'count' => $jobs->count(), 'held' => $held]);
    }

    /**
     * Max concurrent held long-polls across ALL agents — deployment-tunable
     * via config/print.php (PRINT_LONGPOLL_MAX_HOLDS in .env; read through
     * config() so it stays correct under config:cache). Default is a very
     * conservative 3: the shared cPanel host's FPM pool size is not
     * introspectable, so the cap must sit safely below even small pools and
     * always leave workers free for normal POS traffic. Agents refused a
     * hold fall back to a 1.5s short-poll.
     */
    protected function longPollMaxHolds(): int
    {
        $v = config('print.longpoll_max_holds', 1);
        return max(1, is_numeric($v) ? (int) $v : 1);
    }

    /**
     * Atomically acquire one of the longPollMaxHolds() hold slots.
     * Returns an opaque slot handle, or null when all slots are taken.
     *
     * MySQL: GET_LOCK(name, 0) per slot — atomic across workers, and the
     * server auto-releases the lock if the holding connection dies, so a
     * killed request can never leak a slot.
     * Other drivers (sqlite tests): Cache::add per slot key — atomic within
     * the store; the 15s TTL self-heals any leak.
     */
    protected function acquireLongPollSlot(): ?string
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            for ($i = 0; $i < $this->longPollMaxHolds(); $i++) {
                $name = 'taxnest_print_longpoll_' . $i;
                try {
                    $row = DB::selectOne('SELECT GET_LOCK(?, 0) AS l', [$name]);
                    if ((int) ($row->l ?? 0) === 1) {
                        return $name;
                    }
                } catch (\Throwable $e) {
                    return null; // lock machinery unavailable → be conservative, short-poll
                }
            }
            return null;
        }
        for ($i = 0; $i < $this->longPollMaxHolds(); $i++) {
            $key = 'print_jobs_longpoll_slot_' . $i;
            if (\Illuminate\Support\Facades\Cache::add($key, 1, 15)) {
                return $key;
            }
        }
        return null;
    }

    protected function releaseLongPollSlot(string $slot): void
    {
        if (str_starts_with($slot, 'taxnest_print_longpoll_')) {
            try { DB::select('SELECT RELEASE_LOCK(?)', [$slot]); } catch (\Throwable $e) {}
            return;
        }
        \Illuminate\Support\Facades\Cache::forget($slot);
    }

    /**
     * One 250ms tick of the hold loop — separated so integration tests can
     * override it (e.g. enqueue a job mid-hold to prove early wake-up).
     */
    protected function longPollPause(): void
    {
        // 500ms, not 250ms: the inner re-check is a DB round trip, so a held
        // 8s poll used to cost ~32 queries. Printing does not feel any
        // different at half the cadence, and it halves the polling load the
        // shared MySQL sees during a rush.
        usleep(500000);
    }

    /**
     * Pending jobs this agent may claim. Stamped jobs stay owner-only.
     * Unstamped jobs match reported printer names after case/space fold so
     * a rename-spacing mismatch cannot hide a valid kitchen queue. The
     * stored target_printer snapshot is not rewritten.
     *
     * @param  list<string>|null  $reportedPrinterNames
     * @return list<int>
     */
    private function eligiblePendingPrintJobIds($company, bool $deviceAware, ?string $deviceUid, ?array $reportedPrinterNames, int $limit): array
    {
        $q = DB::table('pos_print_jobs')
            ->where('company_id', $company->id)
            ->where('status', 'pending')
            ->orderBy('id');
        $columns = ['id', 'target_printer'];
        if ($deviceAware) {
            $columns[] = 'device_uid';
            if ($deviceUid) {
                $q->where(function ($w) use ($deviceUid) {
                    $w->where('device_uid', $deviceUid)->orWhereNull('device_uid');
                });
            } else {
                $q->whereNull('device_uid');
            }
        }
        $ids = [];
        // A fixed first page can contain only other devices' printers. The
        // kitchen job behind that backlog would then never be claimable by its
        // agent, even though it is pending. Walk the queue in bounded pages
        // until this device has a batch (or there are no more pending jobs).
        foreach ($q->select($columns)->lazyById(max(40, $limit * 4), 'id') as $row) {
            if (!$deviceAware) {
                $ids[] = (int) $row->id;
            } else {
                $own = $deviceUid && (string) ($row->device_uid ?? '') === (string) $deviceUid;
                $unstamped = ($row->device_uid ?? null) === null || $row->device_uid === '';
                if ($own) {
                    $ids[] = (int) $row->id;
                } elseif ($unstamped && (!is_array($reportedPrinterNames) || PrinterIdentity::reportedHas($reportedPrinterNames, $row->target_printer))) {
                    $ids[] = (int) $row->id;
                }
            }
            if (count($ids) >= $limit) {
                break;
            }
        }

        return $ids;
    }

    /**
     * Print-job table maintenance — stale-claim requeue + old-row purge.
     * Called from claimPrintJobs, throttled to once per 30s per company.
     */
    private function printJobsHousekeeping($company): void
    {
        // Offline KOT local handoff recovery (Sep 2026): a shop PC that took a
        // kitchen slip during an internet cut but never acknowledged printing
        // it (agent died / local state lost / printer never answered) hands
        // the slip back to the cloud after the handoff window — this agent is
        // online again, so the normal cloud KOT path can print it now.
        \App\Services\KotPrintService::expireLocalHandoffs($company);

        // Task 1166 — stranded stamped-job rescue: a job stamped for a counter
        // whose agent stopped claiming (PC shut down right after enqueue, agent
        // downgraded mid-flight) must NEVER sit pending forever. Rescue ONLY
        // when the assigned device itself has gone OFFLINE (row gone or
        // last_seen past the 2-min online window — an actively polling agent
        // beats last_seen at least every 60s): a busy-but-alive counter working
        // through a print backlog must never have its queued bills released to
        // another counter just because they aged past a timer. For a genuinely
        // dead counter, wait 90s of no claim. Keep receipts at their assigned
        // counter and mark them failed for a deliberate reprint. KOT printers
        // can move only to another device reporting the same physical queue.
        if (self::deviceRoutingReady()) {
            $deviceOfflineBefore = now()->subSeconds(120);
            $stranded = DB::table('pos_print_jobs as j')
                ->leftJoin('pos_agent_devices as d', function ($join) use ($company) {
                    $join->on('d.device_uid', '=', 'j.device_uid')
                        ->where('d.company_id', '=', $company->id);
                })
                ->where('j.company_id', $company->id)
                ->where('j.status', 'pending')
                ->whereNotNull('j.device_uid')
                ->where('j.created_at', '<', now()->subSeconds(90))
                ->where(function ($q) use ($deviceOfflineBefore) {
                    $q->whereNull('d.id')                                  // device row vanished
                        ->orWhereNull('d.last_seen_at')                    // never seen
                        ->orWhere('d.last_seen_at', '<', $deviceOfflineBefore); // offline
                })
                ->get(['j.id', 'j.type', 'j.target_printer', 'j.device_uid']);
            if ($stranded->isNotEmpty()) {
                // Task 1194 — KOT-family jobs are stamped for the counter that
                // OWNS the chosen printer, so blind-unstamping is wrong: an
                // agent whose PC doesn't have that printer would claim the job
                // and fail (and with several such agents it would bounce).
                // Retarget only when another ONLINE counter reports the SAME
                // printer name (LAN/shared printer) — re-stamp to that counter.
                // PRA tickets without a carrier stay queued for the owning
                // counter after a restart, up to the pending expiry horizon.
                $onlineDevices = collect();
                try {
                    $onlineDevices = \App\Models\PosAgentDevice::where('company_id', $company->id)
                        ->where('last_seen_at', '>=', $deviceOfflineBefore)
                        ->get();
                } catch (\Throwable $e) { /* registry hiccup → treat as none online */ }
                foreach ($stranded as $row) {
                    // Task 1285: fbr_kot (FBR store slips) joins the KOT family —
                    // same printer-owning-counter semantics as PRA KOTs.
                    if (in_array($row->type, ['kot', 'kot_void', 'fbr_kot'], true)) {
                        $carrier = $onlineDevices->first(function ($d) use ($row) {
                            return $d->device_uid !== $row->device_uid
                                && PrinterIdentity::reportedHas($d->printers ?? [], $row->target_printer);
                        });
                        $pendingRoute = DB::table('pos_print_jobs')->where('id', $row->id)
                            ->where('company_id', $company->id)->where('status', 'pending')
                            ->where('device_uid', $row->device_uid);
                        if ($carrier) {
                            $pendingRoute->update(['device_uid' => $carrier->device_uid, 'updated_at' => now()]);
                        } elseif ($row->type === 'fbr_kot') {
                            $pendingRoute->update([
                                'status' => 'failed',
                                'error' => 'Counter owning printer "' . $row->target_printer . '" is offline and no other online counter reports this printer.',
                                'updated_at' => now(),
                            ]);
                        }
                        continue;
                    }
                    // A test slip PRINTS THE QUEUE IT WAS SENT TO — moving one
                    // to another printer would hand the shop a slip that lies
                    // about which queue produced the paper, which is the exact
                    // confusion the test print exists to end. Stranded test =
                    // failed; the shop presses Test again on a live counter.
                    if ($row->type === 'test') {
                        DB::table('pos_print_jobs')->where('id', $row->id)->update([
                            'status' => 'failed',
                            'error' => 'Counter went offline before the test slip printed — run Test Print again from the counter that is switched on.',
                            'updated_at' => now(),
                        ]);
                        continue;
                    }
                    // A counter-specific receipt cannot safely migrate to the
                    // company default: that may be a different physical till.
                    // Surface the failed job for deliberate reprint instead.
                    if (in_array($row->type, ['bill', 'proof', 'fbr_bill'], true)) {
                        DB::table('pos_print_jobs')->where('id', $row->id)->update([
                            'status' => 'failed',
                            'error' => 'Assigned counter went offline before receipt printing. Check the original counter and reprint deliberately.',
                            'updated_at' => now(),
                        ]);
                        continue;
                    }
                    DB::table('pos_print_jobs')->where('id', $row->id)
                        ->update(['device_uid' => null, 'updated_at' => now()]);
                }
                Log::info('PRINT_ROUTING stranded stamped jobs rescued to company scope', [
                    'company_id' => $company->id, 'count' => $stranded->count(),
                ]);
            }
        }

        // Stale claims: a job stuck 'printing' >2 min means the agent never
        // reported the outcome. Job states are: pending = not started,
        // printing = claimed/outcome unknown, done = confirmed, failed.
        //
        // Duplicate-print guard (Sep 2026): whether paper came out cannot be
        // known once the agent has FETCHED the job content — the print may
        // have succeeded and only the result POST was lost (PC rebooted,
        // network blip). Such a job must NEVER be requeued automatically: it
        // is parked as failed with a distinct code so the shop checks the
        // tray and reprints deliberately (the failed strip on Printer
        // Settings shows it; a fresh press on the bill enqueues a new job).
        // A claim whose content was never fetched cannot have printed, so
        // the safe retry below still applies to it.
        $staleBefore = now()->subMinutes(2);
        $fetchTracked = self::contentFetchTrackingReady();
        if ($fetchTracked) {
            DB::table('pos_print_jobs')
                ->where('company_id', $company->id)
                ->where('status', 'printing')
                ->where('updated_at', '<', $staleBefore)
                ->whereNotNull('content_fetched_at')
                ->update([
                    'status' => 'failed',
                    'claim_token' => null,
                    'error' => self::UNCONFIRMED_AFTER_FETCH_ERROR,
                    'updated_at' => now(),
                ]);
        }
        // Retry up to 3 attempts (agent died BEFORE rendering), then park as failed.
        DB::table('pos_print_jobs')
            ->where('company_id', $company->id)
            ->where('status', 'printing')
            ->where('updated_at', '<', $staleBefore)
            ->where('attempts', '<', 3)
            ->when($fetchTracked, fn ($q) => $q->whereNull('content_fetched_at'))
            ->update(['status' => 'pending', 'claim_token' => null, 'updated_at' => now()]);
        DB::table('pos_print_jobs')
            ->where('company_id', $company->id)
            ->where('status', 'printing')
            ->where('updated_at', '<', $staleBefore)
            ->where('attempts', '>=', 3)
            ->update(['status' => 'failed', 'claim_token' => null, 'error' => 'Print attempt timed out repeatedly (agent lost the job mid-print).', 'updated_at' => now()]);

        // Expired unclaimed jobs: a PRA KOT or an unstamped pending job nobody claimed for
        // `print.pending_expiry_hours` (default 24h — e.g. every agent was
        // switched off) must not surprise-print a day-old bill when a counter
        // comes back. Park as failed (evidence retained). Other stamped jobs
        // continue to use stranded rescue. 0/negative disables the horizon.
        $expiryHours = (int) config('print.pending_expiry_hours', 24);
        if ($expiryHours > 0) {
            DB::table('pos_print_jobs')
                ->where('company_id', $company->id)
                ->where('status', 'pending')
                ->when(self::deviceRoutingReady(), fn ($q) => $q->where(fn ($route) =>
                    $route->whereNull('device_uid')->orWhereIn('type', ['kot', 'kot_void'])))
                ->where('created_at', '<', now()->subHours($expiryHours))
                ->update([
                    'status' => 'failed',
                    'claim_token' => null,
                    'error' => self::EXPIRED_UNCLAIMED_ERROR,
                    'updated_at' => now(),
                ]);
        }

        // Housekeeping: finished jobs older than 7 days are useless — prune so
        // the table never grows unbounded (failed jobs stay visible on the
        // Printer Settings page until they age out too).
        // Delete in small LIMIT batches and swallow deadlocks (SQLSTATE 40001):
        // this purge races with the agent's own claim/update queries on the same
        // table, and a lost round is harmless — the next poll retries. Logging
        // it as ERROR just drowned production logs with noise.
        try {
            do {
                $deleted = DB::table('pos_print_jobs')
                    ->where('company_id', $company->id)
                    ->whereIn('status', ['done', 'failed', \App\Services\KotPrintService::LOCAL_EXPIRED_STATUS])
                    ->where('updated_at', '<', now()->subDays(7))
                    ->limit(100)
                    ->delete();
            } while ($deleted === 100);
        } catch (\Illuminate\Database\QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '40001' || str_contains($e->getMessage(), 'Deadlock')) {
                \Log::warning('pos_print_jobs purge skipped this round (deadlock with agent queries)', [
                    'company_id' => $company->id,
                ]);
            } else {
                throw $e;
            }
        }
    }

    /**
     * Render a claimed job's printable HTML for the agent's hidden window.
     * Reuses the exact same blade templates as the popup flow. Never accepts
     * arbitrary URLs — only job-id lookups scoped to the agent key's company.
     */
    private function noPrintDocument($job, string $reason)
    {
        if (Schema::hasColumn('pos_print_jobs', 'no_document_reason')) {
            DB::table('pos_print_jobs')->where('company_id', $job->company_id)->where('id', $job->id)
                ->where('status', 'printing')->where('claim_token', $job->claim_token)
                ->update(['no_document_reason' => $reason]);
        }
        \App\Services\PrintJobEvidence::record($job->company_id, 'no_document', $job->id, $job->attempts,
            ['reason' => $reason, 'type' => $job->type, 'target_printer' => $job->target_printer]);
        return response('', 204)->header('X-Print-No-Document-Reason', $reason);
    }

    public function printJobContent(Request $request, $id)
    {
        $company = $request->attributes->get('agent_company');

        $job = \App\Models\PosPrintJob::where('company_id', $company->id)->find($id);
        if (!$job) {
            return response()->json(['error' => 'Job not found'], 404);
        }

        // Bind upgraded agents' content fetch to the active claim. Lock the
        // row while checking and stamping the hand-off: without that lock,
        // housekeeping could requeue between the token check and the stamp.
        // Header-free requests keep the older-agent protocol.
        $claimToken = (string) $request->header('X-Print-Claim-Token', '');
        if ($claimToken !== '') {
            $activeClaim = DB::transaction(function () use ($company, $id, $claimToken) {
                $claimed = \App\Models\PosPrintJob::where('company_id', $company->id)
                    ->lockForUpdate()->find($id);
                if (!$claimed || $claimed->status !== 'printing'
                    || !hash_equals((string) $claimed->claim_token, $claimToken)) {
                    return false;
                }
                if (self::contentFetchTrackingReady() && !$claimed->content_fetched_at) {
                    $claimed->update(['content_fetched_at' => now()]);
                }
                return true;
            });
            if (!$activeClaim) {
                return response()->json(['error' => 'Stale print claim'], 409);
            }
        }

        // Duplicate-print guard: from this point the agent may put paper out,
        // so record the hand-off BEFORE rendering (a render that then 404s or
        // 204s is still safer treated as "may have printed" than requeued).
        // Stamped once, only for a live claim — housekeeping keys on it.
        if ($claimToken === '' && $job->status === 'printing' && self::contentFetchTrackingReady()) {
            try {
                DB::table('pos_print_jobs')
                    ->where('id', $job->id)
                    ->whereNull('content_fetched_at')
                    ->update(['content_fetched_at' => now(), 'updated_at' => now()]);
            } catch (\Throwable $e) {
                // Marker is a safety net — never block the slip on it.
            }
        }

        // Views + nested render logic may read the container binding.
        \App\Services\PrintJobEvidence::record($company->id, 'content_requested', $job->id, $job->attempts,
            ['device_uid' => $this->requestDeviceUid($request), 'agent_version' => $request->input('version')]);
        app()->instance('currentCompanyId', $company->id);

        // Test slip: prints the QUEUE'S OWN NAME. A shop whose Windows carries
        // several queues for one physical printer ("XP-80C" vs "XP-80C (copy 2)")
        // cannot otherwise tell which one is still wired to the device — the
        // dead queue swallows jobs and still reports success.
        if ($job->type === 'test') {
            $this->setPrintLocale(null, $job, $company);
            $requestedBy = null;
            try {
                $requestedBy = $job->created_by ? (\App\Models\User::find($job->created_by)?->name) : null;
            } catch (\Throwable $e) { /* name is decoration — never block the slip */ }
            return response(view('pos.receipts.test-slip', [
                'company' => $company,
                'printerName' => $job->target_printer,
                'printedAt' => now()->format('d/m/Y h:i A'),
                'requestedBy' => $requestedBy,
            ])->render())->header('Content-Type', 'text/html; charset=UTF-8');
        }

        if ($job->type === 'hotel_bill') {
            $stay = \App\Models\HotelStay::where('company_id', $company->id)
                ->with(['room', 'folioEntries'])->find($job->hotel_stay_id);
            if (!$stay) return response()->json(['error' => 'Stay not found'], 404);
            $this->setPrintLocale(null, $job, $company);
            parse_str((string) $job->render_query, $options);
            $paper = in_array($options['paper'] ?? null, ['58mm', '80mm'], true)
                ? $options['paper'] : ($company->receipt_printer_size === '58mm' ? '58mm' : '80mm');
            $summary = app(\App\Services\HotelDeskService::class)->summary($stay, 'cash');
            $totals = app(\App\Services\HotelFolioService::class)->totals($stay);
            return response(view('pos.hotel.statement', [
                'stay' => $stay, 'company' => $company, 'summary' => $summary,
                'totals' => $totals, 'paper' => $paper, 'agentPrint' => true,
            ])->render())->header('Content-Type', 'text/html; charset=UTF-8');
        }

        if ($job->type === 'bill') {
            $transaction = \App\Models\PosTransaction::withoutGlobalScope('hide_archived')
                ->where('company_id', $company->id)
                ->with(['items', 'payments', 'creator', 'terminal', 'rider'])
                ->find($job->transaction_id);
            if (!$transaction) {
                return response()->json(['error' => 'Transaction not found'], 404);
            }
            // Receipt language (Task #61, 31 Jul 2026): agent requests carry no
            // web session, so SetPosLocale never runs here — resolve the locale
            // from the BILL's creator (per-user override), falling back to the
            // print-job presser, then the company default. Reprints by another
            // user must match the language the bill was made in. Owner decision
            // 1 Aug 2026: KOT + proof-bill now follow the language too.
            $this->setPrintLocale($transaction->creator?->language, $job, $company);
            $printerSize = $company->receipt_printer_size ?? '80mm';
            $receiptView = $printerSize === '58mm' ? 'pos.receipts.receipt_58mm' : 'pos.receipts.receipt_80mm';
            return response(view($receiptView, compact('transaction', 'company'))->render())
                ->header('Content-Type', 'text/html; charset=UTF-8');
        }

        // Proof bill (ZFC 28 Jul 2026): pre-bill via silent path — no OS dialog.
        if ($job->type === 'proof') {
            $order = \App\Models\RestaurantOrder::where('company_id', $company->id)
                ->with(['items', 'table', 'creator'])
                ->find($job->restaurant_order_id);
            if (!$order) {
                return response()->json(['error' => 'Order not found'], 404);
            }
            // Owner decision 1 Aug 2026: proof-bill follows chosen language.
            $this->setPrintLocale($order->creator?->language, $job, $company);
            // Task 778: KOT-split rows (qty-aware carry) must merge back into
            // one customer line per dish — same rule as the iframe proof route.
            parse_str((string) $job->render_query, $proofOptions);
            $proofMethod = $proofOptions['payment_method'] ?? null;
            abort_if($proofMethod !== null && !is_string($proofMethod), 422);
            $queuedFee = $proofOptions['proof_fee'] ?? null;
            abort_if($queuedFee !== null && !in_array($queuedFee, ['0', '1'], true), 422);
            $order = \App\Services\RestaurantProofBill::prepare(
                $order, $company, $proofMethod, $queuedFee === null ? null : (float) $queuedFee
            );
            return response(view('pos.restaurant.proof-bill', ['order' => $order, 'company' => $company])->render())
                ->header('Content-Type', 'text/html; charset=UTF-8');
        }

        if ($job->type === 'kot') {
            // Owner decision 1 Aug 2026: KOT follows chosen language. For the
            // order-less path (below) the presser/company default decides.
            $this->setPrintLocale(null, $job, $company);
            // Order-less delivery bills: KOT rendered from the transaction itself.
            if (!$job->restaurant_order_id && $job->transaction_id) {
                $html = \App\Http\Controllers\RestaurantPosController::renderTransactionKot($company->id, (int) $job->transaction_id);
                if ($html === null) {
                    return $this->noPrintDocument($job, 'transaction_has_no_kitchen_lines');
                }
                return response($html)->header('Content-Type', 'text/html; charset=UTF-8');
            }
            $order = \App\Models\RestaurantOrder::where('company_id', $company->id)
                ->with(['items', 'table', 'creator'])
                ->find($job->restaurant_order_id);
            if (!$order) {
                return response()->json(['error' => 'Order not found'], 404);
            }
            // Refine with the order creator's language now that we have it.
            $this->setPrintLocale($order->creator?->language, $job, $company);
            // Delivery Charges (aur koi bhi non-kitchen line) KOT par nahi jati —
            // kitchenTicket route ka hu-ba-hu aaina. Chhant-phatak yahin, delta/
            // batch/full-mode ka hisaab lagne se PEHLE, warna yeh kabhi na
            // chhapne wali row "hamesha unprinted" ban kar full-mode delta ko
            // har baar poora ticket dobara chhapwa deti.
            \App\Support\PosKitchenLines::pruneOrder($order);
            parse_str($job->render_query ?? '', $q);
            $delta = ($q['delta'] ?? null) == '1';
            // KOT Full Mode (ZFC feedback, Jul 2026): mirror of the kitchenTicket
            // route — delta request + new rows => print the WHOLE order (new rows
            // flagged NEW); delta with nothing new stays empty => 204 (no blank,
            // no duplicate). Explicit full prints unchanged.
            $waiterSnapshot = ($q['waiter_snapshot'] ?? null) === '1';
            $fullMode = !$waiterSnapshot && (bool) ($company->pos_kot_full_mode ?? false);
            // Delta snapshot (Pizza Master edit-path bug, Aug 2026): delta jobs
            // now BAKE their unprinted row ids at enqueue (printed_item_ids).
            // Without it, the FIRST job's result-time stamping emptied every
            // LATER overlapping delta job in the same kitchen-send — the counter
            // KOT copy rendered after the kitchen ticket printed found zero
            // whereNull rows → 204 → no slip at the counter. Baked ids keep all
            // copies of one send identical; legacy/blank jobs fall back to the
            // old whereNull resolution.
            $baked = (($delta || $waiterSnapshot) && is_array($job->printed_item_ids) && count($job->printed_item_ids))
                ? array_map('intval', $job->printed_item_ids)
                : null;
            // Offline KOT local handoff (Sep 2026): lines the shop PC has
            // CONFIRMED printing are never ours, even when they were baked
            // into this job before the ack arrived (recovery job of an expired
            // handoff, safety-net fired in the gap). Durable ownership read at
            // render time = the claim fence the ack's pending-only void cannot
            // provide. An emptied baked set stays [] (→ 204), it must NOT fall
            // back to the whereNull resolution.
            if ($baked !== null) {
                $shopPcPrinted = \App\Services\KotPrintService::shopPcPrintedLineIds($company, $order);
                if ($shopPcPrinted) $baked = array_values(array_diff($baked, $shopPcPrinted));
            }
            $unprinted = $baked !== null
                ? $order->items->whereIn('id', $baked)->values()
                : $order->items->whereNull('kot_printed_at');
            // Task 753 MISSED-DELTA RECOVERY: render_query batch=last — mirror
            // of the kitchenTicket route. LAST printed batch's rows (+ any rows
            // still unprinted) as one clean delta-style ticket. Result-time
            // stamping below stays whereNull-guarded, so already-printed rows
            // are never renumbered; only genuinely-unprinted rows get stamped.
            $batchLast = ($q['batch'] ?? null) === 'last';
            if ($batchLast) {
                $delta = true;
                $maxBatch = (int) $order->items->max('kot_batch_no');
                $ticketItems = $order->items
                    ->filter(fn ($i) => $i->kot_printed_at === null || ($maxBatch > 0 && (int) $i->kot_batch_no === $maxBatch))
                    ->values();
                if ($ticketItems->isEmpty()) {
                    $ticketItems = $order->items;
                }
                $newItemIds = collect();
            } elseif ($delta && $fullMode && $unprinted->isNotEmpty()) {
                $ticketItems = $order->items;
                $newItemIds = $unprinted->pluck('id');
            } else {
                $ticketItems = ($delta || $waiterSnapshot) ? $unprinted->values() : $order->items;
                $newItemIds = $fullMode ? $unprinted->pluck('id') : collect();
            }

            // A job may already have been claimed before this local hold arrived.
            // Explicit operator batch reprints remain available after tray inspection.
            if (!$batchLast && ($blocked = \App\Services\KotPrintService::uncertainLocalLineIds($company, $order))) {
                $ticketItems = $ticketItems->whereNotIn('id', $blocked)->values();
                $newItemIds = $newItemIds->diff($blocked)->values();
            }

            // Counter/Station routing (Jul 2026): render_query may pin this job to
            // one station (station=ID, 0 = main Kitchen). Same shared resolver as
            // the kitchenTicket route — grouping/filtering never diverges.
            $prep = \App\Models\PosStation::prepareTicket($company->id, $ticketItems, $q['station'] ?? null);
            $ticketItems = $prep['items'];
            $grouped = $prep['grouped'];
            $stationLabel = $prep['stationLabel'];

            // Nothing left to print (another job already covered these items, or
            // this station has no rows) — 204 tells the agent to mark the job
            // done WITHOUT printing a blank.
            if ($ticketItems->isEmpty()) {
                return $this->noPrintDocument($job, $order->items->isEmpty() ? 'order_has_no_kitchen_lines'
                    : ($unprinted->isEmpty() && $delta ? 'delta_has_no_eligible_lines' : 'station_has_no_eligible_lines'));
            }

            $kotBatchNo = $ticketItems->max('kot_batch_no');
            // Full-update ticket carries UNPRINTED rows that will be stamped with
            // the NEXT batch at result time — show that number (matches the
            // browser path, which stamps at render).
            if ($ticketItems->whereNull('kot_printed_at')->isNotEmpty()) {
                $kotBatchNo = ((int) $order->items->max('kot_batch_no')) + 1;
            }

            // DON'T stamp kot_printed_at here — the physical print can still
            // fail after render (printer off, driver error). We record which
            // items this ticket carries and stamp them only when the agent
            // reports success in printJobResult. A failed job re-renders the
            // SAME items (still NULL), so retries print identical content.
            $job->update(['printed_item_ids' => $ticketItems->pluck('id')->values()->all()]);

            return response(view('pos.restaurant.kitchen-ticket', compact('order', 'company', 'ticketItems', 'delta', 'kotBatchNo', 'grouped', 'stationLabel', 'newItemIds', 'waiterSnapshot'))->render())
                ->header('Content-Type', 'text/html; charset=UTF-8');
        }

        // Task 794 — VOID / CANCEL slip: dishes removed from a running order
        // after their KOT fired. Void items ride in render_query as JSON
        // (kot_void jobs never carry a station query — the split already
        // happened at enqueue, one job per station). Same kitchen-ticket view
        // in void mode as the iframe route (RestaurantPosController::voidTicket).
        if ($job->type === 'kot_void') {
            $order = \App\Models\RestaurantOrder::where('company_id', $company->id)
                ->with(['table', 'creator'])
                ->find($job->restaurant_order_id);
            if (!$order) {
                return $this->noPrintDocument($job, 'void_order_missing');
            }
            $this->setPrintLocale($order->creator?->language, $job, $company);
            $voidItems = collect();
            if ($job->render_query) {
                $decoded = json_decode($job->render_query, true);
                if (is_array($decoded)) {
                    $voidItems = collect($decoded);
                }
            }
            if ($voidItems->isEmpty()) {
                return $this->noPrintDocument($job, 'void_payload_empty');
            }
            return response(view('pos.restaurant.kitchen-ticket', [
                'order'        => $order,
                'company'      => $company,
                'void'         => true,
                'voidItems'    => $voidItems,
                'ticketItems'  => collect(),
                'grouped'      => collect(),
                'stationLabel' => null,
                'delta'        => false,
                'kotBatchNo'   => null,
                'newItemIds'   => collect(),
            ])->render())->header('Content-Type', 'text/html; charset=UTF-8');
        }

        // ═══ Task 1263 — FBR POS silent printing (same agent, fiscal_device shops) ═══
        // FBR bill receipt: ONE template handles both paper widths (branches on
        // company print_paper_size internally). No fbrPlanGate here — the agent
        // route carries no web session; the job was already gated at enqueue.
        if ($job->type === 'fbr_bill') {
            $transaction = \App\Models\FbrPosTransaction::where('company_id', $company->id)
                ->with(['items', 'creator'])
                ->find($job->transaction_id);
            if (!$transaction) {
                return response()->json(['error' => 'Transaction not found'], 404);
            }
            $this->setPrintLocale($transaction->creator?->language, $job, $company);
            // 💊 Pharmacy Mode (Task 1558): the silently-printed copy must carry
            // the same batch/expiry line the on-screen receipt shows.
            $pharmacyPrintBatch = \App\Services\PharmacyBatchService::trackingEnabled($company);
            return response(view('fbr-pos.receipt', compact('transaction', 'company', 'pharmacyPrintBatch'))->render())
                ->header('Content-Type', 'text/html; charset=UTF-8');
        }

        // FBR KOT: restaurant_order_id carries an FbrPosHeldSale id (pre-pay
        // Send-to-Kitchen ticket — FBR holds are JSON carts, no RestaurantOrder
        // rows); transaction_id = post-pay reprint. Mirrors kotTicket/kotReprint.
        if ($job->type === 'fbr_kot') {
            // Task 1403: the Store Slip switch is re-asked at RENDER time, not
            // trusted from queue time. The agent carries no session, so the
            // controller's auth-based gate would pass here — a slip queued a
            // second before the owner switched the feature off (or before a
            // downgrade) must still not print. 204 = nothing to print, the
            // agent marks the job done instead of retrying forever.
            if (!\App\Services\PosFeatureService::fbrStoreSlipOn($company)) {
                return $this->noPrintDocument($job, 'store_slip_disabled');
            }
            $notesOn = \App\Services\PosFeatureService::fbrStoreNotesOn($company);
            $this->setPrintLocale(null, $job, $company);
            if ($job->restaurant_order_id) {
                $held = \App\Models\FbrPosHeldSale::where('company_id', $company->id)
                    ->find($job->restaurant_order_id);
                if (!$held) {
                    return $this->noPrintDocument($job, 'held_sale_missing');
                }
                $cartData  = $held->cart_data ?? [];
                $items     = is_array($cartData['items'] ?? null) ? $cartData['items'] : [];
                if (!$notesOn) {
                    $items = array_map(function ($it) {
                        if (is_array($it)) { unset($it['special_notes']); }
                        return $it;
                    }, $items);
                }
                $tokenNo   = isset($held->token_no)   ? (int)  $held->token_no   : (isset($cartData['token_no'])   ? (int)  $cartData['token_no']   : null);
                $orderCode = isset($held->order_code) ? (string) $held->order_code : (isset($cartData['order_code']) ? (string) $cartData['order_code'] : null);
                $customerName = $held->customer_name ?? ($cartData['customer_name'] ?? null);
                $kitchenNotes = $cartData['kitchen_notes'] ?? null;
                $now = now();
                $autoPrint = false; // agent prints natively — no window.print() script needed
                return response(view('fbr-pos.kitchen-ticket', compact(
                    'company', 'held', 'items', 'tokenNo', 'orderCode',
                    'customerName', 'kitchenNotes', 'now', 'autoPrint'
                ))->render())->header('Content-Type', 'text/html; charset=UTF-8');
            }
            $transaction = \App\Models\FbrPosTransaction::where('company_id', $company->id)
                ->with(['items', 'creator'])
                ->find($job->transaction_id);
            if (!$transaction) {
                return response()->json(['error' => 'Transaction not found'], 404);
            }
            $this->setPrintLocale($transaction->creator?->language, $job, $company);
            $tokenNo   = \Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', 'token_no')
                ? ($transaction->token_no ? (int) $transaction->token_no : null)
                : null;
            $orderCode = \Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', 'order_code')
                ? ($transaction->order_code ?: null)
                : null;
            // Task 1403: the note used to be hardcoded null here, so a silently
            // reprinted slip lost every note the cashier typed (including a deal
            // note, which store() parks on the combo's first component row).
            $hasNotes = $notesOn
                && \Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transaction_items', 'special_notes');
            $items = $transaction->items->map(function ($it) use ($hasNotes) {
                return [
                    'item_name'     => $it->item_name,
                    'quantity'      => (float) $it->quantity,
                    'special_notes' => $hasNotes ? ($it->special_notes ?: null) : null,
                ];
            })->all();
            $customerName = $transaction->customer_name;
            $kitchenNotes = null;
            $now = $transaction->created_at ?? now();
            $held = null; // not a held sale — template branches on this
            $autoPrint = false;
            return response(view('fbr-pos.kitchen-ticket', compact(
                'company', 'held', 'items', 'tokenNo', 'orderCode',
                'customerName', 'kitchenNotes', 'now', 'autoPrint'
            ))->render())->header('Content-Type', 'text/html; charset=UTF-8');
        }

        return response()->json(['error' => 'Unknown job type'], 422);
    }

    /**
     * Silent-print locale (Task #61 + #68): agent requests carry no web session,
     * so SetPosLocale never runs — resolve from the document creator's language,
     * then the print-job presser, then the company default. Never blocks a print.
     */
    private function setPrintLocale(?string $creatorLang, $job, $company): void
    {
        try {
            $presser = $job->created_by ? \App\Models\User::find($job->created_by) : null;
            $lang = $creatorLang
                ?? $presser?->language
                ?? $company->default_language
                ?? \App\Support\PosLocale::DEFAULT;
            app()->setLocale(\App\Support\PosLocale::normalize($lang));
        } catch (\Throwable $e) { /* never block a print over locale */ }
    }

    /**
     * Only failures that prove the OS rejected the queue before spooling are
     * safe to hand to another counter automatically. Everything else is
     * ambiguous: paper may already have come out and retrying would duplicate
     * a bill/KOT.
     */
    private function isDefinitelyBeforeSpoolFailure(string $error): bool
    {
        return (bool) preg_match(
            '/Invalid deviceName(?: provided)?|printer (?:queue )?(?:not found|does not exist)|unknown printer|no such printer/i',
            $error
        );
    }

    /**
     * Pick another ONLINE device that authoritatively reports the exact same
     * queue. This is topology-agnostic: USB, Windows-shared and LAN printers all
     * work, with any number of counters. Exact queue-name matching prevents a
     * job being redirected to an unrelated receipt printer.
     */
    private function safePrintFailoverDevice($company, $job, ?string $failedDeviceUid): ?string
    {
        if (!self::deviceRoutingReady() || !$failedDeviceUid || (int) $job->attempts >= 3) {
            return null;
        }

        try {
            return \App\Models\PosAgentDevice::query()
                ->where('company_id', $company->id)
                ->where('device_uid', '!=', $failedDeviceUid)
                ->where('last_seen_at', '>=', now()->subSeconds(120))
                ->orderByDesc('last_seen_at')
                ->get(['device_uid', 'printers'])
                ->first(function ($device) use ($job) {
                    return PrinterIdentity::reportedHas($device->printers ?? [], $job->target_printer);
                })?->device_uid;
        } catch (\Throwable $e) {
            // Registry trouble must never turn an uncertain result into an
            // automatic reprint. The ordinary failed state remains visible.
            return null;
        }
    }

    /**
     * Agent reports the outcome of a claimed print job.
     */
    public function printJobResult(Request $request, $id)
    {
        $company = $request->attributes->get('agent_company');

        $validated = $request->validate([
            'success' => 'required|boolean',
            'error' => 'nullable|string|max:2000',
            'outcome' => 'nullable|in:no_document,spool_accepted,pre_spool_failed,output_unknown',
            'stage' => 'nullable|in:content_fetch,content_received,print_call,result_report',
            'content_ms' => 'nullable|integer|min:0|max:300000',
            'content_attempts' => 'nullable|integer|min:1|max:2',
            'print_ms' => 'nullable|integer|min:0|max:300000',
        ]);

        // Task 1166: result reports also carry the device identity (throttled
        // last-seen beat — keeps the counter visibly online while printing).
        $this->syncAgentDevice($company, $request);

        return DB::transaction(function () use ($company, $id, $validated, $request) {
            $job = \App\Models\PosPrintJob::where('company_id', $company->id)->lockForUpdate()->find($id);
            if (!$job) {
                return response()->json(['error' => 'Job not found'], 404);
            }
            // A delayed callback must not revive a parked job or overwrite a
            // pre-spool failover that another counter is about to claim.
            if ($job->status !== 'printing') {
                return response()->json(['ok' => true, 'ignored_stale_result' => true]);
            }
            // A fresh claim may already be printing when an older result
            // arrives. Bind upgraded agents to their exact claim.
            $claimToken = (string) $request->header('X-Print-Claim-Token', '');
            if ($claimToken !== '' && !hash_equals((string) $job->claim_token, $claimToken)) {
                return response()->json(['ok' => true, 'ignored_stale_result' => true]);
            }

            $error = $validated['error'] ?? 'Print failed';
            $outcome = $validated['success']
                ? ($job->no_document_reason || ($validated['outcome'] ?? '') === 'no_document' ? 'no_document' : (($validated['outcome'] ?? '') === 'spool_accepted' ? 'spool_accepted' : 'agent_acknowledged'))
                : (($validated['outcome'] ?? '') === 'pre_spool_failed' ? 'pre_spool_failed' : 'output_unknown');
            \App\Services\PrintJobEvidence::record($company->id, 'result_received', $job->id, $job->attempts,
                ['device_uid' => $this->requestDeviceUid($request), 'outcome' => $outcome,
                    'stage' => $validated['stage'] ?? null, 'content_ms' => $validated['content_ms'] ?? null,
                    'content_attempts' => $validated['content_attempts'] ?? null,
                    'print_ms' => $validated['print_ms'] ?? null]);
            $failoverDevice = !$validated['success'] && $this->isDefinitelyBeforeSpoolFailure($error)
                ? $this->safePrintFailoverDevice($company, $job, $this->requestDeviceUid($request))
                : null;

            if ($failoverDevice) {
                $retry = [
                    'status' => 'pending',
                    'device_uid' => $failoverDevice,
                    'error' => 'safe_failover_scheduled: ' . $error,
                    'claim_token' => null,
                ];
                // The previous content fetch is safe to clear only because this
                // classified failure proves the OS never accepted the print.
                if (self::contentFetchTrackingReady()) {
                    $retry['content_fetched_at'] = null;
                }
                $job->update($retry);

                Log::info('PRINT_ROUTING safe pre-spool failover scheduled', [
                    'company_id' => $company->id,
                    'job_id' => $job->id,
                    'type' => $job->type,
                    'target_printer' => $job->target_printer,
                    'failed_device_uid' => $this->requestDeviceUid($request),
                    'failover_device_uid' => $failoverDevice,
                    'attempts' => $job->attempts,
                ]);

                return response()->json([
                    'ok' => true,
                    'retry_scheduled' => true,
                    'device_uid' => $failoverDevice,
                ]);
            }

            $resultFields = [
                'status' => $validated['success'] ? 'done' : 'failed',
                'error' => $validated['success'] ? null : $error,
                'claim_token' => null,
            ];
            if (Schema::hasColumn('pos_print_jobs', 'result_outcome')) {
                $resultFields += ['result_outcome' => $outcome, 'result_received_at' => now()];
            }
            $job->update($resultFields);

            // KOT actually reached paper — NOW stamp the rendered items so delta
            // tickets stay correct. Failed prints leave items NULL, so the KDS
            // delta cycle (or a retry) naturally re-prints them. Stamp kot_batch_no
            // in the SAME update (was missing — agent-printed rows showed batch NULL
            // and reprint/"KOT #" headers lost their numbering).
            if ($validated['success'] && $outcome !== 'no_document' && $job->type === 'kot' && !empty($job->printed_item_ids)) {
                $nextBatch = ((int) \App\Models\RestaurantOrderItem::where('order_id', $job->restaurant_order_id)->max('kot_batch_no')) + 1;
                \App\Models\RestaurantOrderItem::whereIn('id', $job->printed_item_ids)
                    ->where('order_id', $job->restaurant_order_id)
                    ->whereNull('kot_printed_at')
                    ->update(['kot_printed_at' => now(), 'kot_batch_no' => $nextBatch]);
            }

            return response()->json(['ok' => true]);
        });
    }

    /**
     * POST /api/agent/caller-events — LAN Mode ring replay.
     *
     * Internet down: the Caller ID phone posts its rings to the agent's LAN
     * server, which shows them on the counter PC. This endpoint is where those
     * rings land once the line is back, purely for HISTORY — the bell list,
     * customer matching and call-back marks.
     *
     * Two rules make it safe to call repeatedly:
     *  1. offline_uuid is the ring's identity, so a retried batch stores nothing
     *     new (the agent only clears its buffer once we acknowledge).
     *  2. A replayed ring is stamped with the time it ACTUALLY rang, not now.
     *     The sale-screen poll only surfaces rings from the last two minutes, so
     *     a reconnect can never make an hour-old call pop up on the counter.
     */
    public function callerEvents(Request $request)
    {
        $company = $request->attributes->get('agent_company');

        $validated = $request->validate([
            'events' => 'required|array|max:200',
            'events.*.uuid' => 'required|string|max:64',
            'events.*.number' => 'nullable|string|max:40',
            'events.*.phone' => 'nullable|string|max:40',
            'events.*.name' => 'nullable|string|max:120',
            'events.*.source' => 'nullable|string|in:sim,whatsapp',
            'events.*.at' => 'nullable|numeric',
        ]);

        // The agent must always learn which uuids it may drop, otherwise its
        // buffer grows forever on a shop whose Caller ID is switched off.
        $accepted = collect($validated['events'])->pluck('uuid')
            ->filter()->map(fn ($u) => (string) $u)->unique()->values()->all();

        $ready = \Illuminate\Support\Facades\Schema::hasTable('pos_caller_events')
            && \Illuminate\Support\Facades\Schema::hasColumn('pos_caller_events', 'offline_uuid');
        if (!$ready || !\App\Services\PosFeatureService::callerIdLive($company)) {
            return response()->json([
                'ok' => true,
                'accepted' => $accepted,
                'stored' => 0,
                'reason' => $ready ? 'disabled' : 'unsupported',
            ]);
        }

        $hasCleared = \Illuminate\Support\Facades\Schema::hasColumn('pos_caller_events', 'cleared_at');
        $stored = 0;

        foreach ($validated['events'] as $event) {
            $uuid = trim((string) ($event['uuid'] ?? ''));
            if ($uuid === '') {
                continue;
            }

            $phone = \App\Services\PkPhone::normalize($event['phone'] ?? $event['number'] ?? null);
            $name = trim((string) ($event['name'] ?? ''));
            $name = $name !== '' ? mb_substr($name, 0, 120) : null;
            if (!$phone && !$name) {
                continue; // nothing to show a cashier
            }

            // Ring time: epoch ms from the phone → app TZ (the rider-app 5h
            // trap). A wrong device clock must not post-date the row, and a
            // week-old ring is history nobody needs.
            $ringAt = now();
            if (!empty($event['at'])) {
                try {
                    $candidate = \Carbon\Carbon::createFromTimestampMs((float) $event['at'])
                        ->setTimezone(config('app.timezone'));
                    if ($candidate->lt(now()) && $candidate->gt(now()->subDays(7))) {
                        $ringAt = $candidate;
                    }
                } catch (\Throwable $e) {
                    // keep now()
                }
            }

            // Same ring, second delivery: the unique index would refuse it, but
            // checking first keeps the response clean for the agent.
            $exists = DB::table('pos_caller_events')
                ->where('company_id', $company->id)
                ->where('offline_uuid', $uuid)
                ->exists();
            if ($exists) {
                continue;
            }

            // The phone may have reached BOTH lanes during a flaky patch —
            // collapse a cloud ring and its LAN twin the same way repeated
            // rings collapse at ingest.
            $twin = DB::table('pos_caller_events')
                ->where('company_id', $company->id)
                ->whereBetween('ring_at', [$ringAt->copy()->subSeconds(20), $ringAt->copy()->addSeconds(20)])
                ->when($phone, fn ($q) => $q->where('phone', $phone))
                ->when(!$phone, fn ($q) => $q->whereNull('phone')->where('caller_name', $name))
                ->exists();
            if ($twin) {
                continue;
            }

            try {
                DB::table('pos_caller_events')->insert(array_merge([
                    'company_id' => $company->id,
                    'offline_uuid' => $uuid,
                    'phone' => $phone,
                    'caller_name' => $name,
                    'source' => ($event['source'] ?? 'sim') === 'whatsapp' ? 'whatsapp' : 'sim',
                    'ring_at' => $ringAt,
                    // Deliberately the ring time, NOT now(): keeps old calls out
                    // of the fresh-popup window on the counter.
                    'created_at' => $ringAt,
                ], $hasCleared ? ['cleared_at' => null] : []));
                $stored++;
            } catch (\Throwable $e) {
                // Unique index race with a parallel batch = already stored.
                Log::debug('caller replay skipped: ' . $e->getMessage());
            }
        }

        return response()->json(['ok' => true, 'accepted' => $accepted, 'stored' => $stored]);
    }
}
