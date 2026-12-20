<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Server-side outlet inventory. Never creates a Branch or changes plan limits. */
final class PosImsOutlet
{
    // Reserved only in the non-null evidence key. Sale branch_id stays NULL.
    public const COMPANY_DEFAULT = 0;

    public static function inventory(int $companyId, bool $lock = false): array
    {
        $unknown = ['key' => null, 'label' => null, 'operating' => null, 'additional' => null];
        if ($companyId < 1 || !Schema::hasTable('branches')) {
            return $unknown;
        }

        // Raw inventory includes archived/inactive rows, even under All branches.
        $rows = DB::table('branches')->where('company_id', $companyId)->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())->get();
        if ($rows->isEmpty()) {
            return ['key' => self::COMPANY_DEFAULT, 'label' => 'Company default (head office)',
                'operating' => 1, 'additional' => 0];
        }
        $active = $rows->filter(fn ($row) => (int) $row->is_active === 1
            && empty($row->deleted_at) && empty($row->archived_at) && empty($row->is_archived));
        $only = $active->count() === 1 ? $active->first() : null;
        $key = $only && (int) $only->id > 0 ? (int) $only->id : null;

        return ['key' => $key, 'label' => $key ? ($only->name ?? '#'.$key) : null,
            'operating' => $active->count(), 'additional' => max(0, $active->count() - 1)];
    }

    public static function taxpayer(object $company): string
    {
        $strn = (string) ($company->fbr_sales_tax_registration_number ?? '');
        return $strn !== '' ? 'STRN:'.$strn : 'NTN:'.($company->ntn ?? '');
    }
}
