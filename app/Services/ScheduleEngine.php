<?php

namespace App\Services;

class ScheduleEngine
{
    /**
     * HS prefixes whose tax base is the retail/MRP value under the Third Schedule.
     *
     * Keep this list deliberately small and legally reviewed. It is used to protect
     * entry-time recommendations from older HS-master rows that may still say
     * "standard".
     */
    public const THIRD_SCHEDULE_HS_PREFIXES = [
        '240220', // Cigarettes containing tobacco; do not include 240210 cigars/cigarillos.
    ];

    public static array $scheduleTypes = [
        'standard' => ['label' => 'Standard Rate', 'tax_rate' => null, 'requires_sro' => false, 'requires_serial' => false, 'requires_mrp' => false],
        'reduced' => ['label' => 'Reduced Rate', 'tax_rate' => 10, 'requires_sro' => true, 'requires_serial' => true, 'requires_mrp' => false],
        '3rd_schedule' => ['label' => '3rd Schedule', 'tax_rate' => 17, 'requires_sro' => false, 'requires_serial' => false, 'requires_mrp' => true],
        'exempt' => ['label' => 'Exempt', 'tax_rate' => 0, 'requires_sro' => true, 'requires_serial' => false, 'requires_mrp' => false],
        'zero_rated' => ['label' => 'Zero Rated', 'tax_rate' => 0, 'requires_sro' => false, 'requires_serial' => false, 'requires_mrp' => false],
        // FBR only accepts 16% for Services (FED in ST Mode) — scenario SN018 (confirmed Aug 2026: 13% and 19.5% rejected in sandbox).
        'fed_services' => ['label' => 'Services (FED in ST Mode)', 'tax_rate' => 16, 'requires_sro' => false, 'requires_serial' => false, 'requires_mrp' => false],
        // Plain Services (no FED) — scenario SN019. Rate follows the supplier province's services rate
        // (see servicesRateForProvince()), so no fixed rate here.
        'services' => ['label' => 'Services', 'tax_rate' => null, 'requires_sro' => false, 'requires_serial' => false, 'requires_mrp' => false],
    ];

    public static array $hsLookupTable = [
        '15179090' => ['pct_code' => '1517.9090', 'schedule_type' => 'standard', 'tax_rate' => 18],
        '25232900' => ['pct_code' => '2523.2900', 'schedule_type' => 'standard', 'tax_rate' => 18],
        '31021000' => ['pct_code' => '3102.1000', 'schedule_type' => 'exempt', 'tax_rate' => 0],
        '84713010' => ['pct_code' => '8471.3010', 'schedule_type' => 'standard', 'tax_rate' => 18],
        '87032100' => ['pct_code' => '8703.2100', 'schedule_type' => '3rd_schedule', 'tax_rate' => 17],
        '02023000' => ['pct_code' => '0202.3000', 'schedule_type' => 'exempt', 'tax_rate' => 0],
        '04011000' => ['pct_code' => '0401.1000', 'schedule_type' => 'zero_rated', 'tax_rate' => 0],
        '10063090' => ['pct_code' => '1006.3090', 'schedule_type' => 'zero_rated', 'tax_rate' => 0],
        '11010010' => ['pct_code' => '1101.0010', 'schedule_type' => 'zero_rated', 'tax_rate' => 0],
        '30049099' => ['pct_code' => '3004.9099', 'schedule_type' => 'exempt', 'tax_rate' => 0],
        '48191000' => ['pct_code' => '4819.1000', 'schedule_type' => 'reduced', 'tax_rate' => 10],
        '61091000' => ['pct_code' => '6109.1000', 'schedule_type' => 'standard', 'tax_rate' => 18],
        '62034200' => ['pct_code' => '6203.4200', 'schedule_type' => 'standard', 'tax_rate' => 18],
        '85171100' => ['pct_code' => '8517.1100', 'schedule_type' => '3rd_schedule', 'tax_rate' => 17],
        '27101990' => ['pct_code' => '2710.1990', 'schedule_type' => 'reduced', 'tax_rate' => 10],
        // Nicotine/tobacco products for oral use (pouches and similar). Unlike
        // cigarettes (2402.20, Third Schedule) this heading is taxed at the
        // standard rate, so it must NOT inherit the 2402.x MRP treatment.
        // Confirmed against FBR Annex-A purchase records, which report this
        // heading as "Goods at standard rate (default)" at 18%.
        '24049100' => ['pct_code' => '2404.9100', 'schedule_type' => 'standard', 'tax_rate' => 18],
    ];

    public static function getScheduleConfig(string $scheduleType): array
    {
        return self::$scheduleTypes[$scheduleType] ?? self::$scheduleTypes['standard'];
    }

    public static function getRequiredFields(string $scheduleType, ?float $taxRate = null, float $standardTaxRate = 18.0): array
    {
        return self::resolveValidationRules($scheduleType, $taxRate, $standardTaxRate);
    }

    public static function resolveValidationRules(string $scheduleType, ?float $taxRate = null, float $standardTaxRate = 18.0): array
    {
        switch ($scheduleType) {
            case 'standard':
                return [
                    'requires_sro' => false,
                    'requires_serial' => false,
                    'requires_mrp' => false,
                ];

            case '3rd_schedule':
                if ($taxRate !== null && $taxRate >= 18) {
                    return [
                        'requires_sro' => false,
                        'requires_serial' => false,
                        'requires_mrp' => true,
                    ];
                }
                return [
                    'requires_sro' => true,
                    'requires_serial' => true,
                    'requires_mrp' => true,
                ];

            case 'exempt':
                return [
                    'requires_sro' => true,
                    'requires_serial' => false,
                    'requires_mrp' => false,
                ];

            case 'zero_rated':
                return [
                    'requires_sro' => false,
                    'requires_serial' => false,
                    'requires_mrp' => false,
                ];

            case 'reduced':
                return [
                    'requires_sro' => true,
                    'requires_serial' => true,
                    'requires_mrp' => false,
                ];

            default:
                return [
                    'requires_sro' => false,
                    'requires_serial' => false,
                    'requires_mrp' => false,
                ];
        }
    }

    /**
     * Provincial sales-tax-on-services rates (plain 'Services', FBR scenario SN019).
     * Single source of truth — UI defaults, controller fallbacks, and importers all resolve through here.
     * PRA (Punjab) 16%; SRB (Sindh), KPRA (KP), BRA (Balochistan) and ICT 15%. Rate stays user-editable.
     */
    public const SERVICES_PROVINCE_RATES = [
        'Punjab' => 16.0,
        'Sindh' => 15.0,
        'Khyber Pakhtunkhwa' => 15.0,
        'Balochistan' => 15.0,
        'Islamabad' => 15.0,
        'Azad Kashmir' => 16.0,
        'Gilgit-Baltistan' => 16.0,
    ];

    public static function servicesRateForProvince(?string $province): float
    {
        $province = trim((string) $province);
        foreach (self::SERVICES_PROVINCE_RATES as $name => $rate) {
            if (strcasecmp($name, $province) === 0) {
                return $rate;
            }
        }
        return 16.0;
    }

    public static function getTaxRate(string $scheduleType, ?string $province = null): float
    {
        if ($scheduleType === 'services') {
            return self::servicesRateForProvince($province);
        }
        $config = self::getScheduleConfig($scheduleType);
        return $config['tax_rate'] ?? 18.0;
    }

    public static function lookupByHsCode(string $hsCode, float $standardTaxRate = 18.0): ?array
    {
        $normalized = preg_replace('/[^0-9]/', '', $hsCode);

        if ($recommendation = self::thirdScheduleRecommendation($normalized)) {
            return $recommendation;
        }

        if (isset(self::$hsLookupTable[$normalized])) {
            $data = self::$hsLookupTable[$normalized];
            $rules = self::resolveValidationRules($data['schedule_type'], $data['tax_rate'], $standardTaxRate);
            return [
                'found' => true,
                'pct_code' => $data['pct_code'],
                'schedule_type' => $data['schedule_type'],
                'tax_rate' => $data['tax_rate'],
                'requires_sro' => $rules['requires_sro'],
                'requires_serial' => $rules['requires_serial'],
                'requires_mrp' => $rules['requires_mrp'],
            ];
        }

        return null;
    }

    /**
     * Return the entry-time Third Schedule recommendation for a legally known HS
     * prefix. This is intentionally a recommendation, not submission validation:
     * staff may still choose another schedule after seeing the warning.
     */
    public static function thirdScheduleRecommendation(string $hsCode): ?array
    {
        $normalized = preg_replace('/[^0-9]/', '', $hsCode);
        $matchesKnownPrefix = false;
        foreach (self::THIRD_SCHEDULE_HS_PREFIXES as $prefix) {
            if (str_starts_with($normalized, $prefix)) {
                $matchesKnownPrefix = true;
                break;
            }
        }

        if (!$matchesKnownPrefix) {
            return null;
        }

        return [
            'found' => true,
            'pct_code' => self::formatHsCode($normalized),
            'schedule_type' => '3rd_schedule',
            'tax_rate' => 18.0,
            'requires_sro' => false,
            'requires_serial' => false,
            'requires_mrp' => true,
            'third_schedule_recommended' => true,
            'third_schedule_warning' => 'HS 2402.x is a 3rd Schedule item — tax should be 18% of retail/MRP.',
        ];
    }

    /**
     * Let the known legal heading win over a stale or incomplete master record
     * while keeping useful metadata such as description and UoM intact.
     */
    public static function applyThirdScheduleRecommendation(array $result, string $hsCode): array
    {
        $recommendation = self::thirdScheduleRecommendation($hsCode);

        return $recommendation ? array_merge($result, $recommendation) : $result;
    }

    private static function formatHsCode(string $normalized): string
    {
        return strlen($normalized) === 8
            ? substr($normalized, 0, 4) . '.' . substr($normalized, 4)
            : $normalized;
    }

    public static function validateItems(array $items, float $standardTaxRate = 18.0): array
    {
        $errors = [];
        $scheduleTypes = [];

        foreach ($items as $index => $item) {
            $discountErrors = DiInvoiceMath::discountErrors($item);
            if ($discountErrors !== []) {
                $errors[] = 'Item #' . ($index + 1) . ': ' . implode(' ', $discountErrors);
                continue;
            }
            $money = DiInvoiceMath::line($item);
            if (isset($item['tax']) && abs((float) $item['tax'] - $money['salesTaxApplicable']) > 0.005) {
                $errors[] = 'Item #' . ($index + 1) . ': Tax amount does not match the rate and tax base. Recalculate this line.';
            }
            $scheduleType = $item['schedule_type'] ?? 'standard';
            $scheduleTypes[] = $scheduleType;
            $taxRate = isset($item['tax_rate']) ? floatval($item['tax_rate']) : null;
            $valueExcludingSt = $money['valueSalesExcludingST'];

            // Zero-rated and exempt describe the tax treatment, not a free sale:
            // FBR rejects every zero-value line with error 0300.
            if ($valueExcludingSt == 0.0) {
                $errors[] = "Item #" . ($index + 1) . ": FBR rejects free/bonus lines with a value of Rs 0 (error 0300). Note the free item in the description of a paid line or omit it.";
            }

            if ($taxRate === null) {
                $taxFromAmount = isset($item['tax'], $item['price'], $item['quantity']) ? floatval($item['tax']) : 0;
                $subtotal = $money['discount'] > 0
                    ? ($scheduleType === '3rd_schedule' ? $money['retailPrice'] : $valueExcludingSt)
                    : (floatval($item['price'] ?? 0) * floatval($item['quantity'] ?? 1));
                if ($subtotal > 0) {
                    $taxRate = ($taxFromAmount / $subtotal) * 100;
                }
            }

            if ($scheduleType === 'exempt' && $taxRate !== null && $taxRate != 0) {
                $errors[] = "Item #" . ($index + 1) . ": Exempt items must have 0% tax rate";
            }

            if ($scheduleType === 'zero_rated' && $taxRate !== null && $taxRate != 0) {
                $errors[] = "Item #" . ($index + 1) . ": Zero Rated items must have 0% tax rate";
            }

            if ($scheduleType === 'fed_services' && $taxRate !== null && abs($taxRate - 16) > 0.001) {
                $errors[] = "Item #" . ($index + 1) . ": Services (FED in ST Mode) must use a 16% tax rate — FBR rejects any other rate for this sale type.";
            }

            $rules = self::resolveValidationRules($scheduleType, $taxRate, $standardTaxRate);
            $config = self::getScheduleConfig($scheduleType);
            $itemNum = $index + 1;
            if (!empty($item['st_withheld_at_source']) && (!isset($item['st_withheld_amount']) || !is_numeric($item['st_withheld_amount']) || (float) $item['st_withheld_amount'] <= 0)) {
                $errors[] = 'Item #' . ($index + 1) . ': Enter the actual sales-tax withholding amount.';
            }


            if ($scheduleType === '3rd_schedule' && $taxRate !== null && $taxRate < $standardTaxRate) {
                $missing = [];
                if ($rules['requires_sro'] && empty($item['sro_schedule_no'])) $missing[] = 'SRO';
                if ($rules['requires_serial'] && empty($item['serial_no'])) $missing[] = 'Serial No';
                if ($rules['requires_mrp'] && (empty($item['mrp']) || floatval($item['mrp']) <= 0)) $missing[] = 'MRP';
                if (!empty($missing)) {
                    $errors[] = "Item #{$itemNum}: 3rd Schedule (Reduced Rate) requires " . implode(', ', $missing) . ".";
                }
            } else {
                if ($rules['requires_sro'] && empty($item['sro_schedule_no'])) {
                    $errors[] = "Item #{$itemNum}: SRO Schedule No is required for {$config['label']}";
                }
                if ($rules['requires_serial'] && empty($item['serial_no'])) {
                    $errors[] = "Item #{$itemNum}: SRO Item Serial No is required for {$config['label']}";
                }
                if ($rules['requires_mrp'] && (empty($item['mrp']) || floatval($item['mrp']) <= 0)) {
                    if ($scheduleType === '3rd_schedule' && $taxRate !== null && $taxRate >= $standardTaxRate) {
                        $errors[] = "Item #{$itemNum}: MRP (Retail Price) is required for 3rd Schedule items at standard {$standardTaxRate}% rate";
                    } else {
                        $errors[] = "Item #{$itemNum}: MRP is required for {$config['label']}";
                    }
                }
            }
        }

        $uniqueSchedules = array_unique($scheduleTypes);
        if (count($uniqueSchedules) > 1) {
            $labels = array_map(fn($s) => self::getScheduleConfig($s)['label'], $uniqueSchedules);
            $errors[] = "Mixed schedule types in same invoice: " . implode(', ', $labels) . ". All items must use the same schedule type.";
        }

        return $errors;
    }

    public static function mapSaleType(string $scheduleType): string
    {
        if ($special = DiSpecialTax::rule($scheduleType)) {
            return $special['sale_type'];
        }

        return match ($scheduleType) {
            'standard' => 'Goods at Standard Rate (default)',
            'reduced' => 'Goods at Reduced Rate',
            '3rd_schedule' => '3rd Schedule Goods',
            'exempt' => 'Exempt Goods',
            'zero_rated' => 'Goods at zero-rate',
            'steel' => 'Steel Melting and re-rolling',
            'ship_breaking' => 'Ship breaking',
            'cotton_ginners' => 'Cotton Ginners',
            'telecom' => 'Telecommunication services',
            'toll_manufacturing' => 'Toll Manufacturing',
            'petroleum' => 'Petroleum Products',
            'electricity' => 'Electricity Supply to Retailers',
            'gas_cng' => 'Gas to CNG stations',
            'mobile_phones' => 'Mobile Phones',
            'processing' => 'Processing/ Conversion of Goods',
            'fed_goods' => 'Goods (FED in ST Mode)',
            'fed_services' => 'Services (FED in ST Mode)',
            'services' => 'Services',
            'electric_vehicle' => 'Electric Vehicle',
            'cement' => 'Cement /Concrete Block',
            'potassium_chlorate' => 'Potassium Chlorate',
            'cng_sales' => 'CNG Sales',
            'sro_297' => 'Goods as per SRO.297(|)/2023',
            'non_adjustable' => 'Non-Adjustable Supplies',
            default => 'Goods at Standard Rate (default)',
        };
    }

    public static function validateFbrPayload(array $payload): array
    {
        $errors = [];

        $requiredTop = ['invoiceType', 'invoiceDate', 'sellerNTNCNIC', 'sellerBusinessName', 'sellerProvince', 'buyerProvince'];
        foreach ($requiredTop as $field) {
            if (empty($payload[$field])) {
                $errors[] = "Missing required field: {$field}";
            }
        }

        if (empty($payload['items']) || !is_array($payload['items'])) {
            $errors[] = "Invoice must contain at least one item";
            return $errors;
        }

        $requiredItem = ['hsCode', 'productDescription', 'rate', 'uoM', 'quantity', 'valueSalesExcludingST', 'saleType'];
        foreach ($payload['items'] as $idx => $item) {
            $num = $idx + 1;
            foreach ($requiredItem as $field) {
                if (!isset($item[$field]) || (is_string($item[$field]) && $item[$field] === '')) {
                    $errors[] = "Item #{$num}: Missing required field: {$field}";
                }
            }
            if (isset($item['quantity']) && $item['quantity'] <= 0) {
                $errors[] = "Item #{$num}: Quantity must be greater than 0";
            }
            if (isset($item['valueSalesExcludingST']) && $item['valueSalesExcludingST'] < 0) {
                $errors[] = "Item #{$num}: valueSalesExcludingST cannot be negative";
            }
            if (isset($item['salesTaxApplicable']) && $item['salesTaxApplicable'] < 0) {
                $errors[] = "Item #{$num}: salesTaxApplicable cannot be negative";
            }
            $saleType = $item['saleType'] ?? '';
            if (str_contains($saleType, 'Exempt') && isset($item['salesTaxApplicable']) && $item['salesTaxApplicable'] != 0) {
                $errors[] = "Item #{$num}: Exempt items must have zero salesTaxApplicable";
            }
            // FBR only accepts a 16% rate for Services (FED in ST Mode) — SN018.
            if (stripos($saleType, 'Services (FED in ST Mode)') !== false) {
                $rateNum = floatval(str_replace('%', '', (string) ($item['rate'] ?? '')));
                if (abs($rateNum - 16) > 0.001) {
                    $errors[] = "Item #{$num}: Services (FED in ST Mode) must use a 16% tax rate — FBR rejects any other rate for this sale type.";
                }
            }
        }

        return $errors;
    }

    public static function validateForSubmission(array $items, float $standardTaxRate = 18.0): array
    {
        $errors = self::validateItems($items, $standardTaxRate);
        if (!empty($errors)) {
            return [
                'valid' => false,
                'errors' => $errors,
                'message' => 'FBR submission blocked: ' . count($errors) . ' validation error(s) found. Please fix the following issues before submitting.',
            ];
        }
        return ['valid' => true, 'errors' => [], 'message' => 'All schedule validation checks passed.'];
    }
}
