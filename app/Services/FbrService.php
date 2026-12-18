<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use App\Models\FbrLog;

class FbrService
{
    private const SANDBOX_POST_URL = 'https://gw.fbr.gov.pk/di_data/v1/di/postinvoicedata_sb';
    private const PRODUCTION_POST_URL = 'https://gw.fbr.gov.pk/di_data/v1/di/postinvoicedata';
    private const SANDBOX_VALIDATE_URL = 'https://gw.fbr.gov.pk/di_data/v1/di/validateinvoicedata_sb';
    private const PRODUCTION_VALIDATE_URL = 'https://gw.fbr.gov.pk/di_data/v1/di/validateinvoicedata';

    // FBR IMS POS Fiscalization (SRO 1279/2021) — separate system from Digital Invoicing.
    // FBR POS bills submit here (Bearer token, IMS invoice model), NOT to the di_data/v1 DI API.
    private const IMS_POS_SANDBOX_URL = 'https://esp.fbr.gov.pk:8244/FBR/v1/api/Live/PostData';
    private const IMS_POS_PRODUCTION_URL = 'https://gw.fbr.gov.pk/imsp/v1/api/Live/PostData';

    /**
     * hs_code => [sale_type => mapping row], filled lazily by buildPayload().
     * Instance-scoped on purpose: bulk callers reuse one service (so hundreds
     * of invoices sharing a few HS codes cost a few queries, not hundreds),
     * while a fresh service still sees an admin's mapping edits immediately.
     *
     * @var array<string, array<string, object>>
     */
    private array $hsMappingCache = [];

    /** Compatibility entry point: this method can only send to sandbox. */
    public function submitPosSandboxPayload(array $payload, string $sandboxToken, ?int $companyId = null): array
    {
        return $this->submitPosDiPayload($payload, $sandboxToken, 'sandbox', $companyId);
    }

    public function submitPosDiPayload(array $payload, string $token, string $environment, ?int $companyId, bool $automatic = false): array
    {
        if ($companyId && \App\Models\Company::find($companyId)?->isLocalCollectionPilot()) {
            return ['state' => 'blocked', 'reference' => null, 'error_codes' => [\App\Models\Company::find($companyId)->isHospitalCollectionPilot() ? 'hospital_route_unverified' : 'school_route_unverified']];
        }

        \App\Support\PraDiSandboxGate::enforce($companyId, $environment);
        $profile = $companyId ? \App\Models\PosDiSandboxProfile::where('company_id', $companyId)->first() : null;
        $url = PosTaxIntegrationEndpoints::checked('di', $environment, $profile?->{$environment.'_url'});
        return $this->postDiWithLineAcknowledgements($url, $payload, $token, $automatic);
    }

    /** Connect reservations use the same DI transport/parser, pinned to the official sandbox endpoint. */
    public function submitConnectDiSandbox(string $wire, string $sandboxToken): array
    {
        if (config('taxnest-connect.enabled') !== true || config('taxnest-connect.di_sandbox_dispatch') !== true
            || ! app()->environment(['local', 'testing', 'staging']) || $sandboxToken === '') {
            return ['state' => 'blocked', 'reference' => null, 'error_codes' => []];
        }

        return $this->postDiWithLineAcknowledgements(self::SANDBOX_POST_URL, json_decode($wire, true, flags: JSON_THROW_ON_ERROR), $sandboxToken, false, $wire);
    }

    /** One paid Connect reservation, one pinned production POST. No automatic transport retries. */
    public function submitConnectDiProduction(string $wire, string $token, int $companyId): array
    {
        $payload = json_decode($wire, true, flags: JSON_THROW_ON_ERROR);
        if (! app()->environment('production') || config('taxnest-connect.di_production_dispatch') !== true
            || ! \App\Services\TaxNestConnect\ProductionPurchaseAdmission::usageEnabled($companyId)
            || isset($payload['scenarioId']) || $token === '' || \Illuminate\Support\Facades\DB::transactionLevel() !== 0) {
            return ['state' => 'blocked'];
        }

        return $this->postDiWithLineAcknowledgements(self::PRODUCTION_POST_URL, $payload, $token, false, $wire, true);
    }

    private function postDiWithLineAcknowledgements(string $url, array $payload, string $token, bool $automatic, ?string $wire = null, bool $retainProof = false): array
    {
        $unknown = ['state' => 'verification_required', 'reference' => null, 'error_codes' => []];
        try {
            $request = Http::withToken($token)->acceptJson()->connectTimeout(10)->timeout(45)->withoutRedirecting();
            if ($automatic) {
                // DNS or connect failures happen before an HTTP request reaches FBR.
                // Timeouts, HTTP errors and incomplete replies remain ambiguous.
                $request->retry(3, 1000, function (\Throwable $exception): bool {
                    $cause = $exception instanceof \Illuminate\Http\Client\ConnectionException
                        ? $exception->getPrevious() : $exception;
                    return $cause instanceof \GuzzleHttp\Exception\ConnectException
                        && in_array($cause->getHandlerContext()['errno'] ?? null, [5, 6, 7], true);
                }, throw: false);
            }
            $response = $wire === null ? $request->post($url, $payload)
                : $request->withBody($wire, 'application/json')->post($url);
            if (!$response->successful() || !is_array($response->json())) return $unknown;
            $data = $response->json();
            $validation = $data['validationResponse'] ?? null;
            if (!is_array($validation)) return $unknown;
            $statuses = $validation['invoiceStatuses'] ?? [];
            if (!is_array($statuses)) return $unknown;
            foreach ($statuses as $item) {
                if (!is_array($item)) return $unknown;
            }
            $parsed = $this->parseFbrResponse($data);
            $allValid = count($statuses) === count($payload['items']);
            $seen = [];
            foreach ($statuses as $item) {
                $serial = (string) ($item['itemSNo'] ?? '');
                $serialNumber = (int) $serial;
                $allValid = $allValid && ($item['statusCode'] ?? null) === '00'
                    && strtolower((string) ($item['status'] ?? '')) === 'valid'
                    && ctype_digit($serial) && $serialNumber >= 1 && $serialNumber <= count($payload['items'])
                    && !isset($seen[$serialNumber]);
                $seen[$serialNumber] = true;
            }
            // Header invoice number only: an item number is not a whole-invoice acknowledgement.
            $reference = $data['invoiceNumber'] ?? $data['InvoiceNumber'] ?? null;
            if ($wire !== null && array_key_exists('invoiceNumber', $data) && array_key_exists('InvoiceNumber', $data)
                && $data['invoiceNumber'] !== $data['InvoiceNumber']) {
                return $unknown;
            }
            if ($parsed['valid'] && $allValid && is_string($reference) && trim($reference) !== '' && strlen($reference) <= 100) {
                $accepted = ['state' => 'accepted', 'reference' => $reference, 'error_codes' => []];
                if ($retainProof) {
                    if ($this->safeFbrDiagnostics($validation) !== [] || !empty($data['error'])
                        || !empty($data['errorCode']) || !empty($data['errors'])) return $unknown;
                    $accepted['request_log'] = $this->redactedPayloadRecord($payload);
                    $accepted['response_log'] = $this->redactedResponseRecord($response->body());
                }
                return $accepted;
            }
            if ($this->isExplicitFbrRejection($data)) {
                $codes = array_merge([$validation['errorCode'] ?? ''], array_column($statuses, 'errorCode'));
                return ['state' => 'rejected', 'reference' => null,
                    'error_codes' => array_values(array_unique(array_filter($codes, fn ($code) => is_string($code) && preg_match('/^[0-9]{1,8}$/', $code))))];
            }
            return $unknown;
        } catch (\Throwable $e) {
            // Do not persist exception bodies, bearer tokens or untrusted response echoes.
            return $unknown;
        }
    }

    private function sanitizeForFbr(?string $text): string
    {
        if (empty($text)) return "";
        $text = preg_replace('/[\n\r\t]/', ' ', $text);
        $text = preg_replace('/\s+/', ' ', $text);
        return trim($text);
    }

    private function getExemptSerialNo(?string $hsCode, ?string $fallback = ""): string
    {
        if (empty($hsCode)) return $fallback ?: "";

        $clean = str_replace('.', '', $hsCode);
        $chapter = intval(substr($clean, 0, 2));

        $chapterSerialMap = [
            1 => '1', 2 => '2', 3 => '3', 4 => '4', 5 => '5',
            6 => '6', 7 => '7', 8 => '8', 9 => '9', 10 => '163',
            11 => '11', 12 => '12', 13 => '13', 14 => '14', 15 => '15',
            16 => '16', 17 => '17', 19 => '18', 20 => '19', 21 => '20',
            22 => '21', 23 => '22', 24 => '23', 25 => '24', 27 => '25',
            28 => '25', 29 => '25', 30 => '26', 31 => '168',
            32 => '28', 33 => '29', 34 => '30', 35 => '31',
            36 => '32', 37 => '33', 38 => '25', 39 => '34',
            40 => '35', 41 => '36', 42 => '37', 43 => '38',
            44 => '39', 47 => '40', 48 => '41', 49 => '42',
            50 => '43', 51 => '44', 52 => '45', 53 => '46',
            54 => '47', 55 => '48', 56 => '49', 57 => '50',
            58 => '51', 59 => '52', 60 => '53', 61 => '54',
            62 => '55', 63 => '56', 64 => '57', 65 => '58',
            68 => '59', 69 => '60', 70 => '61', 71 => '62',
            72 => '63', 73 => '64', 76 => '65', 82 => '66',
            84 => '67', 85 => '68', 87 => '69', 90 => '70',
            94 => '71', 96 => '72', 97 => '73',
        ];

        $hsSpecificMap = [
            '10051000' => '163',
            '31021000' => '168',
            '31051000' => '51',
            '31053000' => '51',
            '38089210' => '133',
            '29302020' => '100',
            '28332940' => '25',
            '28401900' => '25',
        ];

        if (isset($hsSpecificMap[$clean])) {
            return $hsSpecificMap[$clean];
        }

        if (isset($chapterSerialMap[$chapter])) {
            return $chapterSerialMap[$chapter];
        }

        return $fallback ?: "";
    }

    /**
     * FBR-valid UoM list for an HS code (DI reference API pdi/v2/HS_UOM), cached 7 days.
     * FBR rejects a submission with error 0099 when an item's uoM string is not in this
     * list (e.g. HS 2402.2000 cigarettes only allow "KG" / "Thousand Unit").
     * Returns UoM description strings, or [] when the list is UNKNOWN (no token / API
     * unreachable) — callers must treat [] as "no restriction known", never "nothing allowed".
     */
    public function getValidUomsForHsCode(?string $hsCode, $company): array
    {
        if (empty($hsCode) || !$company) return [];
        $clean = preg_replace('/[^0-9]/', '', $hsCode);
        if (strlen($clean) < 4) return [];
        $dotted = strlen($clean) > 4 ? substr($clean, 0, 4) . '.' . substr($clean, 4) : $clean;

        $cacheKey = 'fbr_hs_uom:' . $clean;
        $cached = \Illuminate\Support\Facades\Cache::get($cacheKey);
        if (is_array($cached)) return $cached;

        // Negative cache: don't hammer the reference API while it's unreachable.
        if (\Illuminate\Support\Facades\Cache::get('fbr_hs_uom_unavailable')) return [];

        try {
            $token = $this->resolveDiToken($company);
            if (empty($token)) return [];

            $response = \Illuminate\Support\Facades\Http::withToken($token)
                ->acceptJson()
                ->timeout(12)
                ->get('https://gw.fbr.gov.pk/pdi/v2/HS_UOM', [
                    'hs_code' => $dotted,
                    'annexure_id' => 3,
                ]);

            if ($response->successful()) {
                $data = $response->json();
                if (is_array($data)) {
                    $list = [];
                    foreach ($data as $row) {
                        $desc = trim((string) ($row['description'] ?? ''));
                        if ($desc !== '' && !in_array($desc, $list, true)) {
                            $list[] = $desc;
                        }
                    }
                    if (!empty($list)) {
                        \Illuminate\Support\Facades\Cache::put($cacheKey, $list, now()->addDays(7));
                        return $list;
                    }
                }
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('FBR HS_UOM reference lookup failed', [
                'hs_code' => $dotted,
                'error' => $e->getMessage(),
            ]);
        }

        \Illuminate\Support\Facades\Cache::put('fbr_hs_uom_unavailable', 1, now()->addMinutes(10));
        return [];
    }

    /**
     * Case-insensitive match of a UoM against the FBR-valid list; returns FBR's exact
     * casing (the string FBR expects back) or null when not in the list.
     */
    public function matchValidUom(array $validList, ?string $uom): ?string
    {
        if ($uom === null || trim($uom) === '') return null;
        foreach ($validList as $valid) {
            if (strcasecmp(trim((string) $valid), trim($uom)) === 0) {
                return (string) $valid;
            }
        }
        return null;
    }

    /**
     * Preferred UoM when the item's own default is not FBR-valid for the HS code.
     * Only applied when the preference is itself in FBR's valid list.
     */
    private function preferredUomForHsCode(string $hsCode): ?string
    {
        $clean = preg_replace('/[^0-9]/', '', $hsCode);
        $heading = substr($clean, 0, 4);
        $chapter = intval(substr($clean, 0, 2));
        if ($heading === '2402') return 'Thousand Unit'; // cigarettes — industry Annexure-A convention
        if ($chapter === 22 || $chapter === 27) return 'Liter';
        if ($chapter === 31) return 'KG';
        return null;
    }

    /** Normalize aliases/casing only. Never change a quantity's dimension. */
    public function resolveUomForHsCode(?string $hsCode, ?string $defaultUom, $company = null): string
    {
        $normalized = $this->normalizeUom($defaultUom);
        if (empty($hsCode)) return $normalized;
        $valid = $company ? $this->getValidUomsForHsCode($hsCode, $company) : [];
        // Invalid units stay visible to the pre-submit guard. Picking KG/Liter/
        // Thousand Unit here silently reinterpreted the unchanged quantity.
        return $this->matchValidUom($valid, $normalized) ?? $normalized;
    }

    private function getUomByHsCode(?string $hsCode, ?string $defaultUom = 'U', $company = null): string
    {
        return $this->resolveUomForHsCode($hsCode, $defaultUom, $company);
    }

    // localOnly skips reference-API UoM lookups for reviewed import previews.
    // Item values must already carry verified UoM; fiscal arithmetic is shared.
    public function buildPayload($invoice, bool $localOnly = false): array
    {
        $company = $invoice->company;
        $env = $company->fbr_environment ?? 'sandbox';

        $invoiceType = $invoice->document_type ?? "Sale Invoice";

        $allHsCodes = $invoice->items->pluck('hs_code')->filter()->unique()->values()->toArray();
        $preloadedMappings = [];
        if (!empty($allHsCodes)) {
            // Only look up codes this instance has not seen yet. Building one
            // payload is a single query either way, but bulk callers (batch
            // review, bulk submit) reuse one FbrService for hundreds of
            // invoices that repeat the same handful of HS codes.
            $missing = [];
            foreach ($allHsCodes as $hs) {
                if (!array_key_exists((string) $hs, $this->hsMappingCache)) {
                    $missing[] = $hs;
                }
            }

            if (!empty($missing)) {
                try {
                    $dbMappings = \Illuminate\Support\Facades\DB::table('hs_code_mappings')
                        ->whereIn('hs_code', $missing)
                        ->where('is_active', true)
                        ->where('sro_applicable', true)
                        ->orderBy('priority')
                        ->get();
                    foreach ($missing as $hs) {
                        $this->hsMappingCache[(string) $hs] = [];
                    }
                    foreach ($dbMappings as $m) {
                        $hs = (string) $m->hs_code;
                        if (!isset($this->hsMappingCache[$hs][$m->sale_type])) {
                            $this->hsMappingCache[$hs][$m->sale_type] = $m;
                        }
                    }
                } catch (\Exception $e) {
                    // A failed lookup must not be remembered as "no mapping".
                    foreach ($missing as $hs) {
                        unset($this->hsMappingCache[(string) $hs]);
                    }
                    \Illuminate\Support\Facades\Log::warning('HS mapping preload failed: ' . $e->getMessage());
                }
            }

            foreach ($allHsCodes as $hs) {
                foreach ($this->hsMappingCache[(string) $hs] ?? [] as $saleType => $m) {
                    $preloadedMappings[$hs . '|' . $saleType] = $m;
                }
            }
        }

        $items = [];
        foreach ($invoice->items as $item) {
            $scheduleType = $item->schedule_type ?? 'standard';
            $special = DiSpecialTax::rule($scheduleType);
            $rawSaleType = $item->sale_type ?: ScheduleEngine::mapSaleType($scheduleType);
            $is3rdSchedule = stripos($rawSaleType, '3rd Schedule') !== false;
            $isExempt = stripos($rawSaleType, 'exempt') !== false;
            $isReduced = stripos($rawSaleType, 'reduced') !== false;
            $saleTypeNormalized = $this->normalizeSaleType($rawSaleType, $env);
            $money = DiInvoiceMath::line($item);
            $taxRate = $money['taxRate'];
            $quantity = $money['quantity'];
            $valueSalesExcludingST = $money['valueSalesExcludingST'];
            $retailPrice = $money['retailPrice'];
            $salesTaxApplicable = $money['salesTaxApplicable'];
            $extraTaxVal = $money['extraTaxVal'];
            $furtherTax = $money['furtherTax'];
            $fedPayable = $money['fedPayable'];
            $discount = $money['discount'];
            $totalValues = $money['totalValues'];

            if ($special) {
                $rateValue = $special['rate_label'];
            } elseif ($isExempt) {
                $rateValue = "Exempt";
            } else {
                $rateNum = ($taxRate == intval($taxRate)) ? intval($taxRate) : round($taxRate, 2);
                $rateValue = $rateNum . '%';
                $rateValue = rtrim(trim($rateValue), '%') . '%';
            }

            $hsCode = $item->hs_code ?? "";
            $servicePair = $scheduleType === 'services' && (filled($item->sro_schedule_no) || filled($item->serial_no));
            $uomCode = match (true) {
                $localOnly => $this->normalizeUom($item->default_uom),
                $special !== null || (bool) $item->fbr_reference_checked || $servicePair => app(DiFbrReferences::class)->payloadUnit($company, $hsCode, $item->default_uom ?? 'U'),
                default => $this->getUomByHsCode($hsCode, $item->default_uom ?? 'U', $company),
            };

            $itemPayload = [
                "uoM" => $uomCode,
                "rate" => $rateValue,
                "hsCode" => $hsCode,
                "discount" => (float) round($discount, 2),
                "extraTax" => $isReduced && (float) $extraTaxVal === 0.0 ? "" : (float) round(floatval($extraTaxVal), 2),
                "quantity" => (float) round($quantity, 4),
                "saleType" => $saleTypeNormalized,
                "fedPayable" => (float) round($fedPayable, 2),
                "furtherTax" => (float) round($furtherTax, 2),
                "totalValues" => (float) round($totalValues, 2),
                "productDescription" => $item->description ?? "",
                "salesTaxApplicable" => (float) round($salesTaxApplicable, 2),
                "valueSalesExcludingST" => (float) round($valueSalesExcludingST, 2),
                "salesTaxWithheldAtSource" => (float) round($item->st_withheld_at_source ? floatval($item->st_withheld_amount ?? 0) : 0, 2),
                "fixedNotifiedValueOrRetailPrice" => (float) round($retailPrice, 2),
            ];

            $needsSro = ($is3rdSchedule && $taxRate < 18) || $isExempt || $isReduced;
            if ($special) {
                $itemPayload['sroScheduleNo'] = $special['schedule'];
                $itemPayload['sroItemSerialNo'] = $special['serial'];
            } elseif ($servicePair) {
                // A service concession may carry a selected ICTO reference.
                // Preserve the exact selected pair; referenceSelectionErrors verifies it.
                $itemPayload['sroScheduleNo'] = trim((string) $item->sro_schedule_no);
                $itemPayload['sroItemSerialNo'] = trim((string) $item->serial_no);
            } elseif ($item->fbr_reference_checked) {
                // Validate the exact selected pair before sending. Static or
                // learned mappings would silently change its meaning.
                if ($needsSro || filled($item->sro_schedule_no) || filled($item->serial_no)) {
                    $itemPayload['sroScheduleNo'] = trim((string) $item->sro_schedule_no);
                    $itemPayload['sroItemSerialNo'] = trim((string) $item->serial_no);
                }
            } elseif ($needsSro) {
                $sroValue = $item->sro_schedule_no ?? "";
                $serialNo = $item->serial_no ?? "";

                $dbSroMapping = null;
                $saleTypeForLookup = $isExempt ? 'exempt' : ($is3rdSchedule ? '3rd_schedule' : ($isReduced ? 'reduced' : null));
                if ($saleTypeForLookup && $hsCode) {
                    $lookupKey = trim($hsCode) . '|' . $saleTypeForLookup;
                    $dbSroMapping = $preloadedMappings[$lookupKey] ?? null;
                }

                if (!$dbSroMapping && $saleTypeForLookup && $hsCode && config('features.enable_hs_mapping_manager', false)) {
                    \Illuminate\Support\Facades\Log::warning("HS mapping missing", [
                        'invoice_id' => $invoice->id,
                        'hs_code' => $hsCode,
                        'sale_type' => $saleTypeForLookup,
                        'company_id' => $invoice->company_id ?? null,
                        'fallback' => 'static_chapter_map',
                    ]);
                }

                if ($env === 'sandbox' && $isReduced && ($sroValue !== '' || $serialNo !== '')) {
                    // DSI has two independent lists. Only a matching HS rule can complete a partial pair.
                    $mappedSro = trim((string) ($dbSroMapping->sro_number ?? ''));
                    $mappedSerial = trim((string) ($dbSroMapping->serial_number_value ?? ''));
                    if ($mappedSro !== '' && $mappedSerial !== ''
                        && ($sroValue === '' || $sroValue === $mappedSro)
                        && ($serialNo === '' || $serialNo === $mappedSerial)) {
                        $sroValue = $mappedSro;
                        $serialNo = $mappedSerial;
                    }
                } elseif ($dbSroMapping && $dbSroMapping->sro_number) {
                    $sroValue = $dbSroMapping->sro_number;
                    $serialNo = $dbSroMapping->serial_number_value ?? $serialNo;
                } elseif ($isExempt) {
                    $sroValue = '6th Schd Table I';
                    $serialNo = $this->getExemptSerialNo($hsCode, $item->serial_no);
                } elseif ($is3rdSchedule || stripos($sroValue, '3rd schedule') !== false) {
                    $sroValue = '3rd Schedule goods';
                    $serialNo = $item->serial_no ?? "51";
                } elseif (stripos($sroValue, 'zero') !== false || stripos($sroValue, '5th') !== false) {
                    $sroValue = '5th Schedule';
                    $serialNo = $item->serial_no ?? "";
                } elseif (stripos($sroValue, '8th') !== false || $isReduced) {
                    $sroValue = 'EIGHTH SCHEDULE Table 1';
                    $serialNo = $item->serial_no ?: "1";
                }
                $itemPayload["sroScheduleNo"] = $sroValue;
                $itemPayload["sroItemSerialNo"] = $serialNo;
            }

            if ($item->petroleum_levy && $item->petroleum_levy > 0) {
                $itemPayload["petroleumLevy"] = round(floatval($item->petroleum_levy), 2);
            }

            $items[] = $itemPayload;
        }

        $docTypeMap = [
            'Sale Invoice' => 1,
            'Debit Note' => 4,
            'Credit Note' => 3,
        ];

        $payload = [
            "items" => $items,
            "invoiceDate" => $invoice->invoice_date ?? ($invoice->created_at ? $invoice->created_at->toDateString() : now()->toDateString()),
            "invoiceType" => $invoiceType,
            "documentTypeId" => $docTypeMap[$invoiceType] ?? 1,
            "buyerAddress" => $this->sanitizeForFbr($invoice->buyer_address ?? 'CUSTOMER ADDRESS'),
            "invoiceRefNo" => $this->resolveInvoiceRefNo($invoice),
            "buyerProvince" => $this->normalizeProvince($invoice->destination_province ?? "Punjab"),
            "sellerAddress" => $this->sanitizeForFbr($company->address ?? ""),
            "sellerNTNCNIC" => $this->formatNtnCnic($company->fbr_registration_no ?: ($company->ntn ?? "")),
            "sellerProvince" => $this->normalizeProvince($invoice->supplier_province ?? $company->province ?? "Punjab"),
            "buyerBusinessName" => $this->sanitizeForFbr($invoice->buyer_name ?? 'CUSTOMER'),
            "sellerBusinessName" => $this->sanitizeForFbr($company->fbr_business_name ?: ($company->name ?? "")),
            "buyerRegistrationType" => $invoice->buyer_registration_type ?? $this->determineBuyerRegistrationType($invoice->buyer_ntn),
            "buyerNTNCNIC" => $this->formatNtnCnic(
                trim((string) $invoice->buyer_ntn) !== '' ? $invoice->buyer_ntn : ($invoice->buyer_cnic ?? '')
            ),
        ];

        if ($env === 'sandbox') {
            $payload["scenarioId"] = $this->sandboxScenarioId($invoice);
        }

        return $payload;
    }

    /** The invoice preview and outbound DI payload must resolve the same sandbox scenario. */
    public function sandboxScenarioId($invoice): ?string
    {
        if (($invoice->company->fbr_environment ?? 'sandbox') !== 'sandbox') {
            return null;
        }

        $registration = $invoice->buyer_registration_type ?? $this->determineBuyerRegistrationType($invoice->buyer_ntn);
        return $this->detectScenarioId($invoice, ['buyerRegistrationType' => $registration]);
    }

    /**
     * Smart FBR Scenario detector.
     * Auto-picks correct sandbox scenarioId based on first-item characteristics
     * (3rd Schedule / Reduced / Exempt / Steel / Standard) + buyer registration.
     *
     * Override priority:
     *   1. $invoice->fbr_scenario_id (explicit invoice-level override)
     *   2. $invoice->items[0]->fbr_scenario_id (explicit item-level override)
     *   3. Auto-detection (this method)
     *
     * Mapping (per FBR Excel scenario list):
     *   SN001 — Goods at Standard Rate / Registered buyer
     *   SN002 — Goods at Standard Rate / Unregistered buyer
     *   SN003 — Steel Melting & Re-Rolling (HS 7204/7213/7214/7227/7228)
     *   SN006 — Goods at Standard Rate (default) / Unregistered (legacy)
     *   SN007 — Exempt Goods
     *   SN008 — 3rd Schedule Goods / Registered
     *   SN018 — Services (FED in ST Mode)
     *   SN019 — Services Rendered or Provided
     *   SN026 — Goods at Standard Rate / End Consumer
     *   SN027 — 3rd Schedule Goods / End Consumer
     *   SN028 — Goods at Reduced Rate (8th Schedule)
     */
    private function detectScenarioId($invoice, array $payload): string
    {
        if (!empty($invoice->fbr_scenario_id)) {
            return strtoupper(trim($invoice->fbr_scenario_id));
        }

        $firstItem = $invoice->items->first();
        if ($firstItem && !empty($firstItem->fbr_scenario_id)) {
            return strtoupper(trim($firstItem->fbr_scenario_id));
        }

        if (!$firstItem) {
            return 'SN001';
        }

        $saleType = strtolower($firstItem->sale_type ?? '');
        $scheduleType = strtolower($firstItem->schedule_type ?? 'standard');
        if ($special = DiSpecialTax::rule($scheduleType)) {
            return $special['scenario'];
        }
        $hsCode = trim($firstItem->hs_code ?? '');
        $taxRate = floatval($firstItem->tax_rate ?? 18);
        $buyerRegType = strtolower($payload['buyerRegistrationType'] ?? 'unregistered');
        $isRegistered = ($buyerRegType === 'registered');
        $buyerNtn = trim($invoice->buyer_ntn ?? '');
        $buyerRole = ($invoice->document_type ?? 'Sale Invoice') === 'Sale Invoice'
            ? ($invoice->sandbox_buyer_role ?? null)
            : null;
        $isEndConsumer = !$isRegistered && empty($buyerNtn);

        $is3rdSchedule = (strpos($saleType, '3rd schedule') !== false || $scheduleType === 'third_schedule');
        $isExempt = (strpos($saleType, 'exempt') !== false || $scheduleType === 'exempt');
        $isReduced = (strpos($saleType, 'reduced') !== false || $scheduleType === 'reduced' || $scheduleType === '8th_schedule');
        $isSteel = $this->isSteelHsCode($hsCode);

        // Services scenarios (Aug 2026, Al Haq Enterprises onboarding):
        // SN018 = Services where FED is charged in ST mode; SN019 = plain Services.
        // Checked BEFORE goods branches — a services sale can never be 3rd-schedule
        // /steel/goods-standard. Telecommunication services are also FED-in-ST (SN018).
        $isServices = (strpos($saleType, 'service') !== false || strpos($saleType, 'telecommunication') !== false);
        if ($isServices) {
            $isFedInStMode = (strpos($saleType, 'fed in st mode') !== false
                || strpos($saleType, 'telecommunication') !== false);
            return $isFedInStMode ? 'SN018' : 'SN019';
        }

        if ($isExempt) {
            return 'SN007';
        }

        if ($isReduced) {
            return 'SN028';
        }

        if ($isSteel) {
            return 'SN003';
        }

        if ($is3rdSchedule || $scheduleType === '3rd_schedule') {
            $retailSale = $buyerRole === null ? !$isRegistered : $buyerRole === 'retail_consumer';
            return $retailSale ? 'SN027' : 'SN008';
        }

        if ($buyerRole !== null && $scheduleType === 'standard') {
            if ($buyerRole === 'retail_consumer') {
                return 'SN026';
            }
            return $isRegistered ? 'SN001' : 'SN002';
        }

        if ($isRegistered) {
            return 'SN001';
        }

        return $isEndConsumer ? 'SN026' : 'SN002';
    }

    /**
     * Smart scenario detector for FBR POS transactions.
     * Same logic as detectScenarioId() but adapted to FbrPosTransaction model
     * (uses customer_* fields and items collection from POS transaction).
     */
    private function detectScenarioIdForFbrPos($transaction, array $payload): string
    {
        if (!empty($transaction->fbr_scenario_id)) {
            return strtoupper(trim($transaction->fbr_scenario_id));
        }

        $items = $transaction->items ?? collect();
        $firstItem = is_object($items) && method_exists($items, 'first') ? $items->first() : ($items[0] ?? null);

        if ($firstItem && !empty($firstItem->fbr_scenario_id)) {
            return strtoupper(trim($firstItem->fbr_scenario_id));
        }

        if (!$firstItem) {
            $buyerNtn = trim($transaction->customer_ntn ?? '');
            return !empty($buyerNtn) ? 'SN001' : 'SN002';
        }

        $saleType = strtolower($firstItem->sale_type ?? '');
        $scheduleType = strtolower($firstItem->schedule_type ?? 'standard');
        $hsCode = trim($firstItem->hs_code ?? '');
        $buyerRegType = strtolower($payload['buyerRegistrationType'] ?? 'unregistered');
        $isRegistered = ($buyerRegType === 'registered');
        $buyerNtn = trim($transaction->customer_ntn ?? '');
        $isEndConsumer = !$isRegistered && empty($buyerNtn);

        $is3rdSchedule = (strpos($saleType, '3rd schedule') !== false || $scheduleType === 'third_schedule');
        $isExempt = (strpos($saleType, 'exempt') !== false || $scheduleType === 'exempt');
        $isReduced = (strpos($saleType, 'reduced') !== false || $scheduleType === 'reduced' || $scheduleType === '8th_schedule');
        $isSteel = $this->isSteelHsCode($hsCode);

        if ($isExempt) return 'SN007';
        if ($isReduced) return 'SN028';
        if ($isSteel) return 'SN003';
        if ($is3rdSchedule) return $isRegistered ? 'SN008' : 'SN027';
        if ($isRegistered) return 'SN001';
        return $isEndConsumer ? 'SN026' : 'SN002';
    }

    /**
     * Steel sector HS codes (Chapter 72: Iron & Steel - melted/re-rolled)
     */
    private function isSteelHsCode(string $hsCode): bool
    {
        if (empty($hsCode)) return false;
        $hs = preg_replace('/[^0-9]/', '', $hsCode);
        if (strlen($hs) < 4) return false;
        $chapter = substr($hs, 0, 2);
        $heading = substr($hs, 0, 4);
        if ($chapter !== '72') return false;
        return in_array($heading, ['7204', '7213', '7214', '7227', '7228'], true);
    }

    public function validatePayloadPreSubmission(array $payload, $company = null): array
    {
        $errors = [];

        if (empty($payload['sellerNTNCNIC'])) {
            $errors[] = ['code' => '0001', 'message' => 'Seller NTN/CNIC is missing. Please configure FBR Registration Number.'];
        }

        if (empty($payload['invoiceType'])) {
            $errors[] = ['code' => '0011', 'message' => 'Invoice type is missing.'];
        }

        if (empty($payload['invoiceDate'])) {
            $errors[] = ['code' => '0042', 'message' => 'Invoice date is missing.'];
        }

        if (empty($payload['buyerBusinessName'])) {
            $errors[] = ['code' => '0010', 'message' => 'Buyer name is missing.'];
        }

        if (empty($payload['buyerRegistrationType'])) {
            $errors[] = ['code' => '0012', 'message' => 'Buyer registration type is missing.'];
        }

        if (empty($payload['sellerProvince'])) {
            $errors[] = ['code' => '0073', 'message' => 'Seller province (Sale Origination) is missing.'];
        }

        if (empty($payload['buyerProvince'])) {
            $errors[] = ['code' => '0074', 'message' => 'Buyer province (Destination of Supply) is missing.'];
        }

        $invoiceType = $payload['invoiceType'] ?? '';
        if (in_array($invoiceType, ['Debit Note', 'Credit Note'])) {
            if (empty($payload['invoiceRefNo'])) {
                $errors[] = ['code' => '0026', 'message' => 'Invoice Reference No. is required for ' . $invoiceType . '.'];
            }
        }

        if (empty($payload['items']) || !is_array($payload['items'])) {
            $errors[] = ['code' => 'ITEM', 'message' => 'No items found in payload.'];
            return $errors;
        }

        foreach ($payload['items'] as $idx => $item) {
            $sn = $idx + 1;

            if (empty($item['hsCode'])) {
                $errors[] = ['code' => '0044', 'message' => "Item #{$sn}: HS Code is missing."];
            }

            if (empty($item['rate'])) {
                $errors[] = ['code' => '0046', 'message' => "Item #{$sn}: Rate is missing."];
            }

            if (empty($item['saleType'])) {
                $errors[] = ['code' => '0013', 'message' => "Item #{$sn}: Sale type is missing."];
            }

            $rate = str_replace('%', '', $item['rate'] ?? '0');
            $valueExclST = floatval($item['valueSalesExcludingST'] ?? 0);
            if (is_numeric($rate) && floatval($rate) == 5 && $valueExclST > 20000) {
                $errors[] = ['code' => '0079', 'message' => "Item #{$sn}: Value exceeds PKR 20,000 - 5% rate is not allowed for values above this threshold."];
            }

            $saleType = strtolower($item['saleType'] ?? '');

            if (isset($payload['scenarioId']) && $saleType === 'goods at reduced rate') {
                if (trim((string) ($item['sroScheduleNo'] ?? '')) === '') {
                    $errors[] = ['code' => '0077', 'message' => "Item #{$sn}: Enter the SRO or schedule for this reduced-rate sale."];
                }
                if (trim((string) ($item['sroItemSerialNo'] ?? '')) === '') {
                    $errors[] = ['code' => '0078', 'message' => "Item #{$sn}: Enter the item serial from the selected schedule."];
                }
            }

            // Zero-rated and exempt describe the tax treatment, not a free sale:
            // FBR rejects every zero-value line with error 0300.
            if (array_key_exists('valueSalesExcludingST', $item)
                && is_numeric($item['valueSalesExcludingST'])
                && round($valueExclST, 2) == 0.0
            ) {
                $errors[] = [
                    'code' => '0300',
                    'message' => "Item #{$sn}: FBR rejects free/bonus lines with valueSalesExcludingST of Rs 0 (error 0300). Note the free item in the description of a paid line or omit it.",
                ];
            }

            // FBR only accepts a 16% rate for Services (FED in ST Mode) — scenario SN018
            // (confirmed Aug 2026: 13% and 19.5% both rejected in sandbox).
            if (strpos($saleType, 'services (fed in st mode)') !== false && is_numeric($rate) && abs(floatval($rate) - 16) > 0.001) {
                $errors[] = ['code' => 'SN018', 'message' => "Item #{$sn}: Services (FED in ST Mode) must use a 16% tax rate — FBR rejects any other rate for this sale type."];
            }

            if (strpos($saleType, '3rd schedule') !== false) {
                $retailPrice = floatval($item['fixedNotifiedValueOrRetailPrice'] ?? 0);
                if ($retailPrice <= 0) {
                    $errors[] = ['code' => '0090', 'message' => "Item #{$sn}: Retail/MRP price is required for 3rd Schedule goods."];
                }

                if ($valueExclST > 0 && is_numeric($rate)) {
                    $expectedTax = round(($retailPrice * floatval($rate)) / 100, 2);
                    $actualTax = floatval($item['salesTaxApplicable'] ?? 0);
                    if (abs($expectedTax - $actualTax) > 0.02) {
                        $errors[] = ['code' => '0102', 'message' => "Item #{$sn}: Calculated tax ({$actualTax}) doesn't match expected ({$expectedTax}) for 3rd Schedule."];
                    }
                }
            }

            if ($saleType === 'exempt goods' || $saleType === 'exempt') {
                if (floatval($item['salesTaxApplicable'] ?? 0) != 0) {
                    $errors[] = ['code' => '0018', 'message' => "Item #{$sn}: Exempt goods should have zero sales tax."];
                }
            }

            // FBR 0099 pre-check: UoM must be in FBR's allowed list for the HS code.
            // Only enforced when the list is known (cached/fetchable) — never blocks
            // when the reference API is unavailable.
            if ($company && !empty($item['hsCode']) && !empty($item['uoM'])) {
                try {
                    $validUoms = $this->getValidUomsForHsCode($item['hsCode'], $company);
                    if (!empty($validUoms) && $this->matchValidUom($validUoms, (string) $item['uoM']) === null) {
                        $errors[] = [
                            'code' => '0099',
                            'message' => "Item #{$sn}: Unit of measurement '{$item['uoM']}' is not allowed by FBR for HS code {$item['hsCode']}. FBR only accepts: " . implode(', ', $validUoms) . ". Confirm the correct unit AND quantity conversion before resubmitting; units are never converted automatically.",
                        ];
                    }
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('UoM pre-check skipped: ' . $e->getMessage());
                }
            }
        }

        return $errors;
    }

    public function normalizeProvince(?string $province): string
    {
        if (empty($province)) return "Punjab";

        $map = [
            'punjab' => 'Punjab',
            'sindh' => 'Sindh',
            'balochistan' => 'Balochistan',
            'khyber pakhtunkhwa' => 'Khyber Pakhtunkhwa',
            'kpk' => 'Khyber Pakhtunkhwa',
            'kp' => 'Khyber Pakhtunkhwa',
            'islamabad' => 'Islamabad Capital Territory',
            'capital territory' => 'Islamabad Capital Territory',
            'ict' => 'Islamabad Capital Territory',
            'islamabad capital territory' => 'Islamabad Capital Territory',
            'azad kashmir' => 'Azad Jammu and Kashmir',
            'azad jammu and kashmir' => 'Azad Jammu and Kashmir',
            'ajk' => 'Azad Jammu and Kashmir',
            'gilgit baltistan' => 'Gilgit Baltistan',
            'gilgit-baltistan' => 'Gilgit Baltistan',
            'gb' => 'Gilgit Baltistan',
        ];

        $normalized = $map[strtolower(trim($province))] ?? null;
        if ($normalized) return $normalized;

        return ucwords(strtolower(trim($province)));
    }

    public function normalizeUom(?string $uom): string
    {
        if (empty($uom)) return "Numbers, pieces, units";

        $map = [
            'kilograms' => 'KG',
            'kilogram' => 'KG',
            'kgs' => 'KG',
            'kg' => 'KG',
            'liters' => 'Liter',
            'liter' => 'Liter',
            'litres' => 'Liter',
            'litre' => 'Liter',
            'ltr' => 'Liter',
            'ltrs' => 'Liter',
            'l' => 'Liter',
            'pieces' => 'Numbers, pieces, units',
            'piece' => 'Numbers, pieces, units',
            'pcs' => 'Pcs',
            'units' => 'Numbers, pieces, units',
            'unit' => 'Numbers, pieces, units',
            'u' => 'Numbers, pieces, units',
            'nos' => 'Numbers, pieces, units',
            'numbers' => 'Numbers, pieces, units',
            'number' => 'Numbers, pieces, units',
            'each' => 'Numbers, pieces, units',
            'ea' => 'Numbers, pieces, units',
            'meters' => 'Meter',
            'meter' => 'Meter',
            'metre' => 'Meter',
            'metres' => 'Meter',
            'mtr' => 'Meter',
            'mt' => 'MT',
            'metric ton' => 'MT',
            'metric tons' => 'MT',
            'ton' => 'MT',
            'tons' => 'MT',
            'set' => 'SET',
            'sets' => 'SET',
            'bags' => 'Bag',
            'bag' => 'Bag',
            'dozen' => 'Dozen',
            'dzn' => 'Dozen',
            'dz' => 'Dozen',
            'pair' => 'Pair',
            'pairs' => 'Pair',
            'packs' => 'Packs',
            'pack' => 'Packs',
            'packet' => 'Packs',
            'packets' => 'Packs',
            'gallon' => 'Gallon',
            'gallons' => 'Gallon',
            'gal' => 'Gallon',
            'gram' => 'Gram',
            'grams' => 'Gram',
            'gm' => 'Gram',
            'gms' => 'Gram',
            'g' => 'Gram',
            'pound' => 'Pound',
            'pounds' => 'Pound',
            'lb' => 'Pound',
            'lbs' => 'Pound',
            'carat' => 'Carat',
            'carats' => 'Carat',
            'sqft' => 'Square Foot',
            'sq ft' => 'Square Foot',
            'square foot' => 'Square Foot',
            'square feet' => 'Square Foot',
            'sqm' => 'Square Metre',
            'sq m' => 'Square Metre',
            'square meter' => 'Square Metre',
            'square metre' => 'Square Metre',
            'sqy' => 'SqY',
            'sq y' => 'SqY',
            'square yard' => 'SqY',
            'square yards' => 'SqY',
            'kwh' => 'KWH',
            'kilowatt hour' => 'KWH',
            'foot' => 'Foot',
            'feet' => 'Foot',
            'ft' => 'Foot',
            'barrels' => 'Barrels',
            'barrel' => 'Barrels',
            'bbl' => 'Barrels',
            'mmbtu' => 'MMBTU',
            'cubic metre' => 'Cubic Metre',
            'cubic meter' => 'Cubic Metre',
            'cbm' => 'Cubic Metre',
            'others' => 'Others',
            'other' => 'Others',
            '40kg' => '40KG',
            'bill of lading' => 'Bill of lading',
            'bol' => 'Bill of lading',
            'no' => 'NO',
            'timber logs' => 'Timber Logs',
            'mega watt' => 'Mega Watt',
            'mw' => 'Mega Watt',
            'thousand unit' => 'Thousand Unit',
            'thousand units' => 'Thousand Unit',
        ];

        $normalized = $map[strtolower(trim($uom))] ?? null;
        if ($normalized) return $normalized;

        return $uom;
    }

    private function normalizeSaleType(string $saleType, string $env = 'production'): string
    {
        $sandboxMap = [
            'goods at standard rate' => 'Goods at standard rate',
            'goods at standard rate (default)' => 'Goods at standard rate (default)',
            'goods at standard rate (fmcg)' => 'Goods at standard rate (FMCG)',
            'goods at standard rate (cng)' => 'Goods at standard rate (CNG)',
            'goods at standard rate (wholesale)' => 'Goods at standard rate (wholesale)',
            'goods at standard rate (retail)' => 'Goods at standard rate (retail)',
            'cement /concrete block' => 'Cement /Concrete Block',
            'cement/concrete block' => 'Cement /Concrete Block',
            '3rd schedule (taxable)' => '3rd Schedule Goods',
            '3rd schedule goods' => '3rd Schedule Goods',
            'goods under 3rd schedule' => '3rd Schedule Goods',
            'goods at zero rate' => 'Zero Rated',
            'zero rated' => 'Zero Rated',
            'goods exempt' => 'Exempt',
            'exempt' => 'Exempt',
            'exempt goods' => 'Exempt goods',
            'goods at reduced rate' => 'Goods at Reduced Rate',
            'export of goods' => 'Export',
            'export' => 'Export',
            'services at standard rate' => 'Services',
            'services' => 'Services',
            'steel melting and re-rolling' => 'Steel melting and re-rolling',
            'ship breaking' => 'Ship breaking',
            'cotton ginners' => 'Cotton Ginners',
            'telecommunication services' => 'Telecommunication services',
            'toll manufacturing' => 'Toll Manufacturing',
            'petroleum products' => 'Petroleum Products',
            'electricity supply to retailers' => 'Electricity Supply to Retailers',
            'gas to cng stations' => 'Gas to CNG stations',
            'mobile phones' => 'Mobile Phones',
            'processing/ conversion of goods' => 'Processing/ Conversion of Goods',
            'processing/conversion of goods' => 'Processing/ Conversion of Goods',
            'goods (fed in st mode)' => 'Goods (FED in ST Mode)',
            'services (fed in st mode)' => 'Services (FED in ST Mode)',
            'electric vehicle' => 'Electric Vehicle',
            'potassium chlorate' => 'Potassium Chlorate',
            'cng sales' => 'CNG Sales',
            'goods as per sro.297(|)/2023' => 'Goods as per SRO.297(|)/2023',
            'non-adjustable supplies' => 'Non-Adjustable Supplies',
        ];

        $productionMap = [
            'goods at standard rate' => 'Goods at standard rate (default)',
            'goods at standard rate (default)' => 'Goods at standard rate (default)',
            'goods at standard rate (fmcg)' => 'Goods at standard rate (default)',
            'goods at standard rate (cng)' => 'Goods at standard rate (default)',
            'goods at standard rate (wholesale)' => 'Goods at standard rate (default)',
            'goods at standard rate (retail)' => 'Goods at standard rate (default)',
            'cement /concrete block' => 'Cement/Concrete Block',
            'cement/concrete block' => 'Cement/Concrete Block',
            '3rd schedule (taxable)' => '3rd Schedule Goods',
            '3rd schedule goods' => '3rd Schedule Goods',
            'goods under 3rd schedule' => '3rd Schedule Goods',
            'goods at zero rate' => 'Goods at zero rate',
            'zero rated' => 'Goods at zero rate',
            'goods exempt' => 'Exempt goods',
            'exempt' => 'Exempt goods',
            'exempt goods' => 'Exempt goods',
            'goods at reduced rate' => 'Goods at Reduced Rate',
            'export of goods' => 'Export of goods',
            'export' => 'Export of goods',
            'services at standard rate' => 'Services at standard rate',
            'services' => 'Services at standard rate',
            'steel melting and re-rolling' => 'Steel melting and re-rolling',
            'ship breaking' => 'Ship breaking',
            'cotton ginners' => 'Cotton Ginners',
            'telecommunication services' => 'Telecommunication services',
            'toll manufacturing' => 'Toll Manufacturing',
            'petroleum products' => 'Petroleum Products',
            'electricity supply to retailers' => 'Electricity Supply to Retailers',
            'gas to cng stations' => 'Gas to CNG stations',
            'mobile phones' => 'Mobile Phones',
            'processing/ conversion of goods' => 'Processing/ Conversion of Goods',
            'processing/conversion of goods' => 'Processing/ Conversion of Goods',
            'goods (fed in st mode)' => 'Goods (FED in ST Mode)',
            'services (fed in st mode)' => 'Services (FED in ST Mode)',
            'electric vehicle' => 'Electric Vehicle',
            'potassium chlorate' => 'Potassium Chlorate',
            'cng sales' => 'CNG Sales',
            'goods as per sro.297(|)/2023' => 'Goods as per SRO.297(|)/2023',
            'non-adjustable supplies' => 'Non-Adjustable Supplies',
        ];

        $map = ($env === 'production') ? $productionMap : $sandboxMap;
        $normalized = $map[strtolower(trim($saleType))] ?? null;
        if ($normalized) {
            return $normalized;
        }

        return $saleType;
    }

    private function resolveInvoiceRefNo($invoice): string
    {
        $company = $invoice->company;

        if ($invoice->document_type === 'Debit Note' && !empty($invoice->reference_invoice_number)) {
            // The original is looked up by whatever the shop typed. Since our own
            // number is displayed short, an invoice filed years ago as
            // "{identifier}DI05962" is read off the screen as "D5962" — so the
            // sequence, not the exact spelling, has to find the row. Miss it and
            // the debit note would carry "D5962" to FBR instead of the original's
            // fiscal number, referencing an invoice the regulator never filed.
            $reference = trim((string) $invoice->reference_invoice_number);
            $refSequence = \App\Services\InvoiceNumberingService::sequenceOf($reference);
            $refSpellings = $refSequence !== null
                ? \App\Services\InvoiceNumberingService::spellingsOf($refSequence)
                : [];
            $refLegacy = $refSequence !== null
                ? '%DI' . str_pad((string) $refSequence, 5, '0', STR_PAD_LEFT)
                : null;
            $like = \Illuminate\Support\Facades\DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';

            $refInvoice = \App\Models\Invoice::where('company_id', $invoice->company_id)
                ->where(function ($q) use ($reference, $refSpellings, $refLegacy, $like) {
                    $q->where('fbr_invoice_number', $reference)
                      ->orWhere('internal_invoice_number', $reference)
                      ->orWhere('invoice_number', $reference);

                    foreach ($refSpellings as $spelling) {
                        $q->orWhere('internal_invoice_number', $spelling)
                          ->orWhere('invoice_number', $spelling);
                    }

                    if ($refLegacy !== null) {
                        $q->orWhere('internal_invoice_number', $like, $refLegacy)
                          ->orWhere('invoice_number', $like, $refLegacy);
                    }
                })
                ->first();

            if ($refInvoice && !empty($refInvoice->fbr_invoice_number)) {
                return $refInvoice->fbr_invoice_number;
            }

            return $invoice->reference_invoice_number;
        }

        return $this->buildFbrFormatInvoiceRef($company, $invoice);
    }

    private function buildFbrFormatInvoiceRef($company, $invoice): string
    {
        $regNo = $company->fbr_registration_no ?? $company->ntn ?? '';
        $cleanRegNo = preg_replace('/[^0-9]/', '', $regNo);

        if (strlen($cleanRegNo) === 13) {
            $identifier = $cleanRegNo;
        } elseif (strlen($cleanRegNo) >= 7) {
            $identifier = substr($cleanRegNo, 0, 7);
        } else {
            $identifier = str_pad($cleanRegNo, 7, '0', STR_PAD_LEFT);
        }

        $internalNumber = $invoice->internal_invoice_number ?? $invoice->invoice_number ?? (string) $invoice->id;
        $cleanNumber = preg_replace('/[^A-Za-z0-9]/', '', $internalNumber);

        // Our own number is short now ("D036") — the shop reads and searches
        // that. What FBR receives must NOT change shape: rebuild the same
        // {identifier}DI{NNNNN} reference the sequence produced before, so the
        // regulator-side reference of invoice 36 stays 36 either way.
        if (preg_match('/^' . \App\Services\InvoiceNumberingService::PREFIX . '(\d{1,9})$/', $cleanNumber, $m)) {
            return $identifier . 'DI' . str_pad($m[1], 5, '0', STR_PAD_LEFT);
        }

        if (str_starts_with($cleanNumber, $identifier)) {
            return $cleanNumber;
        }

        return $identifier . 'DI' . $cleanNumber;
    }

    private function formatNtnCnic(?string $value): string
    {
        if (empty($value)) return "";
        // FBR also issues seven-character NTNs beginning with a letter.
        // Strip an optional check digit, never the identifying letter.
        $ntn = strtoupper(trim($value));
        if (preg_match('/^([A-Z][0-9]{6})(?:-?[0-9])?$/', $ntn, $match)) {
            return $match[1];
        }
        $clean = preg_replace('/[^0-9]/', '', $value);
        if (strlen($clean) === 13) return $clean;
        if (strlen($clean) >= 7) return substr($clean, 0, 7);
        return $clean;
    }

    private function determineBuyerRegistrationType(?string $buyerNtn): string
    {
        if (empty($buyerNtn)) return "Unregistered";
        if (preg_match('/^[A-Z][0-9]{6}(?:-?[0-9])?$/i', trim($buyerNtn))) return "Registered";
        $clean = preg_replace('/[^0-9]/', '', $buyerNtn);
        if (strlen($clean) === 7 || strlen($clean) === 13) return "Registered";
        return "Unregistered";
    }

    /**
     * Detect a plausible RAW (unencrypted) FBR bearer token stored directly in the DB.
     * Laravel Crypt payloads are base64 of a JSON envelope and always start with "eyJ"
     * and run ~200+ chars; real FBR tokens are UUID-like/opaque strings of 30–64 chars.
     * A raw token must be usable as-is instead of failing decrypt → '' → red status.
     */
    private function looksLikeRawFbrToken(string $value): bool
    {
        $value = trim($value);
        $len = strlen($value);
        if ($len < 30 || $len > 64) return false;
        if (str_starts_with($value, 'eyJ')) return false; // Crypt/JWT envelope
        // Tokens are printable single-line strings (UUIDs, hex, base62-ish)
        return preg_match('/^[A-Za-z0-9\-_\.]+$/', $value) === 1;
    }

    /**
     * Resolve a company's DI bearer token for the given environment.
     * SINGLE source of truth for DI token handling — used by submission paths
     * (getApiToken) AND the FBR Settings connection/sandbox test endpoints, so
     * raw-token tolerance and corrupted-blob rejection behave identically everywhere.
     *
     * - Encrypted token → decrypted plaintext.
     * - Plausible RAW token (30–64 chars, no Crypt envelope) → used as-is (warned).
     * - Corrupted/undecryptable blob → '' (logged + connection status flipped red).
     */
    public function resolveDiToken($company, ?string $env = null): string
    {
        $env = $env ?: ($company->fbr_environment ?? 'sandbox');
        $encryptedToken = $env === 'production'
            ? ($company->fbr_production_token ?? '')
            : ($company->fbr_sandbox_token ?? '');

        if (empty($encryptedToken)) {
            return '';
        }

        // RAW (unencrypted) token stored directly in the column — use it as-is.
        // (e.g. a 36-char UUID pasted/imported without going through Crypt.)
        if ($this->looksLikeRawFbrToken($encryptedToken)) {
            \Log::warning("FBR DI token stored UNENCRYPTED — using raw value as bearer token. Re-save via panel to encrypt.", [
                'company_id' => $company->id ?? null,
                'env' => $env,
                'token_length' => strlen(trim($encryptedToken)),
            ]);
            return trim($encryptedToken);
        }

        try {
            $plain = Crypt::decryptString($encryptedToken);
            if (strlen($plain) < 8 || strlen($plain) > 512) {
                \Log::error("FBR token decrypt produced suspicious length", [
                    'company_id' => $company->id ?? null,
                    'env' => $env,
                    'plain_length' => strlen($plain),
                ]);
            }
            return $plain;
        } catch (\Exception $e) {
            \Log::error("FBR token decrypt FAILED — APP_KEY mismatch or corrupted token. Refusing to send raw encrypted blob to FBR.", [
                'company_id' => $company->id ?? null,
                'env' => $env,
                'token_length' => strlen($encryptedToken),
                'exception_class' => get_class($e),
            ]);
            try {
                \DB::table('companies')->where('id', $company->id)->update(['fbr_connection_status' => 'red']);
            } catch (\Throwable $te) {}
            return '';
        }
    }

    private function getApiToken($company): string
    {
        return $this->resolveDiToken($company);
    }

    private function getPostUrl($company): string
    {
        $env = $company->fbr_environment ?? 'sandbox';
        if ($env === 'production') {
            return $company->fbr_production_url ?: self::PRODUCTION_POST_URL;
        }
        return $company->fbr_sandbox_url ?: self::SANDBOX_POST_URL;
    }

    private function getValidateUrl($company): string
    {
        $env = $company->fbr_environment ?? 'sandbox';
        if ($env === 'production') {
            return self::PRODUCTION_VALIDATE_URL;
        }
        return self::SANDBOX_VALIDATE_URL;
    }

    protected function sendDirectToFbr(string $url, string $token, string $jsonBody, int $invoiceId): array
    {
        $cookieFile = storage_path('app/fbr_cookies_' . md5($token) . '.txt');

        $attempt = 0;
        // A POST whose response is lost may already have been accepted.  FBR
        // does not provide a transport-level idempotency key, so retries here
        // would be blind duplicate submissions.  Reconciliation, not replay,
        // is the safe recovery path.
        $maxAttempts = 1;
        $responseBody = '';
        $httpCode = 0;
        $curlError = '';
        $curlInfo = [];
        $responseHeaders = [];

        while ($attempt < $maxAttempts) {
            $attempt++;
            $responseHeaders = [];

            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $jsonBody,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 45,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . $token,
                    'Accept: application/json',
                    'Connection: keep-alive',
                ],
                CURLOPT_HEADERFUNCTION => function($curl, $header) use (&$responseHeaders) {
                    $len = strlen($header);
                    $parts = explode(':', $header, 2);
                    if (count($parts) === 2) {
                        $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                    }
                    return $len;
                },
                CURLOPT_COOKIEFILE     => $cookieFile,
                CURLOPT_COOKIEJAR      => $cookieFile,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 3,
                CURLOPT_VERBOSE        => false,
                CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
                CURLOPT_ENCODING       => '',
            ]);

            $responseBody = curl_exec($ch);
            $httpCode     = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError    = curl_error($ch);
            $curlInfo     = curl_getinfo($ch);
            curl_close($ch);

            \Log::info("FBR DI transport attempt completed", [
                'invoice_id' => $invoiceId,
                'http_code' => $httpCode,
                'body_length' => strlen($responseBody ?: ''),
                'time_sec' => $curlInfo['total_time'] ?? null,
            ]);

            if ($httpCode === 200 && strlen(trim($responseBody ?: '')) > 0) {
                break;
            }

            break;
        }

        return [
            'body' => $responseBody,
            'http_code' => $httpCode,
            'curl_error' => $curlError,
            'response_headers' => $responseHeaders,
            'curl_info' => $curlInfo,
            'attempts' => $attempt,
        ];
    }

    private function sendToFbr(string $url, string $token, string $jsonBody, int $invoiceId, string $action = 'submit'): array
    {
        $result = $this->sendDirectToFbr($url, $token, $jsonBody, $invoiceId);

        $body = trim($result['body'] ?? '');
        if ($result['http_code'] === 200 && strlen($body) === 0) {
            \Log::warning("FBR returned empty response after all retries for invoice #{$invoiceId}. WAF may be blocking.");
        }

        return $result;
    }

    /** Keep fiscal audit records useful without retaining buyer or line payloads. */
    private function redactedPayloadRecord(array $payload): string
    {
        return json_encode([
            'redacted' => true,
            'payload_sha256' => hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            'item_count' => count($payload['items'] ?? []),
            'invoice_reference_sha256' => hash('sha256', (string) ($payload['invoiceRefNo'] ?? '')),
        ]);
    }

    /** Retain only acknowledgement/error shape, never a regulator response body. */
    private function redactedResponseRecord(string $body): string
    {
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return json_encode([
                'redacted' => true,
                'response_sha256' => hash('sha256', $body),
                'response_bytes' => strlen($body),
                'json' => false,
            ]);
        }

        $validation = is_array($decoded['validationResponse'] ?? null) ? $decoded['validationResponse'] : [];
        $itemAcknowledgement = is_array($validation['invoiceStatuses'][0] ?? null)
            ? ($validation['invoiceStatuses'][0]['invoiceNumber'] ?? $validation['invoiceStatuses'][0]['invoiceNo'] ?? null)
            : null;
        return json_encode([
            'redacted' => true,
            'response_sha256' => hash('sha256', $body),
            'invoiceNumber' => $decoded['invoiceNumber'] ?? $decoded['InvoiceNumber'] ?? $itemAcknowledgement,
            'validation_status' => $validation['status'] ?? null,
            'validation_status_code' => $validation['statusCode'] ?? null,
            'validation_error_code' => $validation['errorCode'] ?? null,
            'errors' => $this->safeFbrDiagnostics($validation),
        ]);
    }

    /** Codes and safe next steps survive redaction; regulator text may contain PII. */
    private function safeFbrDiagnostics(array $validation): array
    {
        $messages = [
            '0001' => 'Check seller registration number.',
            '0046' => 'Check item tax rate.',
            '0077' => 'Check SRO or schedule for this rate.',
            '0099' => 'Select the permitted unit for this HS code.',
            '0102' => 'Check third-schedule retail price and calculated tax.',
            '0300' => 'Remove or correct zero-value sale lines.',
            '500' => 'Regulator outcome needs verification before retry.',
        ];
        $errors = [];
        $rows = [$validation];
        foreach (($validation['invoiceStatuses'] ?? []) as $row) {
            if (is_array($row)) $rows[] = $row;
        }
        foreach ($rows as $row) {
            if (empty($row['errorCode']) && empty($row['error']) && (($row['statusCode'] ?? '') !== '01' || !empty($row['invoiceStatuses']))) continue;
            $code = preg_replace('/[^a-zA-Z0-9_-]/', '', substr((string) ($row['errorCode'] ?? ''), 0, 20));
            $item = isset($row['itemSNo']) && ctype_digit((string) $row['itemSNo']) ? 'Item ' . (int) $row['itemSNo'] . ': ' : '';
            $errors[] = $item . ($code !== '' ? "[{$code}] " : '')
                . ($messages[$code] ?? 'FBR rejected the supplied data. Review this error code and correct the invoice.');
        }
        if (!$errors && ($validation['statusCode'] ?? '') === '01') $errors[] = 'FBR rejected the supplied data. Review the invoice details.';
        return array_values(array_unique($errors));
    }

    public function submitInvoice($invoice, int $retryCount = 0)
    {
        // Consume the single immutable claim made by
        // DiFiscalSubmissionState::reserve(). The regulator request remains
        // outside this short lock. A second claim here used to reject valid
        // callers and left demo outcomes with a permanent hash.
        $invoice = \Illuminate\Support\Facades\DB::transaction(function () use ($invoice) {
            $locked = \App\Models\Invoice::withoutGlobalScopes()->whereKey($invoice->id)->lockForUpdate()->first();
            if (!$locked) {
                throw new \Exception('FBR submission blocked: invoice not found.');
            }
            if ($locked->source === \App\Services\TaxNestConnect\NativeDiSandboxBinding::SOURCE
                || !$locked->is_fbr_processing
                || empty($locked->fbr_submission_hash)
                || $locked->fbr_invoice_number
                || $locked->status === 'locked'
                || $locked->status === 'pending_verification'
                || $locked->fbr_status === 'pending_verification') {
                \Log::critical('IDEMPOTENCY BLOCKED: DI fiscal claim unavailable', ['invoice_id' => $locked->id]);
                throw new \Exception('FBR submission blocked: canonical fiscal claim unavailable.');
            }
            return $locked;
        });

        return (function () use ($invoice, $retryCount) {
            $frozenEnvironment = $invoice->fiscal_submission_environment;
            if (!in_array($frozenEnvironment, ['sandbox', 'production'], true)) {
                throw new \Exception('FBR submission blocked: no frozen endpoint environment on canonical claim.');
            }
            $invoice->load('company');
            if ($error = DiInvoiceMath::discountSubmissionError($invoice)) {
                return ['status' => 'failed', 'failure_type' => 'payload_error', 'errors' => [$error], 'response_time_ms' => 0];
            }
            // A fresh relationship reload reads mutable company configuration.
            // Pin every payload/token/URL resolver to the reservation snapshot.
            $invoice->company->setAttribute('fbr_environment', $frozenEnvironment);
            $payload = $this->buildPayload($invoice);
            $company = $invoice->company;
            if (\Illuminate\Support\Facades\Schema::hasColumn('invoices', 'fiscal_payload_hash')) {
                $invoice->fiscal_payload_hash = hash('sha256', json_encode(
                    $payload,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
                ));
                $invoice->save();
            }

        $clearHashOnFailure = function () use ($invoice) {
            $invoice->fbr_submission_hash = null;
            $invoice->save();
        };

        $payloadErrors = array_merge(
            ScheduleEngine::validateFbrPayload($payload),
            DiInvoiceMath::snapshotErrors($invoice, $payload),
            $this->referenceSelectionErrors($invoice, $payload)
        );
        if (!empty($payloadErrors)) {
            $clearHashOnFailure();
            $log = FbrLog::create([
                'invoice_id' => $invoice->id,
                'request_payload' => $this->redactedPayloadRecord($payload),
                'status' => 'failed',
                'response_payload' => json_encode(['errors' => $payloadErrors]),
                'response_time_ms' => 0,
                'retry_count' => $retryCount,
            ]);
            $log->failure_type = 'payload_error';
            $log->save();

            return [
                'status' => 'failed',
                'failure_type' => 'payload_error',
                'errors' => $payloadErrors,
                'response_time_ms' => 0,
            ];
        }

        $preSubmissionErrors = array_merge($this->validatePayloadPreSubmission($payload, $company), $this->validateWithholdingAmounts($invoice));
        if (!empty($preSubmissionErrors)) {
            $clearHashOnFailure();
            $errorMessages = array_map(
                fn (array $error) => "[{$error['code']}] {$error['message']}",
                $preSubmissionErrors
            );
            $log = FbrLog::create([
                'invoice_id' => $invoice->id,
                'request_payload' => $this->redactedPayloadRecord($payload),
                'status' => 'failed',
                'response_payload' => json_encode(['errors' => $errorMessages]),
                'response_time_ms' => 0,
                'retry_count' => $retryCount,
            ]);
            $log->failure_type = 'pre_validation';
            $log->save();

            return [
                'status' => 'failed',
                'failure_type' => 'pre_validation',
                'errors' => $errorMessages,
                'response_time_ms' => 0,
            ];
        }

        $schemaErrors = [];
        foreach ($payload['items'] as $idx => $pItem) {
            $itemNum = $idx + 1;
            $special = DiSpecialTax::rule($invoice->items->values()[$idx]->schedule_type);
            $rate = $pItem['rate'] ?? null;
            if (!is_string($rate) || ($special ? $rate !== $special['rate_label']
                : (!str_ends_with($rate, '%') && !in_array($rate, ['-', 'Exempt'], true)))) {
                $schemaErrors[] = "Item {$itemNum}: rate must be string ending with '%', '-', or 'Exempt', got: " . json_encode($pItem['rate'] ?? null);
            }
            if (!is_numeric($pItem['quantity'] ?? null)) {
                $schemaErrors[] = "Item {$itemNum}: quantity must be numeric";
            }
            if (!is_numeric($pItem['fixedNotifiedValueOrRetailPrice'] ?? null)) {
                $schemaErrors[] = "Item {$itemNum}: fixedNotifiedValueOrRetailPrice must be numeric";
            }
            if (!is_numeric($pItem['salesTaxApplicable'] ?? null)) {
                $schemaErrors[] = "Item {$itemNum}: salesTaxApplicable must be numeric";
            }
            if (!is_numeric($pItem['valueSalesExcludingST'] ?? null)) {
                $schemaErrors[] = "Item {$itemNum}: valueSalesExcludingST must be numeric";
            }
            if (!is_numeric($pItem['totalValues'] ?? null)) {
                $schemaErrors[] = "Item {$itemNum}: totalValues must be numeric";
            }
        }
        if (!empty($schemaErrors)) {
            $clearHashOnFailure();
            $log = FbrLog::create([
                'invoice_id' => $invoice->id,
                'request_payload' => $this->redactedPayloadRecord($payload),
                'status' => 'failed',
                'response_payload' => json_encode(['schema_errors' => $schemaErrors]),
                'response_time_ms' => 0,
                'retry_count' => $retryCount,
            ]);
            $log->failure_type = 'schema_error';
            $log->save();

            return [
                'status' => 'failed',
                'failure_type' => 'schema_error',
                'errors' => $schemaErrors,
                'response_time_ms' => 0,
            ];
        }

        $demoMode = \App\Models\SystemSetting::get('demo_mode', 'false') === 'true';

        if ($demoMode) {
            $mockFbrNumber = 'MOCK-FBR-' . str_pad(rand(1, 9999), 4, '0', STR_PAD_LEFT);

            $log = FbrLog::create([
                'invoice_id' => $invoice->id,
                'request_payload' => $this->redactedPayloadRecord($payload),
                'status' => 'simulated',
                'response_payload' => json_encode(['redacted' => true, 'simulated' => true]),
                'response_time_ms' => rand(500, 1500),
                'retry_count' => 0,
            ]);

            return [
                'status' => 'simulated',
                'provenance' => 'synthetic_demo_response',
                'response_time_ms' => $log->response_time_ms,
            ];
        }

        $token = $this->getApiToken($company);
        $url = $this->getPostUrl($company);

        if (empty($token)) {
            $clearHashOnFailure();
            $log = FbrLog::create([
                'invoice_id' => $invoice->id,
                'request_payload' => $this->redactedPayloadRecord($payload),
                'status' => 'failed',
                'response_payload' => json_encode(['error' => 'FBR token not configured']),
                'response_time_ms' => 0,
                'retry_count' => $retryCount,
            ]);
            $log->failure_type = 'token_error';
            $log->save();

            return [
                'status' => 'failed',
                'failure_type' => 'token_error',
                'response_time_ms' => 0,
            ];
        }

        if (($frozenEnvironment === 'production' && $this->hasSpecialTaxItems($invoice)) || $this->hasServiceOtherUom($payload)) {
            $validation = $this->verifyFbrPayload($payload, $company, $token);
            if ($validation['status'] !== 'valid') {
                $clearHashOnFailure();
                return [
                    'status' => 'failed',
                    'failure_type' => 'pre_validation',
                    'errors' => $validation['errors'] ?? [$validation['message']],
                    'response_time_ms' => 0,
                ];
            }
        }

        $log = FbrLog::create([
            'invoice_id' => $invoice->id,
            'request_payload' => $this->redactedPayloadRecord($payload),
            'status' => 'pending',
            'retry_count' => $retryCount,
        ]);

        $startTime = microtime(true);

        try {
            $jsonBody = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

            \Log::info('FBR DI submission prepared', [
                'invoice_id' => $invoice->id,
                'environment' => $company->fbr_environment ?? 'sandbox',
                'payload_sha256' => hash('sha256', $jsonBody),
                'payload_bytes' => strlen($jsonBody),
            ]);

            $result = $this->sendToFbr($url, $token, $jsonBody, $invoice->id);
            $responseBody = $result['body'];
            $httpCode = $result['http_code'];
            $curlError = $result['curl_error'];
            $responseHeaders = $result['response_headers'];
            $curlInfo = $result['curl_info'];

            $responseTimeMs = (int) ((microtime(true) - $startTime) * 1000);
            $log->response_time_ms = $responseTimeMs;
            $log->response_payload = $this->redactedResponseRecord($responseBody ?: '');

            if ($curlError) {
                // The request may have crossed the network boundary before
                // cURL reported failure. Preserve the claim and require an
                // authoritative reconciliation instead of clearing it for a
                // retry.
                $log->status = 'pending_verification';
                $log->failure_type = 'ambiguous_transport';
                $log->response_payload = json_encode(['transport' => 'curl_error', 'message_length' => strlen($curlError)]);
                $log->save();
                return [
                    "status" => "pending_verification",
                    "failure_type" => "ambiguous_transport",
                    "errors" => ["FBR transport outcome is unknown. Verify the invoice on the FBR portal before retrying."],
                    "response_time_ms" => $responseTimeMs,
                ];
            }

            $response = new class($responseBody, $httpCode) {
                private $body;
                private $status;
                public function __construct($body, $status) { $this->body = $body; $this->status = $status; }
                public function body() { return $this->body; }
                public function json() { return json_decode($this->body, true); }
                public function status() { return $this->status; }
                public function successful() { return $this->status >= 200 && $this->status < 300; }
            };

            $responseData = $response->json();

            if (!$response->successful()) {
                $failureType = $this->classifyFailure($response->status(), $response->body());
                if ($response->status() >= 500) {
                    // A regulator-side 5xx has no delivery guarantee. It may
                    // be a callback loss after persistence, so do not release
                    // the fingerprint for a blind replay.
                    $log->status = 'pending_verification';
                    $log->failure_type = 'ambiguous_server_error';
                    $log->response_payload = $this->redactedResponseRecord($response->body());
                    $log->save();
                    return [
                        'status' => 'pending_verification',
                        'failure_type' => 'ambiguous_server_error',
                        'errors' => ['FBR returned a server error after submission started. Verify on the FBR portal before retrying.'],
                        'response_time_ms' => $responseTimeMs,
                        'http_status' => $response->status(),
                    ];
                }
                $clearHashOnFailure();
                $log->status = 'failed';
                $log->failure_type = $failureType;
                $log->save();

                $errors = $this->extractErrorsFromResponse($response->body());

                return [
                    "status" => "failed",
                    "failure_type" => $failureType,
                    "errors" => $errors,
                    "response_time_ms" => $responseTimeMs,
                    "http_status" => $response->status(),
                ];
            }

            if (!is_array($responseData)) {
                $bodyStr = $response->body();

                if ($response->successful() && strlen(trim($bodyStr)) === 0) {
                    $log->status = 'pending_verification';
                    $log->failure_type = 'ambiguous_response';
                    $log->response_payload = json_encode([
                        'note' => 'FBR returned 200 OK with empty body - status unknown, needs manual verification',
                        'http_code' => $httpCode,
                        'response_header_count' => count($responseHeaders ?? []),
                        'server_ip' => $curlInfo['primary_ip'] ?? 'unknown',
                        'total_time_sec' => $curlInfo['total_time'] ?? null,
                    ]);
                    $log->save();

                    return [
                        "status" => "pending_verification",
                        "failure_type" => "ambiguous_response",
                        "errors" => ['FBR returned 200 OK but empty response. Invoice may have been accepted. Check FBR portal to verify.'],
                        "response_time_ms" => $responseTimeMs,
                    ];
                }

                $log->status = 'pending_verification';
                $log->failure_type = 'ambiguous_response';
                $log->save();
                return [
                    "status" => "pending_verification",
                    "failure_type" => $log->failure_type,
                    "errors" => ['FBR returned a malformed success response. Verify the invoice on the FBR portal before retrying.'],
                    "response_time_ms" => $responseTimeMs,
                ];
            }

            $fbrResult = $this->parseFbrResponse($responseData);

            if ($fbrResult['valid']) {
                $log->status = 'success';
                $log->save();

                return [
                    "status" => "success",
                    "fbr_invoice_number" => $fbrResult['invoiceNumber'],
                    "provenance" => 'fbr_authoritative_acknowledgement',
                    "response_time_ms" => $responseTimeMs,
                    "fbr_response" => $responseData,
                ];
            }

            // A 2xx JSON body that is neither an explicit validation rejection
            // nor an acknowledgement is not evidence of a rejection.  Treat it
            // like callback loss and preserve the submission fingerprint.
            if (!$this->isExplicitFbrRejection($responseData)) {
                $log->status = 'pending_verification';
                $log->failure_type = 'malformed_success_response';
                $log->response_payload = json_encode([
                    'response_shape' => 'unrecognised_2xx_json',
                    'response_sha256' => hash('sha256', $responseBody),
                ]);
                $log->save();
                return [
                    'status' => 'pending_verification',
                    'failure_type' => 'malformed_success_response',
                    'errors' => ['FBR returned a response without an authoritative acknowledgement. Verify on the FBR portal before retrying.'],
                    'response_time_ms' => $responseTimeMs,
                ];
            }

            $isFbrServerError = false;
            if (isset($responseData['validationResponse'])) {
                $errCode = $responseData['validationResponse']['errorCode'] ?? '';
                $errMsg = $responseData['validationResponse']['error'] ?? '';
                if ($errCode === '500' && stripos($errMsg, 'went wrong') !== false) {
                    $isFbrServerError = true;
                }
            }

            if ($isFbrServerError && $response->successful()) {
                $log->status = 'pending_verification';
                $log->failure_type = 'ambiguous_response';
                $log->response_payload = json_encode([
                    'note' => 'FBR returned error 500 "Something went wrong" - invoice may be accepted, needs manual verification',
                    'diagnostics' => json_decode($this->redactedResponseRecord($responseBody), true),
                ]);
                $log->save();

                return [
                    "status" => "pending_verification",
                    "failure_type" => "ambiguous_response",
                    "errors" => ['FBR returned error 500 but invoice may have been accepted. Check FBR portal to verify.'],
                    "response_time_ms" => $responseTimeMs,
                    "fbr_response" => $responseData,
                ];
            }

            $clearHashOnFailure();
            $log->status = 'failed';
            $log->failure_type = 'validation_error';
            $log->save();

            return [
                "status" => "failed",
                "failure_type" => "validation_error",
                "errors" => $fbrResult['errors'],
                "response_time_ms" => $responseTimeMs,
                "fbr_response" => $responseData,
            ];

        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            $responseTimeMs = (int) ((microtime(true) - $startTime) * 1000);
            $log->status = 'pending_verification';
            $log->failure_type = 'ambiguous_transport';
            $log->response_time_ms = $responseTimeMs;
            $log->response_payload = json_encode(['transport' => 'connection_exception']);
            $log->save();

            return [
                "status" => "pending_verification",
                "failure_type" => "ambiguous_transport",
                "errors" => ['FBR transport outcome is unknown. Verify the invoice on the FBR portal before retrying.'],
                "response_time_ms" => $responseTimeMs,
            ];

        } catch (\Exception $e) {
            $responseTimeMs = (int) ((microtime(true) - $startTime) * 1000);
            $log->status = 'pending_verification';
            $log->failure_type = 'ambiguous_transport';
            $log->response_time_ms = $responseTimeMs;
            $log->response_payload = json_encode(['transport' => 'exception', 'exception_class' => get_class($e)]);
            $log->save();

            return [
                "status" => "pending_verification",
                "failure_type" => "ambiguous_transport",
                "errors" => ['FBR transport outcome is unknown. Verify the invoice on the FBR portal before retrying.'],
                "response_time_ms" => $responseTimeMs,
            ];
        }
        })();
    }

    private function parseFbrResponse(array $responseData): array
    {
        $invoiceNumber = $responseData['invoiceNumber'] ?? $responseData['InvoiceNumber'] ?? null;

        if (isset($responseData['validationResponse'])) {
            $validation = $responseData['validationResponse'];
            $statusCode = $validation['statusCode'] ?? '01';
            $status = strtolower($validation['status'] ?? 'invalid');

            $itemInvoiceNumbers = [];
            $itemErrors = [];
            $allItemsValid = true;

            if (!empty($validation['invoiceStatuses']) && is_array($validation['invoiceStatuses'])) {
                foreach ($validation['invoiceStatuses'] as $itemStatus) {
                    $itemInvNo = $itemStatus['invoiceNumber'] ?? $itemStatus['invoiceNo'] ?? null;
                    if ($itemInvNo !== null) {
                        $itemInvoiceNumbers[] = $itemInvNo;
                    }
                    if (($itemStatus['statusCode'] ?? '') === '01') {
                        $allItemsValid = false;
                        if (!empty($itemStatus['error'])) {
                            $errorCode = $itemStatus['errorCode'] ?? '';
                            $itemErrors[] = "Item {$itemStatus['itemSNo']}: [{$errorCode}] {$itemStatus['error']}";
                        }
                    }
                }
            }

            if ($statusCode === '00' && $status === 'valid' && $allItemsValid && !empty($invoiceNumber ?? ($itemInvoiceNumbers[0] ?? null))) {
                return [
                    'valid' => true,
                    'invoiceNumber' => $invoiceNumber ?? ($itemInvoiceNumbers[0] ?? null),
                    'itemInvoiceNumbers' => $itemInvoiceNumbers,
                    'errors' => [],
                ];
            }

            $errors = [];
            $headerErrorCode = $validation['errorCode'] ?? '';
            if (!empty($validation['error'])) {
                $prefix = $headerErrorCode ? "[{$headerErrorCode}] " : '';
                $errors[] = $prefix . $validation['error'];
            }
            $errors = array_merge($errors, $itemErrors);

            return [
                'valid' => false,
                'invoiceNumber' => null,
                'itemInvoiceNumbers' => [],
                'errors' => $errors ?: ['FBR validation failed (statusCode: ' . $statusCode . ', status: ' . $status . ')'],
            ];
        }

        if (is_string($invoiceNumber) && trim($invoiceNumber) !== '') {
            return [
                'valid' => true,
                'invoiceNumber' => $invoiceNumber,
                'itemInvoiceNumbers' => [],
                'errors' => [],
            ];
        }

        if (isset($responseData['fault'])) {
            $faultMsg = ($responseData['fault']['message'] ?? 'Unknown') . ': ' . ($responseData['fault']['description'] ?? '');
            return [
                'valid' => false,
                'invoiceNumber' => null,
                'itemInvoiceNumbers' => [],
                'errors' => [$faultMsg],
            ];
        }

        return [
            'valid' => false,
            'invoiceNumber' => null,
            'itemInvoiceNumbers' => [],
            'errors' => ['Unexpected FBR response format: ' . json_encode($responseData)],
        ];
    }

    /** A missing acknowledgement is not proof that the regulator rejected it. */
    private function isExplicitFbrRejection(array $responseData): bool
    {
        $validation = $responseData['validationResponse'] ?? null;
        if (!is_array($validation)) return false;
        // Any reference can indicate partial acceptance. Reconcile, never replay.
        if (!empty($responseData['invoiceNumber']) || !empty($responseData['InvoiceNumber'])) return false;
        foreach (($validation['invoiceStatuses'] ?? []) as $item) {
            if (!is_array($item) || !empty($item['invoiceNumber']) || !empty($item['invoiceNo'])) return false;
        }
        return ($validation['statusCode'] ?? null) === '01'
            && strtolower((string) ($validation['status'] ?? '')) === 'invalid'
            && (string) ($validation['errorCode'] ?? '') !== '500';
    }

    private function extractErrorsFromResponse(string $body): array
    {
        $decoded = json_decode($body, true);
        if (!$decoded) return [$body];

        $errors = [];

        if (isset($decoded['fault'])) {
            $errors[] = ($decoded['fault']['message'] ?? '') . ': ' . ($decoded['fault']['description'] ?? '');
        }

        if (isset($decoded['validationResponse'])) {
            $v = $decoded['validationResponse'];
            if (!empty($v['error'])) $errors[] = $v['error'];
            if (!empty($v['invoiceStatuses'])) {
                foreach ($v['invoiceStatuses'] as $s) {
                    if (!empty($s['error'])) {
                        $errors[] = "Item {$s['itemSNo']}: [{$s['errorCode']}] {$s['error']}";
                    }
                }
            }
        }

        return $errors ?: [$body];
    }

    public function validateWithholdingAmounts($invoice): array
    {
        $errors = [];
        foreach ($invoice->items as $index => $item) {
            if ($item->st_withheld_at_source && (!is_numeric($item->st_withheld_amount) || $item->st_withheld_amount <= 0)) {
                $errors[] = ['code' => 'WITHHOLDING_AMOUNT', 'message' => 'Item #' . ($index + 1) . ': Enter the actual sales-tax withholding amount. A checkbox is not an amount.'];
            }
        }
        return $errors;
    }

    private function referenceSelectionErrors($invoice, array $payload): array
    {
        $errors = [];
        foreach ($invoice->items->values() as $index => $item) {
            $special = DiSpecialTax::rule($item->schedule_type);
            $servicePair = $item->schedule_type === 'services'
                && (filled($item->sro_schedule_no) || filled($item->serial_no));
            if ($servicePair && (!filled($item->sro_schedule_no) || !filled($item->serial_no))) {
                $errors[] = 'Item '.($index + 1).': Select both the service Schedule/SRO and item serial.';
                continue;
            }
            if (!$special && !$item->fbr_reference_checked && !$servicePair) {
                continue;
            }
            $date = \Illuminate\Support\Carbon::parse($payload['invoiceDate'])->toDateString();
            $row = $payload['items'][$index];
            if ($special && ($date < '2026-07-01'
                || ($payload['invoiceType'] ?? '') !== 'Sale Invoice'
                || !DiSpecialTax::matchesHs($special, $row['hsCode'] ?? null)
                || !DiSpecialTax::isKilogram($row['uoM'] ?? null)
                || (!empty($special['retail']) && ($row['fixedNotifiedValueOrRetailPrice'] ?? 0) <= 0))) {
                $errors[] = 'Item '.($index + 1).': Check the document type, effective date, HS code, kilogram reporting unit and any required retail price.';
                continue;
            }
            $lineErrors = app(DiFbrReferences::class)->errors($invoice->company, $date, $payload['sellerProvince'], $row);
            foreach ($lineErrors as $error) {
                $errors[] = 'Item '.($index + 1).': '.$error;
            }
        }
        return $errors;
    }

    private function hasSpecialTaxItems($invoice): bool
    {
        return $invoice->items->contains(fn ($item) => DiSpecialTax::rule($item->schedule_type) !== null);
    }

    private function hasServiceOtherUom(array $payload): bool
    {
        foreach ($payload['items'] as $row) {
            if (DiFbrReferences::isServiceOtherUom($row['hsCode'] ?? '', $row['saleType'] ?? '', $row['uoM'] ?? '')) {
                return true;
            }
        }
        return false;
    }

    public function validateOnly($invoice): array
    {
        if ($error = DiInvoiceMath::discountSubmissionError($invoice)) {
            return ['status' => 'invalid', 'errors' => [$error], 'payload' => []];
        }
        $withheldErrors = $this->validateWithholdingAmounts($invoice);
        if ($withheldErrors) return ['status' => 'invalid', 'errors' => array_column($withheldErrors, 'message'), 'payload' => []];
        $payload = $this->buildPayload($invoice);
        $company = $invoice->company;
        $env = $company->fbr_environment ?? 'sandbox';

        $payloadErrors = array_merge(
            ScheduleEngine::validateFbrPayload($payload),
            DiInvoiceMath::snapshotErrors($invoice, $payload),
            $this->referenceSelectionErrors($invoice, $payload)
        );
        if (!empty($payloadErrors)) {
            return [
                'status' => 'invalid',
                'errors' => $payloadErrors,
                'payload' => $payload,
            ];
        }

        $demoMode = \App\Models\SystemSetting::get('demo_mode', 'false') === 'true';
        if (($this->hasSpecialTaxItems($invoice) || $this->hasServiceOtherUom($payload)) && ($demoMode || !$this->getApiToken($company))) {
            return [
                'status' => 'error',
                'message' => 'Configure an FBR connection to verify this regulated rate or service reporting unit.',
                'payload' => $payload,
            ];
        }
        if ($demoMode) {
            return [
                'status' => 'valid',
                'message' => 'Payload structure validated successfully (demo mode - no FBR call made)',
                'payload' => $payload,
            ];
        }

        $token = $this->getApiToken($company);
        if (empty($token)) {
            return [
                'status' => 'valid',
                'message' => 'Payload structure validated locally. Configure FBR token in FBR Settings to test against FBR servers.',
                'payload' => $payload,
            ];
        }

        return $this->verifyFbrPayload($payload, $company, $token);
    }

    private function verifyFbrPayload(array $payload, $company, string $token): array
    {
        $env = $company->fbr_environment ?? 'sandbox';
        $unavailable = [
            'status' => 'error',
            'message' => "Local checks passed. FBR {$env} validation could not be confirmed. Try Validate FBR Payload again.",
            'payload' => $payload,
        ];

        try {
            $jsonBody = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
            $result = $this->sendToFbr($this->getValidateUrl($company), $token, $jsonBody, 0, 'validate');
        } catch (\Exception $e) {
            return $unavailable;
        }

        $httpCode = $result['http_code'];
        $body = is_string($result['body']) ? json_decode($result['body'], true) : null;
        if ($httpCode < 200 || $httpCode >= 500 || !is_array($body['validationResponse'] ?? null)) {
            return $unavailable;
        }

        $validation = $body['validationResponse'];
        $items = $validation['invoiceStatuses'] ?? [];
        if (!is_array($items) || !array_is_list($items)) {
            return $unavailable;
        }

        $seen = [];
        $valid = $httpCode < 300 && count($items) === count($payload['items']);
        $rejected = false;
        foreach ([$validation, ...$items] as $index => $row) {
            if (!is_array($row) || !is_string($row['statusCode'] ?? null)
                || !is_string($row['status'] ?? null)
                || !is_string($row['errorCode'] ?? '')
                || !is_string($row['error'] ?? '')) {
                return $unavailable;
            }

            $status = strtolower(trim($row['status']));
            $hasError = trim($row['errorCode'] ?? '') !== '' || trim($row['error'] ?? '') !== '';
            $rejected = $rejected || $row['statusCode'] === '01' || $status === 'invalid' || $hasError;
            $valid = $valid && $row['statusCode'] === '00' && $status === 'valid';

            if ($index > 0) {
                $serial = $row['itemSNo'] ?? '';
                if ((!is_int($serial) && !is_string($serial)) || !ctype_digit((string) $serial)) {
                    return $unavailable;
                }
                $serial = (int) $serial;
                if ($serial < 1 || $serial > count($payload['items']) || isset($seen[$serial])) {
                    return $unavailable;
                }
                $seen[$serial] = true;
            }
        }

        if ($rejected) {
            return [
                'status' => 'invalid',
                'message' => "FBR {$env} rejected the payload",
                'errors' => $this->safeFbrDiagnostics($validation) ?: ['FBR rejected the supplied data. Review the invoice details.'],
                'payload' => $payload,
                'fbr_response' => $body,
            ];
        }

        if (!$valid) {
            return $unavailable;
        }

        return [
            'status' => 'valid',
            'message' => "FBR {$env} payload validated successfully",
            'payload' => $payload,
            'fbr_response' => $body,
        ];
    }

    private function classifyFailure(int $statusCode, string $body): string
    {
        if ($statusCode === 401 || $statusCode === 402 || $statusCode === 403) {
            return 'token_error';
        }

        if ($statusCode === 422 || $statusCode === 400) {
            return 'validation_error';
        }

        if ($statusCode >= 500) {
            return 'server_error';
        }

        $decoded = json_decode($body, true);
        if ($decoded && isset($decoded['fault'])) {
            $code = $decoded['fault']['code'] ?? '';
            if (in_array($code, ['900901', '900902', '900900'])) {
                return 'token_error';
            }
        }

        return 'payload_error';
    }

    /**
     * Build the FBR IMS POS Fiscalization payload (SRO 1279/2021).
     * This is the IMS invoice model, NOT the DI di_data/v1 model.
     */
    public function buildFbrPosPayload(\App\Models\FbrPosTransaction $transaction): array
    {
        $identity = app(\App\Services\FbrPosIdentity::class)->capture($transaction);

        try {
            return $this->serializeFbrPosPayload($transaction, (string) $identity['pos_id']);
        } catch (\DomainException $e) {
            if ($transaction->transaction_type === 'return') {
                FbrPosReturnReference::holdUnclaimed($transaction);
            }
            throw $e;
        }
    }

    /** Serialize a fiscal plan against an already authorized POS identity. */
    public function serializeFbrPosPayload(\App\Models\FbrPosTransaction $transaction, string $posId): array
    {

        // ── RETURN / CREDIT NOTE (Aug 2026 — Retail Core) ────────────────────────
        // FBR IMS spec (SRO 1279/2021): a refund invoice carries InvoiceType=3 and
        // RefUSIN = the ORIGINAL bill's USIN. ALL amounts/quantities stay POSITIVE —
        // the IMS signals the reversal via InvoiceType=3 alone. PRA's identical IMS
        // model rejects negative amounts with Code 102 "Invalid Total Bill Amount…"
        // (confirmed live Aug 2026); the FBRIMS local component uses the same model,
        // so the earlier sign-flip here was removed to match.
        // transaction_type='return' rows reference their parent via parent_transaction_id.
        $isReturn = ($transaction->transaction_type ?? 'sale') === 'return';
        $refUsin = null;
        $invoiceType = 1;
        if ($isReturn) {
            $invoiceType = 3;
            $refUsin = FbrPosReturnReference::resolve($transaction);
            if ($refUsin === null) {
                throw new \DomainException('The credit note needs an accepted sale in the same original IMS environment.');
            }
        }

        $items = [];
        $totalSaleValue = 0.0;
        $totalTaxCharged = 0.0;
        $totalQuantity = 0.0;
        $index = 0;

        foreach ($transaction->items as $item) {
            $index++;
            $quantity = round(floatval($item->quantity), 4);
            $isExempt = (bool) $item->is_tax_exempt;
            $taxRate = $isExempt ? 0.0 : floatval($item->tax_rate);

            // Use the STORED fiscal snapshots — these are already correct for BOTH tax-inclusive
            // and tax-exclusive cart modes (see FbrPosController::store). `subtotal` = net taxable
            // value (excl tax, after this line's item discount); `tax_amount` = tax on that value.
            // Do NOT re-derive from unit_price — that breaks tax-inclusive bills.
            $saleValue  = round(floatval($item->subtotal), 2);
            $taxCharged = $isExempt ? 0.00 : round(floatval($item->tax_amount), 2);
            $itemDiscount = round(floatval($item->item_discount ?? 0), 2);
            $totalAmount = round($saleValue + $taxCharged, 2); // = stored `total` (positive even for returns)

            $items[] = [
                'ItemCode'    => (string) ($item->product_id ?: ('IT-' . $index)),
                'ItemName'    => $this->sanitizeForFbr($item->item_name),
                'Quantity'    => (float) $quantity,
                // PCTCode is COMPULSORY in the FBR IMS invoice model (FBR help article,
                // varchar(8)) — the local FBRIMS component rejects an empty string with
                // "Model validation failed." (proven live, X-WAY SHOES Aug 2026). Products
                // without an HS code fall back to the all-zeros code, exactly like the
                // proven-working PRA fiscal-device payload ('00000000').
                'PCTCode'     => $this->sanitizePctCode($item->hs_code ?? '') ?: '00000000',
                'TaxRate'     => (float) $taxRate,
                'SaleValue'   => (float) $saleValue,
                'TotalAmount' => (float) $totalAmount,
                'TaxCharged'  => (float) $taxCharged,
                'Discount'    => (float) $itemDiscount,
                'FurtherTax'  => 0.00,
                'InvoiceType' => $invoiceType,
                'RefUSIN'     => $refUsin,
            ];

            $totalSaleValue  += $saleValue;
            $totalTaxCharged += $taxCharged;
            $totalQuantity   += $quantity;
        }

        $totalSaleValue  = round($totalSaleValue, 2);
        $totalTaxCharged = round($totalTaxCharged, 2);
        $totalQuantity   = round($totalQuantity, 4);

        // Bill-level discount (manual + promotion) is applied POST-tax in store() and stored on the
        // transaction. Item SaleValues are already net of their own item discounts, so the header
        // Discount carries ONLY this bill-level amount (avoids double-subtraction). FBR IMS header rule:
        // TotalBillAmount = TotalSaleValue + TotalTaxCharged - Discount.
        $billDiscount = round(floatval($transaction->discount_amount ?? 0), 2);

        // Fiscal goods total = net sale + tax - bill discount. This equals exactly what the customer
        // pays for goods. The app-only Rs 1 FBR service fee and loyalty redemption are deliberately
        // EXCLUDED — they are not part of the fiscal goods total.
        $totalBillAmount = round($totalSaleValue + $totalTaxCharged - $billDiscount, 2);

        // Buyer identifier: 13 digits => CNIC, otherwise NTN. Both optional (walk-in = blank).
        $custDigits = preg_replace('/[^0-9]/', '', $transaction->customer_ntn ?? '');
        $buyerNtn = '';
        $buyerCnic = '';
        if (strlen($custDigits) === 13) {
            $buyerCnic = $custDigits;
        } elseif (strlen($custDigits) >= 7) {
            $buyerNtn = $custDigits;
        }

        return [
            'InvoiceNumber'    => '',
            'POSID'            => (int) $posId,
            'USIN'             => (string) $transaction->invoice_number,
            'DateTime'         => $transaction->created_at->format('Y-m-d H:i:s'),
            'BuyerNTN'         => $buyerNtn,
            'BuyerCNIC'        => $buyerCnic,
            'BuyerName'        => $this->sanitizeForFbr($transaction->customer_name ?? ''),
            'BuyerPhoneNumber' => $transaction->customer_phone ?? '',
            'TotalSaleValue'   => (float) $totalSaleValue,
            'TotalTaxCharged'  => (float) $totalTaxCharged,
            'TotalQuantity'    => (float) $totalQuantity,
            'Discount'         => (float) $billDiscount,
            'FurtherTax'       => 0.00,
            'TotalBillAmount'  => (float) $totalBillAmount,
            'PaymentMode'      => $this->mapPaymentModeToImsInt($transaction->payment_method),
            'RefUSIN'          => $refUsin,
            'InvoiceType'      => $invoiceType,
            'Items'            => $items,
        ];
    }

    /** Strip non-digits from an HS code and cap at 8 for the IMS PCTCode field. */
    private function sanitizePctCode(?string $hsCode): string
    {
        $digits = preg_replace('/[^0-9]/', '', $hsCode ?? '');
        return substr($digits, 0, 8);
    }

    /** Map a stored payment_method string to the FBR IMS PaymentMode integer. */
    private function mapPaymentModeToImsInt(?string $method): int
    {
        // IMS PaymentMode: 1=Cash, 2=Card, 3=Gift Voucher, 4=Loyalty Card, 5=Mixed, 6=Cheque.
        switch (strtolower(trim($method ?? 'cash'))) {
            case 'cash':          return 1;
            case 'card':          return 2;
            case 'bank_transfer': // electronic → Card (closest IMS slot)
            case 'online':        return 2;
            case 'cheque':
            case 'check':         return 6;
            case 'mixed':         return 5;
            // Udhaar/Khata (Aug 2026 — Retail Core): IMS has no credit-sale slot;
            // report as Cash (1) — the fiscal liability is identical, wasooli is
            // an internal ledger matter, not an FBR event.
            case 'credit':
            case 'udhaar':        return 1;
            // Return refunded into khata — same rationale.
            case 'khata':         return 1;
            case 'store_credit':  return 1;
            default:
                Log::warning("FBR IMS POS: unmapped payment_method '{$method}', defaulting to Cash (1).");
                return 1;
        }
    }

    /**
     * Parse an FBR IMS POS response. Success = Code "100" with an invoice number
     * in InvoiceNumber or FBRInvoiceNumber; otherwise collect Response/Errors.
     */
    private function parseFbrPosImsResponse(array $responseData): array
    {
        $code = FbrPosFiscalResult::code($responseData) ?? '';
        $invoiceNumber = FbrPosFiscalResult::fromResponse($responseData);

        if ($code === '100' && !empty($invoiceNumber)) {
            return [
                'valid' => true,
                'invoiceNumber' => (string) $invoiceNumber,
                'errors' => [],
            ];
        }

        $errors = [];
        $msg = $responseData['Response'] ?? $responseData['response'] ?? null;
        if (!empty($msg)) {
            $errors[] = $code !== '' ? "[{$code}] {$msg}" : (string) $msg;
        }
        $errObj = $responseData['Errors'] ?? $responseData['errors'] ?? null;
        if (!empty($errObj)) {
            if (is_array($errObj)) {
                foreach ($errObj as $e) {
                    $errors[] = is_array($e) ? json_encode($e) : (string) $e;
                }
            } else {
                $errors[] = (string) $errObj;
            }
        }
        if (empty($errors)) {
            $errors[] = 'FBR IMS rejected the invoice (Code: ' . ($code ?: 'unknown') . '). ' . json_encode($responseData);
        }

        return [
            'valid' => false,
            'invoiceNumber' => null,
            'errors' => $errors,
        ];
    }

    private function getFbrPosToken($company): string
    {
        // FBR IMS POS uses its OWN dedicated token. There is NO fallback to DI tokens:
        // a DI token is not authorized on the IMS endpoint and would reproduce the
        // "900908 Resource forbidden" failure with a confusing, misleading error.
        if (empty($company->fbr_pos_token)) {
            Log::warning("FBR IMS POS: No dedicated POS token configured for company #{$company->id}");
            return '';
        }

        // RAW (unencrypted) token stored directly in the column — use it as-is.
        if ($this->looksLikeRawFbrToken($company->fbr_pos_token)) {
            Log::warning("FBR IMS POS token stored UNENCRYPTED — using raw value as bearer token. Re-save via panel to encrypt.", [
                'company_id' => $company->id ?? null,
                'token_length' => strlen(trim($company->fbr_pos_token)),
            ]);
            return trim($company->fbr_pos_token);
        }

        try {
            // trim() defends against copy-paste whitespace/newlines in the pasted token,
            // which would make the Bearer header malformed → FBR "900901 Invalid Credentials".
            return trim(Crypt::decryptString($company->fbr_pos_token));
        } catch (\Exception $e) {
            Log::error("FBR IMS POS token decrypt FAILED — APP_KEY mismatch. Refusing to send raw blob to FBR.", [
                'company_id' => $company->id ?? null,
                'error' => $e->getMessage(),
            ]);
            return '';
        }
    }

    /**
     * Task 1277: quiet usability probe for the dedicated IMS POS token — TRUE when
     * getFbrPosToken() would return a non-empty bearer (plausible RAW token OR a
     * decryptable Crypt blob). Deliberately NO logging: this runs on every sale
     * screen render / bill save via Company::fbrPosIntegrationConfigured(), unlike
     * getFbrPosToken() which warns/errors because it runs at actual submit time.
     * Keep the acceptance rules in lockstep with getFbrPosToken().
     */
    public function hasUsableFbrPosToken($company): bool
    {
        $stored = (string) ($company->fbr_pos_token ?? '');
        if (trim($stored) === '') {
            return false;
        }
        if ($this->looksLikeRawFbrToken($stored)) {
            return true;
        }
        try {
            return trim(Crypt::decryptString($stored)) !== '';
        } catch (\Exception $e) {
            return false;
        }
    }

    private function getFbrPosUrl($company): string
    {
        // FBR IMS POS Fiscalization endpoints (NOT the DI di_data/v1 API, and NOT the
        // DI-only fbr_production_url/fbr_sandbox_url company overrides).
        $env = $company->fbr_pos_environment ?? $company->fbr_environment ?? 'sandbox';
        return $env === 'production' ? self::IMS_POS_PRODUCTION_URL : self::IMS_POS_SANDBOX_URL;
    }

    /**
     * Task 627: turn a raw transport error into a short cashier-readable reason.
     * Roman-Urdu on purpose — this shows verbatim in the FBR F11 Failed Bills modal.
     */
    public static function shortFbrTransportError(string $errorMsg): string
    {
        $lower = strtolower($errorMsg);

        if (str_contains($lower, 'timed out') || str_contains($lower, 'timeout')) {
            return 'FBR server timeout — FBR ki taraf se masla, aapka token theek hai. Retry karein.';
        }
        if (str_contains($lower, 'tls connect error') || str_contains($lower, 'ssl')) {
            return 'FBR server SSL/TLS error — FBR server se secure connection nahi bana.';
        }
        if (str_contains($lower, 'connection refused') || str_contains($lower, 'could not resolve') || str_contains($lower, 'no response')) {
            return 'FBR server not reachable — internet ya FBR server down. Auto-retry hoga.';
        }

        return mb_substr($errorMsg, 0, 300);
    }

    /**
     * Task 627: build the fbr_error_message part of a transaction update.
     * hasColumn guard = prod-schema-drift-selfheal (live cPanel may lag the migration).
     * Pass null to CLEAR the reason (success paths).
     */
    public static function fbrErrorPatch(?string $reason): array
    {
        if (!\Illuminate\Support\Facades\Schema::hasColumn('fbr_pos_transactions', 'fbr_error_message')) {
            return [];
        }
        return ['fbr_error_message' => $reason === null ? null : mb_substr($reason, 0, 1000)];
    }

    /**
     * Keep agent callback evidence useful without persisting the callback payload.
     * Only regulator/result metadata is retained; customer, invoice-line, token,
     * authorization and URL-like values are deliberately excluded.
     */
    public static function sanitizeAgentCallbackResponse(?array $response, ?string $fiscalNumber = null): array
    {
        if (!is_array($response)) {
            return [];
        }

        $allowed = [
            'code', 'responsecode', 'status', 'message', 'error', 'errors',
            'response', 'data', 'result', 'details',
            'centralsyncstatus', 'centralstatus', 'verificationstatus',
            'centralreference', 'fbrreference',
        ];

        $fiscalNumber = trim((string) $fiscalNumber);
        $sanitize = function ($value, int $depth = 0) use (&$sanitize, $allowed, $fiscalNumber) {
            if ($depth > 3) {
                return null;
            }
            if (is_bool($value) || is_int($value) || is_float($value) || $value === null) {
                return $value;
            }
            if (is_string($value)) {
                $value = trim($value);
                if ($fiscalNumber !== '' && hash_equals($fiscalNumber, $value)) {
                    return '[redacted-fiscal-number]';
                }
                if ($value === '' || preg_match('/(?:bearer|token|secret|password|authorization|api[_ -]?key|https?:\/\/|www\.)/i', $value)) {
                    return $value === '' ? null : '[redacted]';
                }
                return mb_substr(preg_replace('/[\r\n\t]+/', ' ', $value), 0, 500);
            }
            if (!is_array($value)) {
                return null;
            }

            $out = [];
            foreach ($value as $key => $child) {
                $normalized = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $key));
                if (!in_array($normalized, $allowed, true)) {
                    continue;
                }
                $clean = $sanitize($child, $depth + 1);
                if ($clean !== null) {
                    $out[mb_substr((string) $key, 0, 64)] = $clean;
                }
            }
            return $out;
        };

        $clean = $sanitize($response);
        return is_array($clean) ? $clean : [];
    }

    public static function callbackInvoiceNumberField(?array $response): ?string
    {
        $keys = ['InvoiceNumber', 'invoiceNumber', 'invoice_number', 'InvoiceNo', 'invoiceNo'];
        $walk = function ($value) use (&$walk, $keys): ?string {
            if (!is_array($value)) {
                return null;
            }
            foreach ($value as $key => $child) {
                if (in_array((string) $key, $keys, true)) {
                    return (string) $key;
                }
                $found = $walk($child);
                if ($found !== null) {
                    return $found;
                }
            }
            return null;
        };

        return $walk($response);
    }

    public static function callbackCentralFields(?array $response): array
    {
        $clean = self::sanitizeAgentCallbackResponse($response);
        $status = null;
        $reference = null;
        $walk = function ($value) use (&$walk, &$status, &$reference): void {
            if (!is_array($value)) {
                return;
            }
            foreach ($value as $key => $child) {
                $normalized = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $key));
                if (is_scalar($child)) {
                    if ($status === null && in_array($normalized, ['centralsyncstatus', 'centralstatus', 'verificationstatus'], true)) {
                        $status = mb_substr((string) $child, 0, 80);
                    }
                    if ($reference === null && in_array($normalized, ['centralreference', 'fbrreference'], true)) {
                        $reference = mb_substr((string) $child, 0, 160);
                    }
                }
                $walk($child);
            }
        };
        $walk($clean);

        return ['central_sync_status' => $status, 'central_reference' => $reference];
    }

    public function submitFbrPosTransaction(\App\Models\FbrPosTransaction $transaction): array
    {
        if ($transaction->invoice_mode === \App\Services\TaxNestConnect\ImsSaleProfile::MODE
            || \App\Services\TaxNestConnect\NativeCollectionBinding::owns($transaction)) {
            return ['status' => 'blocked', 'errors' => ['Connect IMS uses its original paired Desktop Agent.']];
        }
        if ($transaction->company && LabImsOnboarding::eligible($transaction->company)) {
            return ['status' => 'blocked', 'errors' => ['Lab IMS uses the original authorized Desktop Agent only.']];
        }
        // Category receipts use the shared transport only through their saved payment route.
        if ($transaction->company?->isLocalCollectionPilot()
            && !CollectionFbrSubmission::canSubmit($transaction)) {
            return ['status' => 'blocked', 'errors' => [$transaction->company->isHospitalCollectionPilot() ? __('pos.fbr_missing_hospital_route') : __('pos.fbr_missing_school_route')]];
        }

        if (\App\Services\FbrPosAgentClaim::active($transaction) || $transaction->fbr_status === 'verification_pending') {
            return ['status' => 'blocked', 'errors' => ['An FBR POS agent already owns this dispatch; reconcile before retrying.']];
        }
        $company = $transaction->company;
        $posEnv = $company->fbr_pos_environment ?? $company->fbr_environment ?? 'sandbox';
        if (!$transaction->fbr_invoice_number && $transaction->fbr_status !== 'submitted' && ($company->fbr_connection_mode ?? null) === 'fiscal_device'
            && Schema::hasColumn('fbr_pos_transactions','fbr_requested_environment_snapshot')
            && (!$transaction->fbr_requested_environment_snapshot || $transaction->fbr_requested_environment_snapshot !== $posEnv)) {
            $transaction->update(['fbr_status'=>'verification_pending']);
            return ['status'=>'blocked','errors'=>['Original requested IMS environment is missing or changed; reconcile before dispatch.']];
        }

        // Keep code backward-compatible during rolling deploys where the new
        // nullable evidence column may not have migrated yet.
        $logEnvironment = Schema::hasColumn('fbr_pos_logs', 'environment')
            ? ['environment' => $posEnv]
            : [];

        if ($transaction->fbr_invoice_number || $transaction->fbr_status === 'submitted') {
            return [
                'status' => 'blocked',
                'errors' => ['Transaction already submitted to FBR: ' . ($transaction->fbr_invoice_number ?? 'submitted')],
            ];
        }

        // Check the credit reference before taking a dispatch claim.
        $returnPayload = null;
        if ($transaction->transaction_type === 'return') {
            if ($transaction->fbr_requested_environment_snapshot !== $posEnv) {
                FbrPosReturnReference::holdUnclaimed($transaction);
                return ['status' => 'blocked', 'errors' => ['Credit note environment changed. Reconcile before dispatch.']];
            }
            try {
                $returnPayload = $this->buildFbrPosPayload($transaction);
            } catch (\DomainException $e) {
                return ['status' => 'blocked', 'errors' => [$e->getMessage()]];
            }
        }

        // FISCAL DEVICE MODE (central guard) — FBR retired cloud bulk PostData (Code 112).
        // In fiscal_device mode the server NEVER direct-submits: the bill is queued 'pending' and
        // the Desktop Sync Agent POSTs it to the LOCAL FBR IMS component (localhost:8524) on the
        // shop PC. This guard sits BEFORE the hash-lock so a stale hash can never strand the bill,
        // and it covers EVERY call site (store, retryFbr, editRetry, retry/sync jobs).
        if ($company && $company->agentServesFbr() && $company->agent_enabled) {
            $queued = \App\Models\FbrPosTransaction::whereKey($transaction->id)->where('company_id', $transaction->company_id)
                ->whereNull('fbr_invoice_number')->whereNull('fbr_submission_hash')
                ->whereIn('fbr_status', ['pending', 'failed', 'offline', 'config_error'])
                ->update(['fbr_status' => 'pending']);
            if (!$queued) return ['status' => 'blocked', 'errors' => ['Invoice acquired or changed while queuing; do not overwrite it.']];
            return [
                'status' => 'queued_agent',
                'message' => 'Queued for Desktop Sync Agent (Fiscal Device mode).',
            ];
        }

        if (!empty($transaction->fbr_submission_hash)) {
            return [
                'status' => 'blocked',
                'errors' => ['Transaction submission already in progress (hash lock exists).'],
            ];
        }

        $submissionHash = bin2hex(random_bytes(32));
        $claimPatch = ['fbr_submission_hash' => $submissionHash, 'fbr_status' => 'pending'];
        if (Schema::hasColumn('fbr_pos_transactions', 'fbr_agent_claimed_at')) $claimPatch['fbr_agent_claimed_at'] = now();
        $won = \App\Models\FbrPosTransaction::whereKey($transaction->id)->where('company_id', $transaction->company_id)
            ->whereNull('fbr_invoice_number')->whereNull('fbr_submission_hash')
            ->whereIn('fbr_status', ['pending', 'failed', 'offline', 'config_error'])
            ->update($claimPatch);
        if (!$won) return ['status' => 'blocked', 'errors' => ['Another worker owns or resolved this submission.']];
        $transaction->fbr_submission_hash = $submissionHash;

        $clearHashOnFailure = function () use ($transaction, $submissionHash) {
            // The claim was written through a query, so this model's original
            // hash is still null. Assigning null and save() skips that column.
            // Release only our own failed claim, never another worker's.
            $patch = ['fbr_submission_hash' => null];
            if (Schema::hasColumn('fbr_pos_transactions', 'fbr_agent_claimed_at')) $patch['fbr_agent_claimed_at'] = null;
            \App\Models\FbrPosTransaction::whereKey($transaction->id)
                ->where('company_id', $transaction->company_id)
                ->whereNull('fbr_invoice_number')
                ->where('fbr_submission_hash', $submissionHash)
                ->update($patch);
            $transaction->refresh();
        };

        $payload = $returnPayload ?? $this->buildFbrPosPayload($transaction);

        // IMS mandatory-field guards — fail with a clear message instead of an opaque FBR rejection.
        // These are PERMANENT config errors (not transient network failures): set fbr_status =
        // 'config_error' so the auto-retry loop never picks them up again. The bill stays
        // retryable via MANUAL retry (apiRetryFailed accepts config_error) once the admin
        // fixes the settings.
        if (empty($payload['POSID'])) {
            $clearHashOnFailure();
            \App\Models\FbrPosLog::create(array_merge([
                'company_id' => $company->id,
                'transaction_id' => $transaction->id,
                'request_payload' => $payload,
                'status' => 'failed',
                'error_message' => 'FBR POS Registration ID (POSID) not configured. Set it in FBR Settings.',
            ], $logEnvironment));
            $transaction->update(array_merge(
                ['fbr_status' => 'config_error'],
                self::fbrErrorPatch('FBR POS Registration ID (POSID) set nahi hai — FBR Settings mein add karein.')
            ));
            return [
                'status' => 'config_error',
                'errors' => ['FBR POS Registration ID not set. Add it in FBR Settings before submitting.'],
            ];
        }

        // buildFbrPosPayload keeps PCTCode present and uses the existing
        // 00000000 compatibility default when the catalogue has no HS code.
        // Do not confuse that transport fallback with a statutory exemption.

        $token = $this->getFbrPosToken($company);
        $url = $this->getFbrPosUrl($company);
        $tokenSource = !empty($company->fbr_pos_token) ? 'dedicated_ims_pos_token' : 'none';

        Log::info("FBR IMS POS Auth: Company #{$company->id}", [
            'pos_environment' => $posEnv,
            'token_source' => $tokenSource,
            'token_present' => !empty($token),
            'token_preview' => !empty($token) ? substr($token, 0, 8) . '...' . substr($token, -4) : 'NONE',
            'api_url' => $url,
        ]);

        if (empty($token)) {
            $clearHashOnFailure();
            \App\Models\FbrPosLog::create(array_merge([
                'company_id' => $company->id,
                'transaction_id' => $transaction->id,
                'request_payload' => $payload,
                'status' => 'failed',
                'error_message' => 'FBR token not configured. Set up FBR credentials in company settings.',
            ], $logEnvironment));
            // Permanent config error — same terminal-state logic as POSID missing above.
            $transaction->update(array_merge(
                ['fbr_status' => 'config_error'],
                self::fbrErrorPatch('FBR token configured nahi hai — company FBR settings mein token set karein.')
            ));
            return [
                'status' => 'config_error',
                'errors' => ['FBR token not configured for this company.'],
            ];
        }

        $log = \App\Models\FbrPosLog::create(array_merge([
            'company_id' => $company->id,
            'transaction_id' => $transaction->id,
            'request_payload' => $payload,
            'status' => 'pending',
        ], $logEnvironment));

        $startTime = microtime(true);

        try {
            $jsonBody = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

            Log::info("FBR POS Payload for Transaction #{$transaction->id}", [
                'payload_json' => $jsonBody,
                'url' => $url,
            ]);

            $result = $this->sendDirectToFbr($url, $token, $jsonBody, $transaction->id);
            $responseBody = $result['body'];
            $httpCode = $result['http_code'];
            $curlError = $result['curl_error'];
            $responseTimeMs = (int) ((microtime(true) - $startTime) * 1000);

            if ($curlError) {
                $unknownOutcome = !preg_match('/could not resolve|failed to connect|connection refused/i', $curlError);
                if (!$unknownOutcome) $clearHashOnFailure();
                $log->update([
                    'status' => 'failed',
                    'response_payload' => ['curl_error' => $curlError],
                    'error_message' => 'FBR connection failed: ' . $curlError,
                    'response_code' => '0',
                ]);
                $transaction->update(array_merge(
                    ['fbr_status' => $unknownOutcome ? 'verification_pending' : 'failed'],
                    self::fbrErrorPatch($unknownOutcome ? 'FBR outcome clear nahi — IMS evidence verify karke reconciliation karein.' : self::shortFbrTransportError($curlError))
                ));
                return [
                    'status' => $unknownOutcome ? 'verification_pending' : 'failed',
                    'errors' => ['FBR connection failed: ' . $curlError],
                ];
            }

            $responseData = json_decode($responseBody, true);

            if ($httpCode < 200 || $httpCode >= 300) {
                if ($httpCode < 500) $clearHashOnFailure();
                $errors = is_array($responseData) ? $this->extractErrorsFromResponse($responseBody) : [$responseBody];
                $log->update([
                    'status' => 'failed',
                    'response_payload' => $responseData ?? ['raw' => substr($responseBody, 0, 2000)],
                    'response_code' => (string) $httpCode,
                    'error_message' => implode('; ', $errors),
                ]);
                $transaction->update(array_merge(
                    ['fbr_status' => $httpCode >= 500 ? 'verification_pending' : 'failed'],
                    self::fbrErrorPatch('FBR HTTP ' . $httpCode . ' — ' . implode('; ', $errors))
                ));
                return [
                    'status' => $httpCode >= 500 ? 'verification_pending' : 'failed',
                    'errors' => $errors,
                    'http_status' => $httpCode,
                ];
            }

            if (!is_array($responseData)) {
                if ($httpCode === 200 && strlen(trim($responseBody ?? '')) === 0) {
                    $log->update([
                        'status' => 'failed',
                        'response_code' => '200',
                        'error_message' => 'FBR returned empty 200 response (WAF challenge). Reconcile before retry.',
                    ]);
                    $transaction->update(array_merge(
                        ['fbr_status' => 'verification_pending'],
                        self::fbrErrorPatch('FBR ne khali 200 response bheja (WAF challenge) — verification zaroori hai.')
                    ));
                    return [
                        'status' => 'verification_pending',
                        'errors' => ['FBR returned empty response. Reconcile before retry.'],
                    ];
                }
                $log->update([
                    'status' => 'failed',
                    'response_code' => (string) $httpCode,
                    'error_message' => 'FBR returned non-JSON: ' . substr($responseBody, 0, 500),
                ]);
                $transaction->update(array_merge(
                    ['fbr_status' => 'verification_pending'],
                    self::fbrErrorPatch('FBR ne ghair-mutawaqqa (non-JSON) jawab bheja: ' . substr($responseBody, 0, 200))
                ));
                return [
                    'status' => 'verification_pending',
                    'errors' => ['FBR returned unexpected response format.'],
                ];
            }

            $fbrResult = $this->parseFbrPosImsResponse($responseData);

            if ($fbrResult['valid']) {
                $fbrInvoiceNumber = $fbrResult['invoiceNumber'];
                $transaction->update(array_merge([
                    'fbr_invoice_number' => $fbrInvoiceNumber,
                    'fbr_status' => 'submitted',
                    'fbr_response_code' => '100',
                    'fbr_response' => $responseData,
                ], self::fbrErrorPatch(null)));
                $log->update([
                    'status' => 'success',
                    'response_payload' => $responseData,
                    'response_code' => '100',
                ]);

                Log::info("FBR IMS POS Transaction #{$transaction->id} submitted successfully", [
                    'fbr_invoice_number' => $fbrInvoiceNumber,
                    'response_time_ms' => $responseTimeMs,
                ]);

                return [
                    'status' => 'success',
                    'fbr_invoice_number' => $fbrInvoiceNumber,
                    'fbr_response' => $responseData,
                ];
            }

            $responseCode = FbrPosFiscalResult::code($responseData) ?? '';
            $failedStatus = in_array($responseCode, ['', '100'], true) ? 'verification_pending' : 'failed';
            if ($failedStatus !== 'verification_pending') $clearHashOnFailure();
            $log->update([
                'status' => 'failed',
                'response_payload' => $responseData,
                'response_code' => $responseCode !== '' ? $responseCode : 'unknown',
                'error_message' => implode('; ', $fbrResult['errors']),
            ]);
            $transaction->update(array_merge([
                'fbr_status' => $failedStatus,
                'fbr_response' => $responseData,
            ], self::fbrErrorPatch('FBR rejection: ' . implode('; ', $fbrResult['errors']))));

            return [
                'status' => $failedStatus,
                'errors' => $fbrResult['errors'],
                'fbr_response' => $responseData,
            ];

        } catch (\Exception $e) {
            // An exception cannot prove IMS did not accept; retain our claim.
            $log->update([
                'status' => 'failed',
                'error_message' => $e->getMessage(),
            ]);
            $transaction->update(array_merge(
                ['fbr_status' => 'verification_pending'],
                self::fbrErrorPatch('FBR outcome clear nahi — IMS evidence verify karke reconciliation karein.')
            ));

            Log::error("FBR POS submission exception for Transaction #{$transaction->id}", [
                'error' => $e->getMessage(),
            ]);

            return [
                'status' => 'verification_pending',
                'errors' => [$e->getMessage()],
            ];
        }
    }
}
