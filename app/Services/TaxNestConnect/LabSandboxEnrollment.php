<?php

namespace App\Services\TaxNestConnect;

use App\Models\Company;
use App\Models\User;
use App\Services\BranchContextService;
use App\Services\ConsultantService;
use App\Services\HealthAccessService;
use App\Services\LabImsOnboarding;
use App\Support\HealthPanel;
use App\Services\ReviewedDeviceProof;
use Ramsey\Uuid\Uuid;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Internal first-run setup boundary. This limited credential exclusively proves
 * a reporting-OFF heartbeat; it is never a native Agent or vendor API key.
 */
final class LabSandboxEnrollment
{
    private const TABLE = 'connect_lab_pairings';

    public function reviewedDevice(): array
    {
        return $this->withOwnerScope(function (User $owner, Company $company, int $branch): array {
            $device = $this->requireReviewedDevice($company, $branch, null, 409);
            if (app()->environment('staging')) {
                // The consumed setup key leaves only a scoped completion marker, never a reusable credential.
                $pairing = $this->scopedDevice($company, $branch, $device['id'])->where('owner_id', $owner->id)
                    ->whereNull('revoked_at')->whereNull('credential_expires_at')->whereNotNull('first_seen_at')
                    ->where('credential_hash', $this->completionMarker((int) $owner->id, $device['id']))->first(['first_seen_at']);
                $device['setup_seen_at'] = $pairing ? gmdate('Y-m-d H:i:s', (int) $pairing->first_seen_at).' UTC' : null;
            }

            return $device;
        });
    }

    public function begin(string $deviceUid): string
    {
        $deviceUid = $this->device($deviceUid);

        return $this->withOwnerScope(function (User $owner, Company $company, int $branch) use ($deviceUid): string {
            $this->requireReviewedDevice($company, $branch, $deviceUid, 409);
            $scope = ['company_id' => $company->id, 'branch_id' => $branch, 'device_uid' => $deviceUid];
            $query = DB::table(self::TABLE)->where($scope);
            $existing = (clone $query)->lockForUpdate()->first();
            $now = now()->timestamp;
            abort_if($existing?->credential_hash && ! $existing->revoked_at
                && $existing->credential_expires_at > $now, 409, 'Revoke the current setup credential before starting again.');

            $nonce = bin2hex(random_bytes(32));
            $values = [
                'owner_id' => $owner->id,
                'session_hash' => hash('sha256', session()->getId()),
                'challenge_hash' => LabSetupStaging::proofHash($nonce),
                'challenge_expires_at' => $now + 300,
                'credential_hash' => null,
                'credential_expires_at' => null,
                'first_seen_at' => null,
                'last_seen_at' => null,
                'revoked_at' => null,
                'updated_at' => now(),
            ];
            if ($existing) {
                $query->update($values);
            } else {
                DB::table(self::TABLE)->insert($scope + $values + ['created_at' => now()]);
            }

            return $nonce;
        });
    }

    public function confirm(string $deviceUid, string $nonce): string
    {
        $deviceUid = $this->device($deviceUid);
        abort_unless(preg_match('/\A[a-f0-9]{64}\z/', $nonce), 409);

        return $this->withOwnerScope(function (User $owner, Company $company, int $branch) use ($deviceUid, $nonce): string {
            $this->requireReviewedDevice($company, $branch, $deviceUid, 409);
            $query = $this->scopedDevice($company, $branch, $deviceUid);
            $setup = (clone $query)->lockForUpdate()->first();
            $now = now()->timestamp;
            abort_unless($setup?->challenge_hash && $setup->challenge_expires_at > $now
                && (int) $setup->owner_id === (int) $owner->id
                && hash_equals($setup->session_hash ?? '', hash('sha256', session()->getId()))
                && hash_equals($setup->challenge_hash, LabSetupStaging::proofHash($nonce)), 409);

            $credential = 'tn_lab_setup_'.bin2hex(random_bytes(32));
            $query->update([
                'challenge_hash' => null, 'challenge_expires_at' => null, 'session_hash' => null,
                'credential_hash' => LabSetupStaging::proofHash($credential), 'credential_expires_at' => $now + (app()->environment('staging') ? 300 : 3600),
                'updated_at' => now(),
            ]);

            return $credential;
        });
    }

    public function revoke(string $deviceUid): void
    {
        $deviceUid = $this->device($deviceUid);
        $this->withOwnerScope(function (User $owner, Company $company, int $branch) use ($deviceUid): void {
            $this->scopedDevice($company, $branch, $deviceUid)->whereNull('revoked_at')->update([
                'revoked_at' => now()->timestamp, 'credential_hash' => null,
                'challenge_hash' => null, 'session_hash' => null, 'updated_at' => now(),
            ]);
        });
    }

    public function heartbeat(string $deviceUid, string $credential): array
    {
        $this->enabled();
        $deviceUid = $this->device($deviceUid, 401);
        abort_unless(preg_match('/\Atn_lab_setup_[a-f0-9]{64}\z/', $credential), 401);
        $hash = LabSetupStaging::proofHash($credential);
        $initial = DB::table(self::TABLE)->where('credential_hash', $hash)->first();
        abort_unless($initial, 401);

        return DB::transaction(function () use ($hash, $initial, $deviceUid): array {
            $company = Company::query()->whereKey($initial->company_id)->lockForUpdate()->first();
            $branch = (int) $initial->branch_id;
            $this->requireOff($company, $branch, 401);
            $this->requireReviewedDevice($company, $branch, $deviceUid, 401);
            $owner = User::query()->whereKey($initial->owner_id)->lockForUpdate()->first();
            abort_unless($this->ownerOf($owner, $company), 401);

            $query = $this->scopedDevice($company, $branch, $deviceUid);
            $setup = (clone $query)->where('id', $initial->id)->lockForUpdate()->first();
            $now = now()->timestamp;
            abort_unless($setup?->credential_hash && $setup->revoked_at === null
                && $setup->credential_expires_at > $now && (int) $setup->owner_id === (int) $owner->id
                && hash_equals($setup->credential_hash, $hash), 401);
            $consumed = app()->environment('staging')
                ? ['credential_hash' => $this->completionMarker((int) $owner->id, $deviceUid), 'credential_expires_at' => null]
                : [];
            $query->update($consumed + ['first_seen_at' => $setup->first_seen_at ?? $now, 'last_seen_at' => $now, 'updated_at' => now()]);

            return ['environment' => 'sandbox', 'status' => 'setup_seen', 'fiscal_dispatch' => 'off'];
        }, 3);
    }

    private function completionMarker(int $ownerId, string $deviceUid): string
    {
        return LabSetupStaging::proofHash('completed|'.$ownerId.'|'.$deviceUid);
    }

    private function withOwnerScope(Closure $operation): mixed
    {
        $this->enabled();
        abort_if(session()->has('impersonation') || session()->has(ConsultantService::SESSION_KEY), 403);
        $actor = Auth::guard(HealthPanel::GUARD)->user();
        abort_unless($actor instanceof User && $actor->company_id, 403);
        // The Health route must already have resolved the active branch; an
        // all-branches view/default must not silently enroll a device.
        $branches = app(BranchContextService::class);
        $branch = session(BranchContextService::SESSION_KEY);
        abort_unless((is_int($branch) || (is_string($branch) && ctype_digit($branch)))
            && (int) $branch > 0 && $branches->canAccess((int) $branch), 403);

        return DB::transaction(function () use ($actor, $branch, $operation): mixed {
            $company = Company::query()->whereKey($actor->company_id)->lockForUpdate()->first();
            $this->requireOff($company, (int) $branch, 403);
            $owner = User::query()->whereKey($actor->id)->lockForUpdate()->first();
            abort_unless($this->ownerOf($owner, $company), 403);

            return $operation($owner, $company, (int) $branch);
        }, 3);
    }

    private function ownerOf(?User $owner, Company $company): bool
    {
        return $owner && $owner->is_active && (int) $owner->company_id === (int) $company->id
            && HealthAccessService::roleFor($owner) === HealthAccessService::ROLE_OWNER;
    }

    private function requireOff(?Company $company, int $branch, int $status): void
    {
        if (app()->environment('staging')) {
            $target = LabSetupStaging::scope();
            abort_unless($target && $target['company_id'] === (int) $company?->id && $target['branch_id'] === $branch, $status);
        }
        abort_unless($company && LabImsOnboarding::eligible($company)
            && $company->status === 'approved' && $company->isActive() && ! $company->fbr_reporting_enabled
            && $company->fbr_pos_environment === 'sandbox', $status);
        abort_unless(DB::table('branches')->where('company_id', $company->id)->where('id', $branch)
            ->where('is_active', true)->lockForUpdate()->first(), $status);
        abort_unless(DB::table('lab_ims_onboarding_requests')->where('company_id', $company->id)
            ->where('branch_id', $branch)->whereNull('authorized_environment')->lockForUpdate()->first(), $status);
    }

    private function requireReviewedDevice(Company $company, int $branch, ?string $setupUid, int $status): array
    {
        // Resolve the independently reviewed native identity on the server. Never create or bind a
        // device from the setup form, and never mistake a hostname or UUID alone for pairing.
        $identity = DB::table('fbr_pos_identities')->where('company_id', $company->id)
            ->where('branch_id', $branch)->where('terminal_id', 0)->lockForUpdate()->first();
        $native = $identity?->device_uid;
        abort_unless($company->agent_enabled && is_string($native) && preg_match('/\Adev-[a-f0-9]{24}\z/', $native), $status);
        $expected = Uuid::uuid5(Uuid::NAMESPACE_URL, 'urn:taxnest:lab-setup:'.$native)->toString();
        $device = DB::table('pos_agent_devices')->where('company_id', $company->id)
            ->where('device_uid', $native)->lockForUpdate()->first();
        $proof = ReviewedDeviceProof::reviewedProof($company->id, $native, $identity->pos_id, 'sandbox');
        abort_unless(($setupUid === null || hash_equals($expected, $setupUid)) && $device?->device_uid === $native
            && $proof && (!app()->environment('staging') || (int) $proof->id === LabSetupStaging::scope()['proof_id']), $status);

        return ['id' => $expected, 'name' => $device->name ?: ($device->hostname ?: $native)];
    }

    public static function available(): bool
    {
        return ((app()->environment('local', 'testing') && in_array(config('app.env'), ['local', 'testing'], true))
                || LabSetupStaging::scope() !== null)
            && config('taxnest-connect.enabled') === true
            && config('taxnest-connect.lab_enrollment', false) === true
            && config('taxnest-connect.lab_ims_pilot') === false
            && ! config('lab-ims.production_enabled');
    }

    private function enabled(): void
    {
        abort_unless(self::available(), 404);
        abort_unless(Schema::hasTable(self::TABLE) && Schema::hasTable('pos_agent_devices')
            && Schema::hasTable('fbr_pos_identities') && Schema::hasTable('reviewed_device_proofs')
            && Schema::hasColumn('lab_ims_onboarding_requests', 'authorized_environment'), 503);
    }

    private function device(string $uid, int $status = 422): string
    {
        abort_unless(strlen($uid) === 36 && Str::isUuid($uid), $status);

        return strtolower($uid);
    }

    private function scopedDevice(Company $company, int $branch, string $deviceUid): Builder
    {
        return DB::table(self::TABLE)->where('company_id', $company->id)
            ->where('branch_id', $branch)->where('device_uid', $deviceUid);
    }
}
