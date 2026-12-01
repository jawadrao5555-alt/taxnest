<?php

namespace App\Services\LabIms;

use App\Models\AdminUser;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

class VendorIntake
{
    public function available(): void
    {
        abort_unless(
            app()->environment(['local', 'testing', 'staging'])
            && config('lab-ims-vendor.synthetic_intake_enabled') === true,
            404
        );
    }

    public function changeGrant(int $companyId, int $branchId, string $action, AdminUser $actor): ?string
    {
        $this->available();

        return DB::transaction(function () use ($companyId, $branchId, $action, $actor) {
            // Serialize first issuance with later operations using the scoped branch.
            $branch = DB::table('branches')->where('company_id', $companyId)->where('id', $branchId)
                ->lockForUpdate()->first();
            abort_unless($branch, 404);
            if ($action !== 'revoke') {
                abort_unless($this->activeScope($companyId, $branchId), 404);
            }
            $grants = DB::table('lab_ims_vendor_grants')->where('company_id', $companyId)->where('branch_id', $branchId);
            $grant = $grants->lockForUpdate()->first();
            $active = $grant && $grant->token_hash !== null;
            abort_if($action === 'issue' ? $active : ! $active, 409, 'Credential state does not permit this action.');
            $token = $action === 'revoke' ? null : 'labqa_'.bin2hex(random_bytes(32));
            $fields = [
                'token_hash' => $token === null ? null : hash('sha256', $token),
                'generation' => ($grant?->generation ?? 0) + 1,
                'updated_at' => now(),
            ];
            if ($grant) {
                $grants->update($fields);
                $grantId = $grant->id;
            } else {
                $grantId = DB::table('lab_ims_vendor_grants')->insertGetId($fields + [
                    'company_id' => $companyId,
                    'branch_id' => $branchId,
                    'created_at' => now(),
                ]);
            }

            $this->audit($companyId, $branchId, $grantId, $fields['generation'], $action, $actor->id);

            return $token;
        }, 3);
    }

    public function authenticate(?string $token, bool $lock = false): stdClass
    {
        $this->available();
        abort_unless($token !== null && preg_match('/\Alabqa_[a-f0-9]{64}\z/', $token), 401);
        $query = DB::table('lab_ims_vendor_grants')->where('token_hash', hash('sha256', $token));
        $grant = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($grant && $this->activeScope($grant->company_id, $grant->branch_id), 401);

        return $grant;
    }

    public function record(stdClass $grant, array $payload): array
    {
        $records = DB::table('lab_ims_vendor_invoices')
            ->where('company_id', $grant->company_id)->where('branch_id', $grant->branch_id);
        $externalHash = hash('sha256', $payload['external_invoice_id']);
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        $payloadHash = hash('sha256', $json);
        $existing = (clone $records)->where('external_id_hash', $externalHash)->first();
        if ($existing) {
            abort_unless(hash_equals($existing->payload_hash, $payloadHash), 409, 'External invoice ID already has a different payload.');

            return [$existing->reference, false];
        }

        $reference = (string) Str::uuid();
        DB::table('lab_ims_vendor_invoices')->insert([
            'company_id' => $grant->company_id,
            'branch_id' => $grant->branch_id,
            'reference' => $reference,
            'external_id_hash' => $externalHash,
            'payload_hash' => $payloadHash,
            'payload_encrypted' => Crypt::encryptString($json),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->audit($grant->company_id, $grant->branch_id, $grant->id, $grant->generation, 'intake_recorded', null, $reference);

        return [$reference, true];
    }

    public function referenceExists(stdClass $grant, string $reference): bool
    {
        return DB::table('lab_ims_vendor_invoices')->where('company_id', $grant->company_id)
            ->where('branch_id', $grant->branch_id)->where('reference', $reference)->exists();
    }

    private function activeScope(int $companyId, int $branchId): bool
    {
        if (! in_array((string) $companyId, config('lab-ims-vendor.synthetic_company_ids', []), true)) {
            return false;
        }

        return DB::table('branches')->join('companies', 'companies.id', '=', 'branches.company_id')
            ->where('branches.id', $branchId)->where('branches.company_id', $companyId)
            ->where('branches.is_active', true)->where('companies.company_status', 'active')
            ->where('companies.status', 'approved')->where('companies.is_internal_account', true)
            ->whereNull('companies.deleted_at')->exists();
    }

    private function audit(
        int $companyId, int $branchId, int $grantId, int $generation, string $event,
        ?int $actorId, ?string $invoiceReference = null
    ): void {
        DB::table('lab_ims_vendor_audit')->insert([
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'grant_id' => $grantId,
            'grant_generation' => $generation,
            'event' => $event,
            'admin_actor_id' => $actorId,
            'invoice_reference' => $invoiceReference,
            'created_at' => now(),
        ]);
    }
}
