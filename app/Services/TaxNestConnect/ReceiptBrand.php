<?php

namespace App\Services\TaxNestConnect;

use App\Models\AdminAuditLog;
use App\Models\Company;
use App\Services\DiBrandingService;
use App\Services\ScopedProductEntitlementService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use JsonException;

final class ReceiptBrand
{
    public const TABLE = 'connect_receipt_brand_versions';

    public static function available(): bool
    {
        return app()->environment('local', 'testing', 'staging') && config('taxnest-connect.enabled') === true
            && config('taxnest-connect-branding.receipts_enabled') === true
            && Schema::hasTable(self::TABLE) && Schema::hasColumn('connect_invoice_inbox', 'receipt_brand_snapshot');
    }

    public static function entitled(Company $company): bool
    {
        return Schema::hasTable('scoped_product_entitlements')
            && app(ScopedProductEntitlementService::class)->allows($company, 'taxnest_connect', 'white_label', currentRead: DB::transactionLevel() > 0);
    }

    public static function workspaceEnvironment(): ?string
    {
        if (app()->environment('production')) {
            return config('taxnest-connect-branding.production_workspace') === true
                && Schema::hasColumn(self::TABLE, 'environment') ? 'production' : null;
        }

        return self::available() ? 'sandbox' : null;
    }

    public static function workspaceEntitled(Company $company, string $environment): bool
    {
        return $environment === 'production' ? PaidWhiteLabelTerm::allows($company) : self::entitled($company);
    }

    public static function versions(int $company, int $branch, string $environment = 'sandbox')
    {
        $versions = DB::table(self::TABLE)->where('company_id', $company)->where('branch_id', $branch);

        return $environment === 'production' || Schema::hasColumn(self::TABLE, 'environment')
            ? $versions->where('environment', $environment) : $versions;
    }

    /** Caller holds the company and branch locks; existing approved material remains active during review. */
    public static function stage(int $company, int $branch, ?int $owner, string $name, string $accent, string $png, ?object $partner = null, string $environment = 'sandbox'): void
    {
        abort_unless($environment === 'sandbox' || ($environment === 'production' && $partner === null
            && self::workspaceEnvironment() === 'production'), 404);
        $versions = self::versions($company, $branch, $environment);
        $staged = (clone $versions)->where('state', 'staged');
        if ($partner !== null) {
            abort_unless($owner === null && (int) $partner->company_id === $company && (int) $partner->branch_id === $branch, 403);
            abort_if((clone $staged)->whereNull('partner_delegation_id')->lockForUpdate()->first(['id']), 409, 'An owner submission is awaiting review.');
            $staged->where('partner_delegation_id', $partner->id);
        } else {
            abort_unless($owner !== null, 403);
        }
        $staged->update(['state' => 'replaced', 'updated_at' => now()]);
        $versions->insert(['id' => (string) Str::uuid(), 'company_id' => $company, 'branch_id' => $branch,
            'state' => 'staged', 'display_name' => trim($name), 'accent' => DiBrandingService::sanitizeAccent($accent),
            'logo_base64' => base64_encode($png), 'logo_sha256' => hash('sha256', $png), 'staged_by' => $owner,
            'created_at' => now(), 'updated_at' => now()]
            + ($environment === 'production' ? ['environment' => $environment] : []) + ($partner ? ['partner_delegation_id' => $partner->id,
                'staged_by_franchise' => $partner->franchise_id] : []));
    }

    public static function review(int $company, int $branch, int $admin, string $id, string $action, string $environment = 'sandbox'): void
    {
        abort_unless($environment === 'sandbox' || ($environment === 'production' && self::workspaceEnvironment() === 'production'), 404);
        $versions = self::versions($company, $branch, $environment);
        $version = (clone $versions)->where('id', $id)->lockForUpdate()->first();
        abort_unless($version && $version->state === ($action === 'retire' ? 'approved' : 'staged'), 409, 'Review has changed. Reload this page.');
        if ($action === 'approve') {
            abort_unless(PartnerArt::usable($version), 409, 'Owner authorization for this proposal has changed.');
            abort_unless(self::project($version), 409, 'The private asset is unavailable.');
            (clone $versions)->where('state', 'approved')->update(['state' => 'retired', 'updated_at' => now()]);
        }
        $versions->where('id', $id)->update(['state' => match ($action) {
            'approve' => 'approved', 'reject' => 'rejected', 'retire' => 'retired',
        }, 'reviewed_by' => $admin, 'reviewed_at' => now(), 'updated_at' => now()]);
        AdminAuditLog::log($admin, 'connect_receipt_brand_'.$action, 'company', $company, ['branch_id' => $branch, 'version' => $id]
            + ($environment === 'production' ? ['environment' => $environment] : []));
    }

    /** Capture an immutable identity while admitting the first original, never during lookup/reprint. */
    public static function capture(Company $company, InvoiceIdentity $identity, string $reference): array
    {
        if ($identity->environment !== 'sandbox' || ! in_array($identity->service, ['fbr_pos', 'pra_eims', 'fbr_di'], true)
            || ! self::available() || ! self::entitled($company)) {
            return [];
        }
        $version = self::versions($company->id, $identity->branchId)->where('state', 'approved')->lockForUpdate()->first();
        if (! $version || ! PartnerArt::usable($version) || ! ($brand = self::project($version))) {
            return [];
        }
        return ['receipt_brand_snapshot' => Crypt::encryptString(json_encode([
            'reference' => $reference, 'identity' => $identity->key(), 'version' => $version->id,
            'digest' => self::digest($brand),
        ], JSON_THROW_ON_ERROR))];
    }

    /** Call only after accepted original fiscal evidence was verified. Eligibility changes affect new originals. */
    public static function frozen(object $record): ?array
    {
        if (! app()->environment('local', 'testing', 'staging') || $record->environment !== 'sandbox'
            || ! is_string($record->receipt_brand_snapshot ?? null) || ! Schema::hasTable(self::TABLE)) {
            return null;
        }
        try {
            $s = json_decode(Crypt::decryptString($record->receipt_brand_snapshot), true, 4, JSON_THROW_ON_ERROR);
        } catch (DecryptException | JsonException) {
            return null;
        }
        if (($s['reference'] ?? null) !== $record->reference || ($s['identity'] ?? null) !== $record->identity_hash
            || ! is_string($s['version'] ?? null) || ! is_string($s['digest'] ?? null)) {
            return null;
        }
        $version = self::versions($record->company_id, $record->branch_id)->where('id', $s['version'])
            ->whereIn('state', ['approved', 'retired'])->first();
        $brand = $version ? self::project($version) : null;
        return $brand && hash_equals($s['digest'], self::digest($brand)) ? $brand : null;
    }

    private static function digest(array $brand): string
    {
        return hash('sha256', json_encode([$brand['name'], $brand['accent'], $brand['logo_sha256']], JSON_THROW_ON_ERROR));
    }

    public static function project(object $version): ?array
    {
        $name = $version->display_name;
        if (! is_string($name) || trim($name) === '' || ! preg_match('/\A[^<>\p{C}]{1,80}\z/u', $name)
            || ! ($accent = DiBrandingService::sanitizeAccent($version->accent)) || ! is_string($version->logo_base64)
            || strlen($version->logo_base64) > 4 * intdiv(ReceiptBrandLogo::MAX_OUTPUT + 2, 3)) {
            return null;
        }
        $png = base64_decode($version->logo_base64, true);
        $size = $png ? @getimagesizefromstring($png) : false;
        if (! $size || $size[2] !== IMAGETYPE_PNG || $size[0] < 1 || $size[0] > ReceiptBrandLogo::WIDTH
            || $size[1] < 1 || $size[1] > ReceiptBrandLogo::HEIGHT || ! hash_equals($version->logo_sha256, hash('sha256', $png))) {
            return null;
        }
        return ['name' => $name, 'accent' => $accent, 'logo_sha256' => $version->logo_sha256, 'logo_png' => $version->logo_base64];
    }
}
