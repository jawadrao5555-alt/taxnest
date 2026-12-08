<?php

namespace App\Services\TaxNestConnect;

use App\Services\FbrService;
use Illuminate\Support\Facades\Validator;

/** Connect's standard-rate goods profile. Seller authority comes exclusively from the scoped branch setup. */
final class DiSandboxInvoice
{
    public const VERSION = 'connect-di-v1';

    public const PROVINCES = ['Punjab', 'Sindh', 'Balochistan', 'Khyber Pakhtunkhwa',
        'Islamabad Capital Territory', 'Azad Jammu and Kashmir', 'Gilgit Baltistan'];

    public static function normalize(array $input): array
    {
        $v = Validator::make($input, [
            'schema_version' => ['required', 'in:'.self::VERSION],
            'scenario_id' => ['required', 'in:SN001,SN002,SN026'],
            'buyer' => ['required', 'array:name,address,province,registration_type,role,tax_id'],
            'buyer.name' => ['required', 'string', 'max:255', 'not_regex:/[[:cntrl:]]/'],
            'buyer.address' => ['required', 'string', 'max:255', 'not_regex:/[[:cntrl:]]/'],
            'buyer.province' => ['required', 'string', 'max:60'],
            'buyer.registration_type' => ['required', 'in:Registered,Unregistered'],
            'buyer.role' => ['required', 'in:business,retail_consumer'],
            'buyer.tax_id' => ['present', 'nullable', 'string', 'regex:/\A(?:[0-9]{7}|[A-Z][0-9]{6}|[0-9]{13})\z/'],
        ])->validate();
        $buyer = $v['buyer'];
        $buyer['province'] = app(FbrService::class)->normalizeProvince($buyer['province']);
        abort_unless(in_array($buyer['province'], self::PROVINCES, true), 422);
        foreach (['name', 'address'] as $field) {
            $buyer[$field] = trim(preg_replace('/\s+/u', ' ', $buyer[$field]));
            abort_if($buyer[$field] === '', 422);
        }
        $buyer['tax_id'] = $buyer['tax_id'] ?: null;
        $registered = $buyer['registration_type'] === 'Registered';
        $retail = $buyer['role'] === 'retail_consumer';
        abort_if(($registered && (! $buyer['tax_id'] || $retail))
            || $v['scenario_id'] !== ($registered ? 'SN001' : ($retail ? 'SN026' : 'SN002')), 422);
        $generic = $input;
        unset($generic['buyer'], $generic['scenario_id']);
        $generic['schema_version'] = 'connect-generic-v1';
        $normalized = UniversalInvoice::normalize($generic);
        abort_if($normalized['invoice_total'] === '0.00' || $normalized['discount_amount'] !== '0.00'
            || in_array('service', array_column($normalized['lines'], 'item_type'), true), 422);

        return ['schema_version' => self::VERSION, 'scenario_id' => $v['scenario_id'], 'buyer' => $buyer] + $normalized;
    }
}
