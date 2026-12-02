<?php

namespace App\Services\TaxNestConnect;

use App\Models\AdminAuditLog;
use App\Models\AdminUser;
use App\Models\Company;
use App\Services\DiBrandingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class BrandingPreview
{
    private const TABLE = 'connect_brand_profiles';

    private const DEFAULT_NAME = 'TaxNest Connect';

    private const DEFAULT_ACCENT = '#1d4ed8';

    public static function available(): bool
    {
        return app()->environment(['local', 'testing', 'staging'])
            && config('taxnest-connect-branding.preview_enabled') === true
            && Schema::hasTable(self::TABLE);
    }

    /** Lookup is bound to an already-authorized company, never an HTTP host. */
    public function stored(Company $company): array
    {
        $profile = DB::table(self::TABLE)->where('company_id', $company->getKey())->first();

        return [
            'enabled' => (bool) ($profile->enabled ?? false),
            'display_name' => (string) ($profile->display_name ?? self::DEFAULT_NAME),
            'accent' => DiBrandingService::sanitizeAccent($profile->accent ?? null) ?? self::DEFAULT_ACCENT,
        ];
    }

    public function preview(array $settings): array
    {
        $accent = $settings['enabled'] ? $settings['accent'] : self::DEFAULT_ACCENT;

        return [
            'display_name' => $settings['enabled'] ? $settings['display_name'] : self::DEFAULT_NAME,
            'accent' => $accent,
            'accent_text' => DiBrandingService::contrastText($accent),
        ];
    }

    public function save(Company $company, AdminUser $actor, array $validated): void
    {
        $this->persist($company, $actor, $validated, reset: false);
    }

    /** Restore default preview values without deleting the profile or its audit trail. */
    public function reset(Company $company, AdminUser $actor): void
    {
        $this->persist($company, $actor, [
            'enabled' => false,
            'display_name' => self::DEFAULT_NAME,
            'accent' => self::DEFAULT_ACCENT,
        ], reset: true);
    }

    private function persist(Company $company, AdminUser $actor, array $validated, bool $reset): void
    {
        DB::transaction(function () use ($company, $actor, $validated, $reset): void {
            Company::query()->whereKey($company->getKey())->lockForUpdate()->firstOrFail();
            $current = DB::table(self::TABLE)->where('company_id', $company->getKey())->first();
            $settings = [
                'enabled' => (bool) $validated['enabled'],
                'display_name' => trim($validated['display_name']),
                'accent' => strtolower($validated['accent']),
            ];

            if ((!$current && $reset) || ($current && $settings === $this->stored($company))) {
                return;
            }

            DB::table(self::TABLE)->updateOrInsert(['company_id' => $company->getKey()], $settings + [
                'created_at' => $current->created_at ?? now(),
                'updated_at' => now(),
            ]);

            $action = $reset ? 'connect_branding_preview_reset' : 'connect_branding_preview_updated';
            AdminAuditLog::log($actor->id, $action, 'company', $company->id, [
                'enabled' => $settings['enabled'],
            ]);
        });
    }
}
