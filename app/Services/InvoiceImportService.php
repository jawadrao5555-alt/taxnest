<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceImportBatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Shared engine for DI bulk invoice import (.xlsx + CSV).
 *
 * Single source of truth for template columns, file parsing, row-level
 * FBR pre-validation and draft-invoice creation. Used by:
 *   - InvoiceImportController (new xlsx/background pipeline)
 *   - CsvImportController      (legacy CSV fallback — same validation)
 *   - ProcessInvoiceImportBatchJob (background draft creation)
 *
 * Design notes (mirrors the proven POS product importer):
 *   - Row caps are enforced BEFORE toArray() so a zip-compressed xlsx with
 *     hundreds of thousands of rows can't OOM shared hosting.
 *   - Code columns (HS, NTN, CNIC, serials) are cleaned back to digit
 *     strings — Excel turns them into floats/scientific notation otherwise.
 */
class InvoiceImportService
{
    /** Hard cap on data rows per file (competitor benchmark: 9,000/batch). */
    public const MAX_ROWS = 10000;

    /**
     * Per-request memo caches for validateRow(). Import files repeat the
     * same handful of HS codes across thousands of rows; without these a
     * 10k-row batch fires ~2 DB queries PER ROW (HS master lookup + SRO
     * suggestion), which risks the PHP time limit on shared hosting.
     * Keys are pure inputs, so within one request the memoized result is
     * identical to a fresh call — validation outcomes are unchanged.
     */
    private array $hsResolveCache = [];
    private array $sroSuggestCache = [];
    private array $refExistsCache = [];

    private ?BranchResolver $branchResolverInstance = null;

    /** Cached once per service instance — see invoicesHaveBranchColumn(). */
    private ?bool $invoicesHaveBranch = null;

    /** Upload size cap in KB (matches route validation). */
    public const MAX_FILE_KB = 10240;

    public const REQUIRED_COLUMNS = [
        'buyer_name',
        'buyer_ntn',
        'buyer_cnic',
        'buyer_address',
        'destination_province',
        'document_type',
        'hs_code',
        'description',
        'quantity',
        'price',
        'tax',
        'schedule_type',
        'tax_rate',
    ];

    /** Optional columns (new in xlsx template; old CSV files without them keep working). */
    public const OPTIONAL_COLUMNS = [
        'mrp',
        'sro_schedule_no',
        'sro_serial_no',
        'reference_invoice_number',
        'source_invoice_number',
        'source_sku', 'source_outlet',
        'source_gross', 'source_discount', 'source_vat', 'source_net',
        'invoice_gross', 'invoice_discount', 'invoice_vat', 'invoice_net',
        'invoice_date',
        'branch',
        'discount',
        'company_invoice_number',
    ];

    /**
     * Fields whose VALUE must be present on every row. A column-mapping must
     * supply either a source column or a fixed default for each of these
     * (the rest may stay blank — validateRow() treats blank as optional/auto).
     */
    public const VALUE_REQUIRED_FIELDS = [
        'buyer_name', 'buyer_address', 'destination_province', 'document_type',
        'hs_code', 'description', 'quantity', 'price', 'tax',
    ];

    public const SMART_SOURCE_FIELDS = ['source_invoice_number', 'invoice_date', 'source_sku', 'source_outlet', 'description', 'quantity', 'source_gross', 'source_discount', 'source_vat', 'source_net', 'invoice_gross', 'invoice_discount', 'invoice_vat', 'invoice_net'];

    /** Columns that must survive as literal digit/code strings. */
    private const CODE_COLUMNS = ['buyer_ntn', 'buyer_cnic', 'hs_code', 'sro_serial_no', 'reference_invoice_number', 'source_invoice_number', 'company_invoice_number'];

    private const NUMERIC_COLUMNS = ['quantity', 'price', 'tax', 'tax_rate', 'mrp'];

    /**
     * Columns holding a calendar date. Excel hands these over as serial
     * numbers (45678), so they need their own cleaner — treating them as text
     * would silently import "45678" as the invoice date.
     */
    private const DATE_COLUMNS = ['invoice_date'];

    public const VALID_PROVINCES = ['Punjab', 'Sindh', 'Khyber Pakhtunkhwa', 'Balochistan', 'Islamabad', 'Azad Kashmir', 'Gilgit-Baltistan', 'FATA'];

    private const PROVINCE_ALIASES = [
        'kpk' => 'Khyber Pakhtunkhwa',
        'kp' => 'Khyber Pakhtunkhwa',
        'nwfp' => 'Khyber Pakhtunkhwa',
        'ict' => 'Islamabad',
        'islamabad capital territory' => 'Islamabad',
        'ajk' => 'Azad Kashmir',
        'azad jammu and kashmir' => 'Azad Kashmir',
        'gb' => 'Gilgit-Baltistan',
        'gilgit baltistan' => 'Gilgit-Baltistan',
    ];

    public const VALID_DOC_TYPES = ['Sale Invoice', 'Credit Note', 'Debit Note'];

    public const VALID_SCHEDULE_TYPES = ['standard', 'reduced', '3rd_schedule', 'exempt', 'zero_rated', 'fed_services', 'services'];

    /**
     * Template sample rows: uploads that still contain these exact rows skip
     * them silently (same convention as the POS product template).
     * Keyed by buyer_name|hs_code|description.
     */
    private const SAMPLE_ROWS = [
        'ABC Trading Co|15179090|Cooking Oil 1L',
        'Fresh Foods (Pvt) Ltd|02023000|Frozen Beef Cuts',
        'City Electronics|85171100|Smart Phone X100',
    ];

    /**
     * Known DMS-export header aliases per template field, normalized via
     * normalizeHeaderKey() (lowercase, non-alphanumerics stripped). Covers the
     * common wording in distributor day-end exports (Voyage, TMX, Salesflo,
     * Centegy, local DMS); suggestMapping()'s fuzzy pass catches near-misses.
     * Deliberately conservative — a wrong auto-suggestion is worse than none.
     */
    private const FIELD_ALIASES = [
        'buyer_name' => ['customername', 'customer', 'partyname', 'party', 'clientname', 'buyername', 'buyer', 'shopname', 'outletname', 'outlet', 'retailername', 'retailer', 'dealername', 'dealer', 'accountname', 'customertitle', 'shiptoparty', 'shiptopartyname', 'storename'],
        'buyer_ntn' => ['ntn', 'ntnno', 'ntnnumber', 'buyerntn', 'customerntn', 'partyntn', 'strn', 'stregno', 'salestaxregno', 'taxregno'],
        'buyer_cnic' => ['cnic', 'cnicno', 'cnicnumber', 'buyercnic', 'customercnic', 'idcardno', 'nicno'],
        'buyer_address' => ['address', 'customeraddress', 'partyaddress', 'buyeraddress', 'shiptoaddress', 'deliveryaddress', 'outletaddress', 'shopaddress', 'address1'],
        'destination_province' => ['province', 'provincename', 'buyerprovince', 'customerprovince', 'destinationprovince', 'state'],
        'document_type' => ['documenttype', 'doctype', 'invoicetype', 'transactiontype', 'billtype'],
        'hs_code' => ['hscode', 'hs', 'hsno', 'hscodeno', 'pctcode', 'pct', 'tariffcode'],
        'description' => ['productname', 'itemname', 'itemdescription', 'productdescription', 'product', 'item', 'skuname', 'materialdescription', 'itemtitle', 'productdetail'],
        'quantity' => ['qty', 'quantitysold', 'saleqty', 'soldqty', 'salesqty', 'units', 'unitssold', 'pcs', 'noofunits', 'totalqty'],
        'price' => ['unitprice', 'rate', 'saleprice', 'salerate', 'tradeprice', 'unitrate', 'priceperunit', 'extaxprice', 'basicprice', 'netrate'],
        'tax' => ['salestax', 'gst', 'gstamount', 'taxamount', 'stamount', 'salestaxamount', 'outputtax', 'gstvalue', 'taxvalue', 'totaltax'],
        'tax_rate' => ['taxrate', 'gstrate', 'strate', 'taxpercent', 'taxpercentage', 'gstpercent', 'salestaxrate'],
        'schedule_type' => ['scheduletype', 'taxschedule'],
        'mrp' => ['mrp', 'retailprice', 'rrp', 'maxretailprice', 'mrpprice'],
        'sro_schedule_no' => ['sro', 'srono', 'sroscheduleno', 'sronumber', 'sroschedule'],
        'sro_serial_no' => ['sroserialno', 'sroserial', 'sroitemserial', 'sroitemserialno'],
        'reference_invoice_number' => ['referenceinvoice', 'refinvoice', 'refinvoiceno', 'referenceinvoiceno'],
        'source_invoice_number' => ['sourceinvoicenumber', 'sourceinvoiceno', 'originalinvoice', 'originalinvoiceno', 'salesinvoiceno', 'salesinvoicenumber', 'billnumber'],
    ];

    /** Short per-field hints for the mapping screen (mirrors the template Help sheet). */
    private const FIELD_HINTS = [
        'buyer_name' => 'Customer / buyer legal name',
        'buyer_ntn' => '7-digit NTN or 13-digit registration (optional)',
        'buyer_cnic' => '13-digit CNIC (optional)',
        'buyer_address' => 'Buyer address',
        'destination_province' => 'Buyer province',
        'document_type' => 'Sale Invoice / Credit Note / Debit Note',
        'hs_code' => '4-12 digit HS code',
        'description' => 'Item description / product name',
        'quantity' => 'Units sold (positive number)',
        'price' => 'Unit price before discount and excluding sales tax',
        'discount' => 'Optional trade discount in PKR for the whole line, up to 2 decimal places',
        'tax' => 'Total sales tax AMOUNT for the row (0 for exempt)',
        'schedule_type' => 'Blank = auto-detected from HS code',
        'tax_rate' => 'Percent, e.g. 18. Blank = derived from tax amount',
        'mrp' => 'Retail price — needed for 3rd Schedule items',
        'sro_schedule_no' => 'SRO / schedule number (auto-filled when known)',
        'sro_serial_no' => 'SRO item serial number (auto-filled when known)',
        'reference_invoice_number' => 'FBR reference invoice — Credit/Debit Notes only',
        'source_invoice_number' => 'Original DMS identifier for grouping and reconciliation only',
        'company_invoice_number' => 'Optional number printed on the sale invoice. Repeat as text on every line of the bill. Blank = automatic.',
        'invoice_date' => 'Actual sale date (YYYY-MM-DD or DD/MM/YYYY). Blank = today',
        'branch' => 'Which branch made the sale — its city or its name. Blank = head office',
    ];

    // ------------------------------------------------------------------
    // Parsing
    // ------------------------------------------------------------------

    /**
     * Parse an uploaded xlsx/xls/csv/txt file into raw template-keyed rows.
     *
     * With $captureHeadersOnMismatch, a file whose headers don't match the
     * template returns ['needs_mapping' => true, 'headers' => [...]] instead
     * of the missing-columns error, so the caller can start the column-mapping
     * flow (DMS day-end exports). Template-matching files are unaffected.
     *
     * @return array{error?: string, needs_mapping?: bool, headers?: array<int,string>, rows?: array<int, array{row:int, data:array<string,string>}>}
     */
    public function parseFile(string $path, string $extension, int $maxRows = self::MAX_ROWS, bool $captureHeadersOnMismatch = false, bool $smart = false): array
    {
        $extension = strtolower($extension);

        try {
            $grid = in_array($extension, ['xlsx', 'xls'], true)
                ? $this->readGridExcel($path, $maxRows)
                : $this->readGridCsv($path, $maxRows);
        } catch (\Throwable $e) {
            Log::warning('Invoice import parse failed: ' . $e->getMessage());
            return ['error' => 'Could not read the file. Please use the downloaded template (.xlsx) or a valid CSV.'];
        }

        if (count($grid) > $maxRows + 1) {
            return ['error' => 'This file has more than ' . number_format($maxRows) . ' data rows. Please split it into smaller files (max ' . number_format($maxRows) . ' rows each).'];
        }

        if (empty($grid)) {
            return ['error' => 'The file is empty.'];
        }

        $header = array_map(fn ($h) => strtolower(trim((string) $h)), $grid[0] ?? []);
        if ($smart && count(array_filter($header)) !== count(array_unique(array_filter($header)))) {
            return ['error' => 'Duplicate source headers require review before Smart DI import.'];
        }
        if (count(array_keys($header, 'discount', true)) > 1) {
            return ['error' => 'The discount column appears more than once. Keep one PKR line discount column.'];
        }
        if (count(array_keys($header, 'company_invoice_number', true)) > 1) {
            return ['error' => 'Keep only one company_invoice_number column.'];
        }
        $missing = array_diff(self::REQUIRED_COLUMNS, $header);
        if (!empty($missing)) {
            if ($captureHeadersOnMismatch) {
                $rawHeaders = [];
                foreach ($grid[0] ?? [] as $h) {
                    $h = trim((string) $h);
                    if ($h !== '' && !in_array($h, $rawHeaders, true)) {
                        $rawHeaders[] = $h;
                    }
                }
                if (!empty($rawHeaders)) {
                    return ['needs_mapping' => true, 'headers' => $rawHeaders];
                }
            }
            return ['error' => 'Missing required columns: ' . implode(', ', $missing)];
        }

        $columnIndexes = [];
        foreach (array_merge(self::REQUIRED_COLUMNS, self::OPTIONAL_COLUMNS) as $col) {
            $idx = array_search($col, $header, true);
            if ($idx !== false) {
                $columnIndexes[$col] = $idx;
            }
        }

        $rows = [];
        $gridCount = count($grid);
        for ($i = 1; $i < $gridCount; $i++) {
            $rowNum = $i + 1; // 1-based, matching what the user sees in Excel
            $raw = $grid[$i];

            $data = [];
            foreach ($columnIndexes as $col => $idx) {
                if ($col === 'company_invoice_number' && isset($raw[$idx]) && !is_string($raw[$idx])) {
                    return ['error' => "Row {$rowNum}: enter the exact company_invoice_number as Text to preserve leading zeros."];
                }
                $data[$col] = $this->cleanCell($col, $raw[$idx] ?? null);
            }

            // Skip fully empty rows.
            if (empty(array_filter($data, fn ($v) => $v !== ''))) {
                continue;
            }

            // Skip untouched template sample rows.
            $sampleKey = ($data['buyer_name'] ?? '') . '|' . ($data['hs_code'] ?? '') . '|' . ($data['description'] ?? '');
            if (in_array($sampleKey, self::SAMPLE_ROWS, true)) {
                continue;
            }

            if ($smart) {
                $data['_source_cells'] = $raw;
                $data['_source_headers'] = $grid[0];
                $data['_source_row'] = $rowNum;
            }
            $rows[] = ['row' => $rowNum, 'data' => $data];
        }

        if (empty($rows)) {
            return ['error' => 'No data rows found in the file (template sample rows are ignored).'];
        }

        return ['rows' => $rows];
    }

    /**
     * Parse a DMS export using a user-built column mapping.
     *
     * @param array<string,string> $columnMap our field => source column header (as shown in the file)
     * @param array<string,string> $defaults  our field => fixed value for every row (fields with NO mapped column)
     * @return array{error?: string, rows?: array<int, array{row:int, data:array<string,string>}>}
     */
    public function parseFileWithMapping(string $path, string $extension, array $columnMap, array $defaults = [], int $maxRows = self::MAX_ROWS, bool $smart = false): array
    {
        $extension = strtolower($extension);

        try {
            $grid = in_array($extension, ['xlsx', 'xls'], true)
                ? $this->readGridExcel($path, $maxRows)
                : $this->readGridCsv($path, $maxRows);
        } catch (\Throwable $e) {
            Log::warning('Invoice import (mapped) parse failed: ' . $e->getMessage());
            return ['error' => 'Could not read the file. Please upload a valid .xlsx or CSV file.'];
        }

        if (count($grid) > $maxRows + 1) {
            return ['error' => 'This file has more than ' . number_format($maxRows) . ' data rows. Please split it into smaller files (max ' . number_format($maxRows) . ' rows each).'];
        }

        if (empty($grid)) {
            return ['error' => 'The file is empty.'];
        }

        $allFields = array_merge(self::REQUIRED_COLUMNS, self::OPTIONAL_COLUMNS);

        // Reject ambiguous mapped headers instead of silently using the first column.
        $headerIndex = [];
        $headerCounts = [];
        foreach ($grid[0] ?? [] as $idx => $h) {
            $key = self::normalizeHeaderKey((string) $h);
            if ($key !== '') {
                $headerCounts[$key] = ($headerCounts[$key] ?? 0) + 1;
            }
            if ($key !== '' && !isset($headerIndex[$key])) {
                $headerIndex[$key] = $idx;
            }
        }
        if (empty($headerIndex)) {
            return ['error' => 'The file has no header row.'];
        }

        // Resolve mapped source columns to indexes (match by name, so a saved
        // preset keeps working even when the DMS reorders columns).
        $columnIndexes = [];
        $notFound = [];
        $mappedSources = [];
        foreach ($columnMap as $field => $source) {
            if (!in_array($field, $allFields, true)) {
                continue;
            }
            $source = trim((string) $source);
            if ($source === '') {
                continue;
            }
            $key = self::normalizeHeaderKey($source);
            if ($key === '' || !isset($headerIndex[$key])) {
                $notFound[$field] = $source;
                continue;
            }
            if (($headerCounts[$key] ?? 0) > 1) {
                return ['error' => "The mapped column '{$source}' has duplicate headers. Rename the duplicate columns and upload again."];
            }
            if (isset($mappedSources[$key])) {
                return ['error' => "The source column '{$source}' is mapped to both {$mappedSources[$key]} and {$field}. Choose a separate column or a fixed value for each field."];
            }
            $mappedSources[$key] = $field;
            $columnIndexes[$field] = $headerIndex[$key];
        }
        if (!empty($notFound)) {
            $parts = [];
            foreach ($notFound as $field => $source) {
                $parts[] = "'{$source}' (mapped to {$field})";
            }
            return ['error' => 'These mapped columns were not found in the file: ' . implode(', ', $parts) . '. Re-check the mapping against this file\'s headers.'];
        }

        // Fixed defaults only apply to fields WITHOUT a mapped column; they go
        // through the same code/number cleaning as cell values.
        $cleanDefaults = [];
        foreach ($defaults as $field => $value) {
            if (!in_array($field, $allFields, true) || isset($columnIndexes[$field])) {
                continue;
            }
            $value = trim((string) $value);
            if ($value === '') {
                continue;
            }
            if ($field === 'company_invoice_number') {
                return ['error' => 'Map company_invoice_number to a column or leave it blank. A fixed number cannot identify individual bills.'];
            }
            $cleanDefaults[$field] = $this->cleanCell($field, $value);
        }

        $missing = [];
        foreach ($smart ? self::SMART_SOURCE_FIELDS : self::VALUE_REQUIRED_FIELDS as $field) {
            if (!isset($columnIndexes[$field]) && ($smart || !isset($cleanDefaults[$field]))) {
                $missing[] = $field;
            }
        }
        if (!empty($missing)) {
            return ['error' => 'These required fields have no mapped column and no fixed value: ' . implode(', ', $missing)];
        }

        $rows = [];
        $gridCount = count($grid);
        for ($i = 1; $i < $gridCount; $i++) {
            $rowNum = $i + 1; // 1-based, matching what the user sees in Excel
            $raw = $grid[$i];

            $data = [];
            $hasMappedValue = false;
            foreach ($columnIndexes as $col => $idx) {
                if ($col === 'company_invoice_number' && isset($raw[$idx]) && !is_string($raw[$idx])) {
                    return ['error' => "Row {$rowNum}: enter the exact company_invoice_number as Text to preserve leading zeros."];
                }
                $data[$col] = $this->cleanCell($col, $raw[$idx] ?? null);
                if ($data[$col] !== '') {
                    $hasMappedValue = true;
                }
            }

            // Empty-row skip must look at MAPPED cells only — fixed defaults
            // would otherwise turn every blank line into a phantom row.
            if (!$hasMappedValue) {
                continue;
            }

            foreach ($cleanDefaults as $col => $value) {
                $data[$col] = $value;
            }
            // Every template key exists so validation/preview see a full row.
            foreach ($allFields as $col) {
                if (!array_key_exists($col, $data)) {
                    $data[$col] = '';
                }
            }

            if ($smart) {
                $data['_source_cells'] = $raw;
                $data['_source_headers'] = $grid[0];
                $data['_source_row'] = $rowNum;
            }
            $rows[] = ['row' => $rowNum, 'data' => $data];
        }

        if (empty($rows)) {
            return ['error' => 'No data rows found in the file.'];
        }

        return ['rows' => $rows];
    }

    /** Header/source-column comparison key: lowercase, non-alphanumerics stripped. */
    public static function normalizeHeaderKey(string $h): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', strtolower(trim($h)));
    }

    /**
     * Auto-suggest a mapping (our field => file header) from alias + fuzzy
     * matching. Each header is used at most once; required fields get first
     * pick. Fuzzy pass is conservative (>= 85% similarity).
     *
     * @param array<int,string> $headers original header strings from the file
     * @return array<string,string>
     */
    public function suggestMapping(array $headers): array
    {
        $normalized = []; // normKey => original header
        foreach ($headers as $h) {
            $key = self::normalizeHeaderKey((string) $h);
            if ($key !== '' && !isset($normalized[$key])) {
                $normalized[$key] = (string) $h;
            }
        }

        $fields = array_merge(self::REQUIRED_COLUMNS, self::OPTIONAL_COLUMNS);
        $suggestions = [];
        $used = [];

        // Pass 1: exact field-name or alias match.
        foreach ($fields as $field) {
            $candidates = array_merge([self::normalizeHeaderKey($field)], self::FIELD_ALIASES[$field] ?? []);
            foreach ($candidates as $cand) {
                if (isset($normalized[$cand]) && !isset($used[$cand])) {
                    $suggestions[$field] = $normalized[$cand];
                    $used[$cand] = true;
                    break;
                }
            }
        }

        // Pass 2: fuzzy match for still-unmapped fields ("Customer Name.", "Qty Sold").
        foreach ($fields as $field) {
            if (isset($suggestions[$field]) || in_array($field, ['discount', 'company_invoice_number'], true)) {
                continue;
            }
            $candidates = array_merge([self::normalizeHeaderKey($field)], self::FIELD_ALIASES[$field] ?? []);
            $bestKey = null;
            $bestScore = 0.0;
            foreach ($normalized as $normKey => $orig) {
                if (isset($used[$normKey])) {
                    continue;
                }
                foreach ($candidates as $cand) {
                    similar_text($cand, (string) $normKey, $pct);
                    if ($pct > $bestScore) {
                        $bestScore = $pct;
                        $bestKey = $normKey;
                    }
                }
            }
            if ($bestKey !== null && $bestScore >= 85.0) {
                $suggestions[$field] = $normalized[$bestKey];
                $used[$bestKey] = true;
            }
        }

        return $suggestions;
    }

    /**
     * Field metadata for the mapping screen: key, whether a value is required
     * on every row, enum options for fixed-value dropdowns, and a short hint.
     *
     * @return array<int, array{key:string, value_required:bool, options?:array, hint:string}>
     */
    public function mappingFieldMeta(): array
    {
        $meta = [];
        foreach (array_merge(self::REQUIRED_COLUMNS, self::OPTIONAL_COLUMNS) as $field) {
            $entry = [
                'key' => $field,
                'value_required' => in_array($field, self::VALUE_REQUIRED_FIELDS, true),
                'hint' => self::FIELD_HINTS[$field] ?? '',
            ];
            if ($field === 'destination_province') {
                $entry['options'] = self::VALID_PROVINCES;
            } elseif ($field === 'document_type') {
                $entry['options'] = self::VALID_DOC_TYPES;
            } elseif ($field === 'schedule_type') {
                $entry['options'] = self::VALID_SCHEDULE_TYPES;
            }
            $meta[] = $entry;
        }
        return $meta;
    }

    /**
     * Task 1238: first few non-empty data rows of a held upload, raw and
     * trimmed — sample context for the AI mapping suggestion (never the
     * whole file).
     *
     * @return array<int, array<int,string>>
     */
    public function sampleRows(string $path, string $extension, int $limit = 5): array
    {
        try {
            $grid = in_array(strtolower($extension), ['xlsx', 'xls'], true)
                ? $this->readGridExcel($path, self::MAX_ROWS)
                : $this->readGridCsv($path, self::MAX_ROWS);
        } catch (\Throwable $e) {
            return [];
        }

        $samples = [];
        $count = count($grid);
        for ($i = 1; $i < $count && count($samples) < $limit; $i++) {
            $cells = array_map(
                fn ($v) => mb_substr(trim((string) ($v ?? '')), 0, 60),
                array_slice((array) $grid[$i], 0, 40)
            );
            if (implode('', $cells) === '') {
                continue;
            }
            $samples[] = $cells;
        }

        return $samples;
    }

    /** Per-cell cleaning shared by the template and mapped parse paths. */
    private function cleanCell(string $col, $value): string
    {
        // An invoice identifier such as 00012.0 or 001E3 is literal text.
        if ($col === 'company_invoice_number' || ($col === 'reference_invoice_number' && is_string($value))) {
            return trim((string) $value);
        }
        if (in_array($col, self::CODE_COLUMNS, true)) {
            return (string) (self::cleanCode($value) ?? '');
        }
        if (in_array($col, self::DATE_COLUMNS, true)) {
            $rawStr = trim((string) ($value ?? ''));
            if ($rawStr === '') {
                return '';
            }
            // Keep the unparseable original so validation can name it back to
            // the user instead of silently blanking their date.
            return self::normalizeDate($value) ?? $rawStr;
        }
        if (in_array($col, self::NUMERIC_COLUMNS, true)) {
            $rawStr = trim((string) ($value ?? ''));
            if ($rawStr === '') {
                return '';
            }
            $cleaned = self::cleanNumber($value);
            // Keep the unparseable original so validation can name it.
            return $cleaned === null ? $rawStr : $this->numberToString($cleaned);
        }
        return trim((string) ($value ?? ''));
    }

    private function readGridExcel(string $path, int $maxRows): array
    {
        $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);
        $sheet = $spreadsheet->getActiveSheet();

        // Row-cap BEFORE materializing the sheet — a small xlsx can hold
        // hundreds of thousands of rows (zip compression); toArray() on that
        // would OOM shared cPanel PHP before any post-parse count check ran.
        if ($sheet->getHighestDataRow() > $maxRows + 1) {
            $spreadsheet->disconnectWorksheets();
            return array_fill(0, $maxRows + 2, []); // triggers the friendly cap error upstream
        }

        $rows = $sheet->toArray(null, true, false, false);
        $spreadsheet->disconnectWorksheets();
        return $rows;
    }

    /**
     * Skip Excel's UTF-8 BOM before parsing, including a quoted first header.
     * A hidden company_invoice_number column would combine unrelated bills.
     *
     * @param resource $handle
     */
    public static function rewindCsvToHeader($handle): void
    {
        rewind($handle);
        if (fread($handle, 3) !== "\xEF\xBB\xBF") {
            rewind($handle);
        }
    }

    private function readGridCsv(string $path, int $maxRows): array
    {
        $handle = fopen($path, 'r');
        if (!$handle) {
            throw new \RuntimeException('Could not open file');
        }

        // Excel (regional settings) sometimes saves CSV with ; or TAB — auto-detect
        // from the header line instead of assuming comma.
        $firstLine = fgets($handle) ?: '';
        $delims = [',' => substr_count($firstLine, ','), ';' => substr_count($firstLine, ';'), "\t" => substr_count($firstLine, "\t")];
        arsort($delims);
        $delim = array_key_first($delims);
        if ($delims[$delim] === 0) {
            $delim = ',';
        }
        self::rewindCsvToHeader($handle);

        $rows = [];
        while (($data = fgetcsv($handle, 0, $delim, '"', '\\')) !== false) {
            $rows[] = $data;
            if (count($rows) > $maxRows + 2) {
                break;
            }
        }
        fclose($handle);
        return $rows;
    }

    /** "Rs 1,200", "1200.50", "16%" → float; anything non-numeric → null. */
    public static function cleanNumber($raw): ?float
    {
        if (is_int($raw) || is_float($raw)) {
            return (float) $raw;
        }
        $s = trim((string) $raw);
        if ($s === '') {
            return null;
        }
        $s = str_ireplace(['rs.', 'rs', 'pkr', '%'], '', $s);
        $s = str_replace([',', ' '], '', $s);
        if (!is_numeric($s)) {
            return null;
        }
        return (float) $s;
    }

    /**
     * Code cleaner: Excel numeric cells arrive as floats (8901234567890.0)
     * and CSV round-trips arrive as scientific notation ("8.90123E+12") — both
     * are restored to plain digit strings. Empty → null.
     */
    /**
     * Turn whatever a spreadsheet hands us into a Y-m-d string, or null if it
     * is not a date at all.
     *
     * Excel stores dates as serial numbers, and Pakistani DMS exports write
     * D/M/Y far more often than M/D/Y — so ambiguous slash dates are read
     * day-first, matching what the user typed.
     */
    public static function normalizeDate($raw): ?string
    {
        if ($raw instanceof \DateTimeInterface) {
            return $raw->format('Y-m-d');
        }

        $value = trim((string) ($raw ?? ''));
        if ($value === '') {
            return null;
        }

        // Excel/LibreOffice serial number (1900-based). 60 ~= 1900-02-28,
        // 2958465 = 9999-12-31 — anything outside that is not a date serial.
        if (preg_match('/^\d+(\.\d+)?$/', $value)) {
            $serial = (float) $value;
            if ($serial >= 60 && $serial <= 2958465) {
                try {
                    return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($serial)->format('Y-m-d');
                } catch (\Throwable $e) {
                    return null;
                }
            }

            return null;
        }

        $value = str_replace(['.', '\\'], ['-', '/'], $value);

        $formats = [
            'Y-m-d', 'Y/m/d', 'd/m/Y', 'd-m-Y', 'd/m/y', 'd-m-y',
            'j/n/Y', 'j-n-Y', 'd-M-Y', 'j-M-Y', 'd M Y', 'j M Y',
            'M d, Y', 'd-M-y', 'Y-m-d H:i:s', 'd/m/Y H:i', 'd/m/Y H:i:s',
        ];

        foreach ($formats as $format) {
            $parsed = \DateTime::createFromFormat('!' . $format, $value);
            $errors = \DateTime::getLastErrors();
            $failed = is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0);
            if ($parsed instanceof \DateTime && !$failed) {
                $year = (int) $parsed->format('Y');
                if ($year >= 1990 && $year <= 2100) {
                    return $parsed->format('Y-m-d');
                }
            }
        }

        return null;
    }

    public static function cleanCode($raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        if (is_int($raw) || is_float($raw)) {
            return sprintf('%.0f', (float) $raw);
        }
        $s = trim((string) $raw);
        if ($s === '') {
            return null;
        }
        if (preg_match('/^\d+(\.\d+)?E\+?\d+$/i', $s)) {
            return sprintf('%.0f', (float) $s);
        }
        if (preg_match('/^\d+\.0+$/', $s)) {
            return preg_replace('/\.0+$/', '', $s);
        }
        return $s;
    }

    private function numberToString(float $n): string
    {
        $s = rtrim(rtrim(number_format($n, 4, '.', ''), '0'), '.');
        return $s === '' || $s === '-' ? '0' : $s;
    }

    // ------------------------------------------------------------------
    // Validation (shared by xlsx + CSV paths)
    // ------------------------------------------------------------------

    /**
     * Validate parsed rows and normalize their data in place.
     *
     * @param array<int, array{row:int, data:array}> $parsedRows
     * @return array{rows: array<int, array{row:int, data:array, valid:bool, errors:array}>, total:int, valid_count:int, error_count:int}
     */
    public function validateRows(array $parsedRows, Company $company): array
    {
        $standardTaxRate = $company->getStandardTaxRateValue() ?? 18.0;

        $rows = [];
        foreach ($parsedRows as $parsed) {
            // Pre-flagged rows (e.g. CSV column-count mismatch) pass through untouched.
            if (!empty($parsed['errors'])) {
                $rows[] = [
                    'row' => $parsed['row'],
                    'data' => $parsed['data'],
                    'valid' => false,
                    'errors' => array_values($parsed['errors']),
                ];
                continue;
            }

            $data = $parsed['data'];
            $errors = $this->validateRow($data, $company, $standardTaxRate);
            $rows[] = [
                'row' => $parsed['row'],
                'data' => $data,
                'valid' => empty($errors),
                'errors' => $errors,
            ];
        }

        // Group-level rule: FBR allows ONE schedule type per invoice. Rows for the
        // same buyer+document group must agree, otherwise submit would be blocked.
        $groups = [];
        foreach ($rows as $idx => $row) {
            if (!$row['valid']) {
                continue;
            }
            $groups[$this->groupKey($row['data'])][] = $idx;
        }
        foreach ($groups as $indexes) {
            $schedules = [];
            foreach ($indexes as $idx) {
                $schedules[$rows[$idx]['data']['schedule_type'] ?? 'standard'] = true;
            }
            if (count($schedules) > 1) {
                $buyer = $rows[$indexes[0]]['data']['buyer_name'] ?? '';
                $msg = "Mixed schedule types (" . implode(', ', array_keys($schedules)) . ") for buyer '{$buyer}' — FBR allows one schedule type per invoice. Use the same schedule_type for this buyer or split into different buyers.";
                foreach ($indexes as $idx) {
                    $rows[$idx]['valid'] = false;
                    $rows[$idx]['errors'][] = $msg;
                }
            }
        }

        // The job creates drafts from valid rows only. Never silently drop an
        // invalid line or create the first half of a conflicting numbered bill.
        $bills = [];
        foreach ($rows as $idx => $row) {
            $number = trim((string) ($row['data']['company_invoice_number'] ?? ''));
            if ($number !== '') {
                $sequence = InvoiceNumberingService::sequenceOf($number);
                $bills[$sequence === null ? strtoupper($number) : InvoiceNumberingService::format($sequence)][] = $idx;
            }
        }
        foreach ($bills as $indexes) {
            $key = $this->groupKey($rows[$indexes[0]]['data']);
            foreach ($indexes as $idx) {
                if (!$rows[$idx]['valid'] || $this->groupKey($rows[$idx]['data']) !== $key) {
                    foreach ($indexes as $line) {
                        $rows[$line]['valid'] = false;
                        $rows[$line]['errors'][] = 'Check all lines for this company invoice number. Resolve errors and use consistent buyer, date and branch details.';
                    }
                    break;
                }
            }
        }

        $validCount = count(array_filter($rows, fn ($r) => $r['valid']));

        return [
            'rows' => $rows,
            'total' => count($rows),
            'valid_count' => $validCount,
            'error_count' => count($rows) - $validCount,
        ];
    }

    /** Rows for the same buyer + document type (+ reference) merge into one invoice. */
    public function groupKey(array $data): string
    {
        // invoice_date is part of the key: the same buyer on two different
        // days is two invoices, not one merged draft on one of the dates.
        //
        // The branch is part of it for the same reason: one distributor selling
        // to the same buyer from two cities must get one invoice per branch,
        // each carrying its own branch name — not a single merged draft filed
        // under whichever branch happened to come first.
        if (!empty($data['_source_fingerprint'])) {
            return 'smart:' . $data['_source_fingerprint'];
        }
        if (($data['company_invoice_number'] ?? '') !== '') {
            return 'company:' . json_encode([
                $data['company_invoice_number'], $data['buyer_name'] ?? '', $data['buyer_ntn'] ?? '',
                $data['buyer_cnic'] ?? '', $data['buyer_address'] ?? '', $data['destination_province'] ?? '',
                $data['document_type'] ?? 'Sale Invoice', $data['invoice_date'] ?? '',
                $data['_branch_id'] ?? '', $data['source_invoice_number'] ?? '',
            ], JSON_THROW_ON_ERROR);
        }
        return ($data['buyer_name'] ?? '') . '|' . ($data['buyer_ntn'] ?? '') . '|'
            . ($data['document_type'] ?? 'Sale Invoice') . '|' . ($data['reference_invoice_number'] ?? '')
            . '|' . ($data['invoice_date'] ?? '')
            . '|' . ($data['_branch_id'] ?? '')
            . '|' . ($data['source_invoice_number'] ?? '');
    }

    /**
     * Validate ONE row against the same rules FBR enforces at submit time.
     * Normalizes + resolves data in place (enums, codes, SRO/serial/MRP,
     * pct_code/UOM stashed under _-prefixed keys for creation).
     *
     * @return array<string> error messages (empty = valid)
     */
    public function validateRow(array &$data, Company $company, float $standardTaxRate = 18.0): array
    {
        $errors = [];

        // Restore Excel/CSV-mangled codes (floats, scientific notation) before
        // validating — the legacy CSV path reaches here without parseFile().
        foreach (self::CODE_COLUMNS as $codeCol) {
            if (array_key_exists($codeCol, $data)) {
                $data[$codeCol] = $this->cleanCell($codeCol, $data[$codeCol]);
            }
        }

        // --- Buyer fields ---
        $buyerName = trim((string) ($data['buyer_name'] ?? ''));
        if ($buyerName === '') {
            $errors[] = 'buyer_name is required';
        } elseif (mb_strlen($buyerName) > 255) {
            $errors[] = 'buyer_name must be 255 characters or less';
        }

        $buyerAddress = trim((string) ($data['buyer_address'] ?? ''));
        if ($buyerAddress === '') {
            $errors[] = 'buyer_address is required';
        } elseif (mb_strlen($buyerAddress) > 500) {
            $errors[] = 'buyer_address must be 500 characters or less';
        }

        $ntnRaw = trim((string) ($data['buyer_ntn'] ?? ''));
        if ($ntnRaw !== '') {
            $ntnDigits = preg_replace('/[^0-9]/', '', $ntnRaw);
            if (!in_array(strlen($ntnDigits), [7, 13], true)) {
                $errors[] = "buyer_ntn must be 7 digits (NTN) or 13 digits (CNIC-style registration) — got '{$ntnRaw}'";
            } else {
                $data['buyer_ntn'] = $ntnDigits;
            }
        }

        $cnicRaw = trim((string) ($data['buyer_cnic'] ?? ''));
        if ($cnicRaw !== '') {
            $cnicDigits = preg_replace('/[^0-9]/', '', $cnicRaw);
            if (strlen($cnicDigits) !== 13) {
                $errors[] = "buyer_cnic must be 13 digits — got '{$cnicRaw}'";
            } else {
                $data['buyer_cnic'] = $cnicDigits;
            }
        }

        // --- Province ---
        $provinceRaw = trim((string) ($data['destination_province'] ?? ''));
        if ($provinceRaw === '') {
            $errors[] = 'destination_province is required';
        } else {
            $canonical = $this->normalizeProvince($provinceRaw);
            if ($canonical === null) {
                $errors[] = 'Invalid destination_province. Must be one of: ' . implode(', ', self::VALID_PROVINCES);
            } else {
                $data['destination_province'] = $canonical;
            }
        }

        // --- Invoice date (optional; blank = created today) ---
        if (array_key_exists('invoice_date', $data)) {
            $dateRaw = trim((string) ($data['invoice_date'] ?? ''));
            if ($dateRaw === '') {
                $data['invoice_date'] = '';
            } else {
                $normalized = self::normalizeDate($dateRaw);
                if ($normalized === null) {
                    $errors[] = "invoice_date could not be read — got '{$dateRaw}'. Use YYYY-MM-DD (e.g. 2026-08-15) or DD/MM/YYYY.";
                } elseif ($normalized > now()->toDateString()) {
                    $errors[] = "invoice_date is in the future ({$normalized}). FBR does not accept future-dated invoices.";
                } else {
                    $data['invoice_date'] = $normalized;
                }
            }
        }

        // --- Branch (optional; blank = head office) ---
        //
        // A distributor working in two cities trades under a different name in
        // each. The sheet carries the city, and the branch is resolved from it
        // here so the cashier never has to fill a branch id by hand. Matching
        // is deliberately forgiving: branch name OR city, case-insensitive.
        if (array_key_exists('branch', $data)) {
            $branchRaw = trim((string) ($data['branch'] ?? ''));
            $lookup = $this->branchLookup($company);

            if ($branchRaw === '') {
                // Blank means "the head office". Guessing at the lowest-id
                // branch instead would silently bill under another city's
                // trading name — the exact mistake this column exists to stop.
                if ($lookup === []) {
                    $data['_branch_id'] = null;
                } else {
                    $headId = $this->headOfficeBranchId($company);
                    if ($headId === null) {
                        $errors[] = 'branch is blank but no branch is marked as the head office, so there is nothing to fall back to. Either fill the branch column or tick "Head Office" on one branch.';
                    }
                    $data['_branch_id'] = $headId;
                }
            } elseif ($lookup === []) {
                $errors[] = "branch '{$branchRaw}' cannot be used — this company has no branches yet. Add them under Branches first.";
                $data['_branch_id'] = null;
            } else {
                $hit = $lookup[self::normalizeBranchKey($branchRaw)] ?? null;
                if ($hit === false) {
                    $errors[] = "branch '{$branchRaw}' matches more than one branch. Put the exact branch name in the column instead of the city.";
                    $data['_branch_id'] = null;
                } elseif ($hit === null) {
                    $errors[] = "branch '{$branchRaw}' did not match any branch. Use the branch name or its city — available: " . $this->branchChoices($company) . '.';
                    $data['_branch_id'] = null;
                } else {
                    $data['_branch_id'] = $hit;
                }
            }
        }

        // --- Document type ---
        $docRaw = trim((string) ($data['document_type'] ?? ''));
        $docType = null;
        if ($docRaw === '') {
            $errors[] = 'document_type is required';
        } else {
            foreach (self::VALID_DOC_TYPES as $valid) {
                if (strcasecmp(preg_replace('/\s+/', ' ', $docRaw), $valid) === 0) {
                    $docType = $valid;
                    break;
                }
            }
            if ($docType === null) {
                $errors[] = 'Invalid document_type. Must be one of: ' . implode(', ', self::VALID_DOC_TYPES);
            } else {
                $data['document_type'] = $docType;
            }
        }

        $numberError = InvoiceNumberingService::companyNumberError($data['company_invoice_number'] ?? null, $docType ?? '');
        if ($numberError !== null) {
            $errors[] = $numberError;
        }

        // --- Description ---
        $description = trim((string) ($data['description'] ?? ''));
        if ($description === '') {
            $errors[] = 'description is required';
        } elseif (mb_strlen($description) > 255) {
            $errors[] = 'description must be 255 characters or less';
        }

        // Smart Source price already reflects the verified source discount.
        if (!empty($data['_smart_source_system'])) {
            unset($data['discount']);
        }

        // --- Numbers ---
        $quantity = self::cleanNumber($data['quantity'] ?? '');
        if ($quantity === null || $quantity <= 0) {
            $errors[] = 'quantity must be a positive number';
        } else {
            $data['quantity'] = $this->numberToString($quantity);
        }

        $price = self::cleanNumber($data['price'] ?? '');
        if ($price === null || $price < 0) {
            $errors[] = 'price must be a number (0 or more)';
        } else {
            $data['price'] = $this->numberToString($price);
        }

        $discountCents = 0;
        if (trim((string) ($data['discount'] ?? '')) !== '') {
            try {
                $discountCents = InvoiceImportMoney::cents($data['discount']);
                $data['discount'] = InvoiceImportMoney::decimal($discountCents);
            } catch (\InvalidArgumentException) {
                $errors[] = 'discount must be a PKR amount for the whole line with at most two decimal places';
            }
        }

        $tax = self::cleanNumber($data['tax'] ?? '');
        if ($tax === null || $tax < 0) {
            $errors[] = 'tax must be a number — the total sales tax AMOUNT in rupees for this row (use 0 for no tax)';
        } else {
            $data['tax'] = $this->numberToString($tax);
        }

        $taxRateGiven = trim((string) ($data['tax_rate'] ?? '')) !== '';
        $taxRate = null;
        if ($taxRateGiven) {
            $taxRate = self::cleanNumber($data['tax_rate']);
            if ($taxRate === null || $taxRate < 0 || $taxRate > 100) {
                $errors[] = 'tax_rate must be a number between 0 and 100';
                $taxRate = null;
                $taxRateGiven = false;
            }
        }

        $mrpGiven = trim((string) ($data['mrp'] ?? '')) !== '';
        $mrp = null;
        if ($mrpGiven) {
            $mrp = self::cleanNumber($data['mrp']);
            if ($mrp === null || $mrp <= 0) {
                $errors[] = 'mrp (retail price) must be a positive number when provided';
                $mrp = null;
            } else {
                $data['mrp'] = $this->numberToString($mrp);
            }
        }

        // --- Schedule type ---
        $scheduleRaw = strtolower(str_replace([' ', '-'], '_', trim((string) ($data['schedule_type'] ?? ''))));
        $scheduleType = null;
        if ($scheduleRaw !== '') {
            if (!in_array($scheduleRaw, self::VALID_SCHEDULE_TYPES, true)) {
                $errors[] = 'Invalid schedule_type. Must be one of: ' . implode(', ', self::VALID_SCHEDULE_TYPES);
            } else {
                $scheduleType = $scheduleRaw;
            }
        }

        // --- HS code + resolution against the HS master ---
        $hsRaw = trim((string) ($data['hs_code'] ?? ''));
        $hsResolved = null;
        if ($hsRaw === '') {
            $errors[] = 'hs_code is required';
        } else {
            $hsDigits = preg_replace('/[^0-9]/', '', $hsRaw);
            $len = strlen($hsDigits);
            if ($len < 4 || $len > 12) {
                $errors[] = "hs_code must be 4-12 digits — got '{$hsRaw}'";
            } else {
                $data['hs_code'] = $hsDigits;
                // companyId deliberately null here: validation must not spam the
                // unmapped-HS log; creation resolves again with real context.
                $hsKey = $hsDigits . '|' . $standardTaxRate;
                $hsResolved = $this->hsResolveCache[$hsKey]
                    ??= GlobalHsService::resolveForInvoiceItem($hsDigits, $standardTaxRate, null, null);
                if (!empty($hsResolved['found'])) {
                    $data['_pct_code'] = $hsResolved['pct_code'] ?? null;
                    $data['_default_uom'] = $hsResolved['default_uom'] ?? null;
                    if ($scheduleType === null && !empty($hsResolved['schedule_type'])
                        && in_array($hsResolved['schedule_type'], self::VALID_SCHEDULE_TYPES, true)) {
                        $scheduleType = $hsResolved['schedule_type'];
                    }
                }
            }
        }

        $scheduleType = $scheduleType ?? 'standard';
        $data['schedule_type'] = $scheduleType;
        $data['_sale_type'] = ScheduleEngine::mapSaleType($scheduleType);
        if ($discountCents !== 0 && $quantity !== null && $price !== null) {
            $errors = array_merge($errors, DiInvoiceMath::discountErrors($data, $docType));
        }

        // --- Tax rate: given, derived from amount, or schedule default ---
        $subtotal = ($quantity !== null && $price !== null) ? $quantity * $price : 0.0;
        $netSubtotal = $discountCents > 0 ? DiInvoiceMath::line($data)['valueSalesExcludingST'] : $subtotal;
        // Match the deployed DI monetary policy: third-schedule sales value
        // remains the transaction amount, but VAT is based on retail MRP.
        // Preserve legacy missing-MRP fallback to unit price; Smart review
        // separately requires an evidence-backed explicit MRP.
        $taxBase = $scheduleType === '3rd_schedule' && $quantity !== null
            ? $quantity * ($mrp ?? $price ?? 0.0) : $netSubtotal;
        if ($discountCents > 0 && $scheduleType === '3rd_schedule' && $mrp === null) {
            $errors[] = 'An explicit MRP (retail price) is required for discounted Third Schedule lines.';
        }
        if ($taxRate === null) {
            if ($tax !== null && $taxBase > 0) {
                $taxRate = round(($tax / $taxBase) * 100, 2);
            } else {
                $taxRate = $scheduleType === 'standard' ? $standardTaxRate : ScheduleEngine::getTaxRate($scheduleType, $company->province ?? null);
            }
        }
        $data['tax_rate'] = $this->numberToString($taxRate);

        // --- FBR rules: exempt / zero-rated must carry zero tax ---
        if (in_array($scheduleType, ['exempt', 'zero_rated'], true)) {
            $label = $scheduleType === 'exempt' ? 'Exempt' : 'Zero Rated';
            if ($tax !== null && $tax != 0.0) {
                $errors[] = "{$label} items must have tax = 0 (got {$data['tax']})";
            }
            if ($taxRate != 0.0) {
                $errors[] = "{$label} items must have tax_rate = 0 (got {$data['tax_rate']})";
            }
        } elseif (($taxRateGiven || $discountCents > 0) && $tax !== null && $taxBase > 0) {
            // Consistency: FBR item payloads are built from tax_rate; the header
            // totals come from the tax amount. A mismatch means Excel formula errors.
            $expected = $discountCents > 0
                ? DiInvoiceMath::line($data)['salesTaxApplicable']
                : round($taxBase * $taxRate / 100, 2);
            $tolerance = $discountCents > 0 ? 0.005 : max(1.0, $expected * 0.01);
            if (abs($tax - $expected) > $tolerance) {
                $baseLabel = $scheduleType === '3rd_schedule' ? 'quantity x MRP' : 'quantity x price';
                if ($discountCents > 0 && $scheduleType !== '3rd_schedule') {
                    $baseLabel .= ' less discount';
                }
                $errors[] = "tax ({$data['tax']}) does not match tax_rate {$data['tax_rate']}% of {$baseLabel} (expected ~" . number_format($expected, 2, '.', '') . ')';
            }
        }

        // --- Credit/Debit notes need a resolvable reference invoice ---
        if (in_array($docType, ['Credit Note', 'Debit Note'], true)) {
            $ref = trim((string) ($data['reference_invoice_number'] ?? ''));
            if ($ref === '') {
                $errors[] = "{$docType} rows need reference_invoice_number (the original invoice being adjusted) — FBR rejects notes without it";
            } else {
                $refKey = $company->id . '|' . $ref;
                $exists = $this->refExistsCache[$refKey]
                    ??= Invoice::withoutGlobalScopes()
                        ->where('company_id', $company->id)
                        ->where(function ($q) use ($ref) {
                            $q->where('fbr_invoice_number', $ref)
                              ->orWhere('internal_invoice_number', $ref)
                              ->orWhere('invoice_number', $ref);
                        })
                        ->exists();
                if (!$exists) {
                    $errors[] = "reference_invoice_number '{$ref}' not found in your invoices";
                }
            }
        } else {
            $data['reference_invoice_number'] = '';
        }

        // --- SRO / serial / MRP requirements (what blocks FBR submission) ---
        $rules = ScheduleEngine::resolveValidationRules($scheduleType, $taxRate, $standardTaxRate);
        $sro = trim((string) ($data['sro_schedule_no'] ?? ''));
        $serial = trim((string) ($data['sro_serial_no'] ?? ''));

        if ((!empty($rules['requires_sro']) && $sro === '') || (!empty($rules['requires_serial']) && $serial === '')) {
            $suggestion = null;
            if (!empty($data['hs_code'])) {
                $sroKey = $data['hs_code'] . '|' . $scheduleType . '|' . $taxRate . '|' . $standardTaxRate;
                if (array_key_exists($sroKey, $this->sroSuggestCache)) {
                    $suggestion = $this->sroSuggestCache[$sroKey];
                } else {
                    try {
                        $suggestion = GlobalHsService::suggestSro($data['hs_code'], $scheduleType, $taxRate, $standardTaxRate);
                    } catch (\Throwable $e) {
                        Log::warning('Import SRO suggestion failed: ' . $e->getMessage());
                    }
                    $this->sroSuggestCache[$sroKey] = $suggestion;
                }
            }
            if ($sro === '' && !empty($suggestion['sro'])) {
                $sro = (string) $suggestion['sro'];
            }
            if ($serial === '' && !empty($suggestion['serial'])) {
                $serial = (string) $suggestion['serial'];
            }
        }

        if (!empty($rules['requires_mrp']) && $mrp === null && $price !== null && $price > 0) {
            // Same fallback FBR payloads use: retail price defaults to unit price.
            $mrp = $price;
        }

        $config = ScheduleEngine::getScheduleConfig($scheduleType);
        if (!empty($rules['requires_sro']) && $sro === '') {
            $errors[] = "SRO Schedule No is required for {$config['label']} — add a sro_schedule_no column value";
        }
        if (!empty($rules['requires_serial']) && $serial === '') {
            $errors[] = "SRO Item Serial No is required for {$config['label']} — add a sro_serial_no column value";
        }
        if (!empty($rules['requires_mrp']) && ($mrp === null || $mrp <= 0)) {
            $errors[] = "MRP (retail price) is required for {$config['label']} — add a mrp column value";
        }

        $data['sro_schedule_no'] = $sro;
        $data['sro_serial_no'] = $serial;
        $data['mrp'] = $mrp !== null ? $this->numberToString($mrp) : '';

        return $errors;
    }

    /**
     * Har branch ke naam AUR city ka ek lookup — dono se branch mil jaye.
     *
     * Jahan do branches ek hi lafz par aa jayen wahan `false` rakha jata hai
     * (yani "mubham"), taake row chupchap ghalat branch par na chali jaye.
     * Naam ko city par tarjeeh hai kyunki naam ziyada makhsoos hai.
     *
     * @return array<string, int|false>
     */
    private function branchLookup(Company $company): array
    {
        return $this->branchResolver()->branchLookup($company);
    }

    /**
     * The branch explicitly marked Head Office — khali branch column ke liye.
     *
     * Deliberately returns null rather than falling back to the first branch:
     * an unflagged company must be told to fix its setup, not have a city
     * picked for it.
     */
    private function headOfficeBranchId(Company $company): ?int
    {
        return $this->branchResolver()->headOfficeBranchId($company);
    }

    /** Ghalti ke paighaam mein dikhane ke liye: kaun kaun si branch chal sakti hai. */
    private function branchChoices(Company $company): string
    {
        return $this->branchResolver()->branchChoices($company);
    }

    /** Naam/city ka moqabla karne ke liye ek hi shakal. */
    private static function normalizeBranchKey(string $raw): string
    {
        return (new BranchResolver())->normalizeBranchKey($raw);
    }

    /** Purana database jis mein invoices.branch_id na ho — import phir bhi chale. */
    private function invoicesHaveBranchColumn(): bool
    {
        return $this->invoicesHaveBranch ??= Schema::hasColumn('invoices', 'branch_id');
    }

    /** Isi tarah branches table bhi har database mein maujood nahi hoti. */
    private function branchesTableExists(): bool
    {
        return $this->branchResolver()->branchesTableExists();
    }

    private function branchResolver(): BranchResolver
    {
        return $this->branchResolverInstance ??= new BranchResolver();
    }

    public function normalizeProvince(string $raw): ?string
    {
        $needle = strtolower(trim($raw));
        foreach (self::VALID_PROVINCES as $province) {
            if (strcasecmp($needle, $province) === 0) {
                return $province;
            }
        }
        return self::PROVINCE_ALIASES[$needle] ?? null;
    }

    // ------------------------------------------------------------------
    // Draft creation (used by the background job; grouping mirrors CSV path)
    // ------------------------------------------------------------------

    /**
     * Create draft invoices from validated rows, one invoice per buyer group.
     * Each group commits in its own transaction so one bad group never rolls
     * back the whole batch.
     *
     * @param array<int, array{row:int, data:array}> $validRows
     * @param callable|null $onProgress fn(int $processedRows, int $created, int $failedRows)
     * @return array{created: array, row_errors: array, created_count:int, failed_rows:int, processed_rows:int}
     */
    public function createDraftsFromRows(
        array $validRows,
        Company $company,
        ?int $userId,
        string $source = 'bulk_import',
        ?int $maxInvoices = null,
        ?callable $onProgress = null,
        ?int $importBatchId = null
    ): array {
        // Batch review fetches "every draft this batch produced" — without the
        // stamp an Excel batch is unreviewable (result_json caps at 300).
        $stampBatch = $importBatchId !== null && Schema::hasColumn('invoices', 'import_batch_id');

        $standardTaxRate = $company->getStandardTaxRateValue() ?? 18.0;

        $grouped = [];
        $reserved = [];
        foreach ($validRows as $entry) {
            $sequence = InvoiceNumberingService::sequenceOf($entry['data']['company_invoice_number'] ?? null);
            if ($sequence !== null) {
                $reserved[$sequence] = true;
            }
            $grouped[$this->groupKey($entry['data'])][] = $entry;
        }

        $created = [];
        $newCreatedCount = 0;
        $rowErrors = [];
        $processedRows = 0;
        $failedRows = 0;

        foreach ($grouped as $entries) {
            $rowNums = array_map(fn ($e) => $e['row'], $entries);
            $first = $entries[0]['data'];

            $alreadyPresent = !empty($first['_smart_source_system']) && \App\Models\InvoiceImportSourceReceipt::where('company_id', $company->id)
                ->where('import_batch_id', $importBatchId)->where('fingerprint', $first['_source_fingerprint'])->exists();
            if ($maxInvoices !== null && $newCreatedCount >= $maxInvoices && !$alreadyPresent) {
                foreach ($rowNums as $rowNum) {
                    $rowErrors[] = ['row' => $rowNum, 'errors' => ['Invoice limit reached — plan allows ' . $maxInvoices . ' more invoice(s); this buyer was skipped. Upgrade your plan or import fewer buyers.']];
                }
                $processedRows += count($entries);
                $failedRows += count($entries);
                if ($onProgress) {
                    $onProgress($processedRows, count($created), $failedRows);
                }
                continue;
            }

            try {
                $invoice = DB::transaction(function () use ($entries, $first, $company, $userId, $source, $standardTaxRate, $importBatchId, $stampBatch, $reserved) {
                    $receipt = null;
                    if (!empty($first['_smart_source_system'])) {
                        $batch = InvoiceImportBatch::where('company_id', $company->id)->whereKey($importBatchId)->first();
                        if (!$batch || !$batch->approved_at || !$batch->approved_by || !hash_equals((string) ($batch->smart_review['approved_hash'] ?? ''), hash('sha256', (string) $batch->rows_json))) {
                            throw new \RuntimeException('Smart import requires explicit reviewed batch approval.');
                        }
                        $audit = array_values(array_filter($batch->rowsArray(), fn ($r) => ($r['source_fingerprint'] ?? null) === $first['_source_fingerprint']));
                        $approvedEntries = array_values(array_filter($audit, fn ($r) => !empty($r['valid'])));
                        if ($approvedEntries !== $entries) {
                            throw new \RuntimeException('Draft rows do not match the approved source invoice snapshot.');
                        }
                        $hash = hash('sha256', json_encode($audit, JSON_THROW_ON_ERROR));
                        $receipt = \App\Models\InvoiceImportSourceReceipt::where('fingerprint', $first['_source_fingerprint'])->lockForUpdate()->first();
                        if ($receipt) {
                            if ((int) $receipt->company_id !== (int) $company->id || (int) $receipt->import_batch_id !== (int) $importBatchId || $receipt->content_hash !== $hash) {
                                throw new \RuntimeException('Duplicate source invoice belongs to an existing import.');
                            }
                            $existing = Invoice::where('company_id', $company->id)->find($receipt->invoice_id);
                            if (!$existing) {
                                throw new \RuntimeException('Existing source receipt has no invoice; manual recovery required.');
                            }
                            return $existing; // Immutable: never rewrite a submitted/locked invoice.
                        }
                        $receipt = \App\Models\InvoiceImportSourceReceipt::create([
                            'company_id' => $company->id, 'source_system' => $first['_smart_source_system'],
                            'source_invoice_number' => $first['source_invoice_number'], 'supply_date' => $first['invoice_date'],
                            'fingerprint' => $first['_source_fingerprint'], 'content_hash' => $hash,
                            'import_batch_id' => $importBatchId, 'audit' => $audit,
                        ]); // UNIQUE fingerprint + draft + audit commit or roll back together.
                    }
                    $buyerNtn = $first['buyer_ntn'] ?: null;
                    $buyerCnic = $first['buyer_cnic'] ?: null;
                    $buyerRegType = $first['_buyer_registration_type'] ?? \App\Http\Controllers\InvoiceController::detectBuyerRegistrationType($buyerNtn, $buyerCnic);

                    $totals = DiInvoiceMath::totals(array_column($entries, 'data'));
                    $totalValueExcludingST = $totals['value'];
                    $totalSalesTax = $totals['tax'];
                    $totalAmount = $totals['amount'];

                    $numbers = InvoiceNumberingService::allocate(
                        $company->id, $first['company_invoice_number'] ?? null, $first['document_type'] ?: 'Sale Invoice', $reserved
                    );

                    $invoice = Invoice::create([
                        'company_id' => $company->id,
                        ...$numbers,
                        'buyer_name' => $first['buyer_name'],
                        'buyer_ntn' => $buyerNtn,
                        'buyer_cnic' => $buyerCnic,
                        'buyer_address' => $first['buyer_address'],
                        'buyer_registration_type' => $buyerRegType,
                        'total_amount' => $totalAmount,
                        'total_value_excluding_st' => round($totalValueExcludingST, 2),
                        'total_sales_tax' => round($totalSalesTax, 2),
                        'wht_rate' => 0,
                        'wht_amount' => 0,
                        'net_receivable' => $totalAmount,
                        'status' => 'draft',
                        'fbr_status' => null,
                        'document_type' => $first['document_type'] ?: 'Sale Invoice',
                        'reference_invoice_number' => $first['reference_invoice_number'] ?: null,
                        'destination_province' => $first['destination_province'],
                        'supplier_province' => $company->province ?? null,
                        // The sale's OWN date drives every report and the FBR
                        // payload — falling back to today would file back-dated
                        // sales under the upload date.
                        'invoice_date' => ($first['invoice_date'] ?? '') !== ''
                            ? $first['invoice_date']
                            : now()->toDateString(),
                    ] + ($stampBatch ? ['import_batch_id' => $importBatchId] : [])
                      // Resolved from the sheet's city/branch column by
                      // validateRow(); NULL when the company has no branches.
                      // Guarded because a database that predates the branch
                      // column must still be able to import.
                      + ($this->invoicesHaveBranchColumn() ? ['branch_id' => $first['_branch_id'] ?? null] : []));

                    foreach ($entries as $entry) {
                        $item = $entry['data'];
                        $scheduleType = $item['schedule_type'] ?: 'standard';

                        $pctCode = $item['_pct_code'] ?? null;
                        $defaultUom = $item['_default_uom'] ?? null;
                        if ($pctCode === null || $defaultUom === null) {
                            // Re-resolve with real context (also logs unmapped HS codes).
                            $hsResolved = GlobalHsService::resolveForInvoiceItem(
                                $item['hs_code'], $standardTaxRate, $company->id, $invoice->id
                            );
                            $pctCode = $pctCode ?? ($hsResolved['pct_code'] ?? null);
                            $defaultUom = $defaultUom ?? ($hsResolved['default_uom'] ?? null);
                        }

                        InvoiceItem::create([
                            'invoice_id' => $invoice->id,
                            'hs_code' => $item['hs_code'],
                            'schedule_type' => $scheduleType,
                            'pct_code' => $pctCode,
                            'tax_rate' => floatval($item['tax_rate'] !== '' ? $item['tax_rate'] : ScheduleEngine::getTaxRate($scheduleType, $company->province ?? null)),
                            'sro_schedule_no' => $item['sro_schedule_no'] !== '' ? $item['sro_schedule_no'] : null,
                            'serial_no' => $item['sro_serial_no'] !== '' ? $item['sro_serial_no'] : null,
                            'mrp' => $item['mrp'] !== '' ? floatval($item['mrp']) : null,
                            'default_uom' => $defaultUom ?? 'Numbers, pieces, units',
                            'sale_type' => $item['_sale_type'] ?? ScheduleEngine::mapSaleType($scheduleType),
                            'st_withheld_at_source' => false,
                            'petroleum_levy' => null,
                            'description' => $item['description'],
                            'quantity' => $item['quantity'],
                            'price' => $item['price'],
                            'tax' => $item['tax'],
                            ...((float) ($item['discount'] ?? 0) > 0 ? ['discount' => $item['discount']] : []),
                        ]);
                    }

                    InvoiceActivityService::log($invoice->id, $company->id, 'created', [
                        'buyer_name' => $first['buyer_name'],
                        'total_amount' => $totalAmount,
                        'items_count' => count($entries),
                        'document_type' => $first['document_type'] ?: 'Sale Invoice',
                        'source' => $source,
                    ]);

                    AuditLogService::log('invoice_created', 'Invoice', $invoice->id, null, [
                        'invoice_number' => $numbers['invoice_number'],
                        'buyer_name' => $first['buyer_name'],
                        'total_amount' => $totalAmount,
                        'document_type' => $first['document_type'] ?: 'Sale Invoice',
                        'source' => $source,
                    ], $company->id, $userId);

                    if ($receipt) {
                        $receipt->update(['invoice_id' => $invoice->id]);
                    }
                    return $invoice;
                });

                if (!$alreadyPresent) {
                    $newCreatedCount++;
                }
                $created[] = [
                    'id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'buyer_name' => $invoice->buyer_name,
                    'total_amount' => (float) $invoice->total_amount,
                    'items_count' => count($entries),
                ];
                $processedRows += count($entries);
            } catch (\Throwable $e) {
                Log::error('Invoice import group failed: ' . $e->getMessage(), ['buyer' => $first['buyer_name'] ?? '?']);
                foreach ($rowNums as $rowNum) {
                    $rowErrors[] = ['row' => $rowNum, 'errors' => ['Failed to create invoice: ' . $e->getMessage()]];
                }
                $processedRows += count($entries);
                $failedRows += count($entries);
            }

            if ($onProgress) {
                $onProgress($processedRows, count($created), $failedRows);
            }
        }

        return [
            'created' => $created,
            'row_errors' => $rowErrors,
            'created_count' => count($created),
            'failed_rows' => $failedRows,
            'processed_rows' => $processedRows,
        ];
    }

    // ------------------------------------------------------------------
    // Template + error report (.xlsx)
    // ------------------------------------------------------------------

    public function templateResponse(): StreamedResponse
    {
        $columns = array_merge(self::REQUIRED_COLUMNS, self::OPTIONAL_COLUMNS);

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Invoices');

        foreach ($columns as $i => $col) {
            $sheet->setCellValue([$i + 1, 1], $col);
        }
        $lastCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($columns));
        $sheet->getStyle('A1:' . $lastCol . '1')->getFont()->setBold(true);
        $sheet->getStyle('A1:' . $lastCol . '1')->getFill()
            ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
            ->getStartColor()->setRGB('D1FAE5');

        // Code columns stay TEXT so Excel can't mangle codes into 8.9E+12.
        $colIndex = fn (string $name) => array_search($name, $columns, true) + 1;
        foreach (self::CODE_COLUMNS as $codeCol) {
            $letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIndex($codeCol));
            $sheet->getStyle($letter . ':' . $letter)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
            $sheet->getColumnDimension($letter)->setWidth(18);
        }
        foreach (['buyer_name', 'buyer_address', 'description'] as $wide) {
            $letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIndex($wide));
            $sheet->getColumnDimension($letter)->setWidth(28);
        }
        foreach (['destination_province', 'document_type', 'schedule_type', 'sro_schedule_no'] as $mid) {
            $letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIndex($mid));
            $sheet->getColumnDimension($letter)->setWidth(18);
        }

        // Dates stay TEXT too — otherwise Excel reformats them to the machine's
        // locale and the user can no longer tell what they actually typed.
        foreach (self::DATE_COLUMNS as $dateCol) {
            $letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIndex($dateCol));
            $sheet->getStyle($letter . ':' . $letter)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
            $sheet->getColumnDimension($letter)->setWidth(16);
        }

        $sampleDate = now()->subDays(3)->toDateString();
        $samples = [
            ['ABC Trading Co', '1234567', '', '123 Main St, Lahore', 'Punjab', 'Sale Invoice', '15179090', 'Cooking Oil 1L', '10', '250', '450', 'standard', '18'],
            ['Fresh Foods (Pvt) Ltd', '7654321', '', 'Shop 5, Empress Market, Karachi', 'Sindh', 'Sale Invoice', '02023000', 'Frozen Beef Cuts', '25', '900', '0', 'exempt', '0'],
            ['City Electronics', '', '4220112345671', '45 Hall Road, Lahore', 'Punjab', 'Sale Invoice', '85171100', 'Smart Phone X100', '5', '40000', '34000', '3rd_schedule', '17', '42500'],
        ];
        // Optional columns can move when new source fields are added.
        foreach (['Lahore', 'Karachi'] as $r => $city) {
            $samples[$r][$colIndex('invoice_date') - 1] = $sampleDate;
            $samples[$r][$colIndex('branch') - 1] = $city;
        }
        foreach ($samples as $r => $sample) {
            foreach ($sample as $c => $value) {
                $colName = $columns[$c] ?? null;
                if ($colName === null) {
                    continue;
                }
                if (in_array($colName, self::CODE_COLUMNS, true) || in_array($colName, self::DATE_COLUMNS, true)) {
                    $sheet->setCellValueExplicit([$c + 1, $r + 2], $value, DataType::TYPE_STRING);
                } else {
                    $sheet->setCellValue([$c + 1, $r + 2], $value);
                }
            }
        }

        $help = $spreadsheet->createSheet();
        $help->setTitle('Help');
        $helpRows = [
            ['DI Bulk Invoice Import — Help'],
            [''],
            ['Each row is one line item. Use the same buyer, document type, date, branch and invoice numbers on all lines of one bill.'],
            ['The 3 sample rows on the Invoices sheet are ignored on import — replace them with your data.'],
            ['Limits: max ' . number_format(self::MAX_ROWS) . ' rows and 10 MB per file. Larger imports: split into multiple files.'],
            ['Imported rows become DRAFT invoices. You submit them to FBR from the Invoices screen as usual.'],
            [''],
            ['Column guide:'],
            ['buyer_name', 'Required. Customer / buyer legal name.'],
            ['buyer_ntn', 'Optional. 7-digit NTN or 13-digit registration number. Keep the column TEXT-formatted.'],
            ['buyer_cnic', 'Optional. 13-digit CNIC (dashes allowed).'],
            ['buyer_address', 'Required.'],
            ['destination_province', 'Required. One of: ' . implode(', ', self::VALID_PROVINCES)],
            ['document_type', 'Required. One of: ' . implode(', ', self::VALID_DOC_TYPES)],
            ['hs_code', 'Required. 4-12 digit HS code (e.g. 15179090). Keep TEXT-formatted so leading zeros survive.'],
            ['description', 'Required. Item description.'],
            ['quantity', 'Required. Positive number.'],
            ['price', 'Required. Unit price before discount and excluding sales tax.'],
            ['discount', 'Optional. Trade discount in PKR for the whole line. Use at most 2 decimal places. Discounted Third Schedule lines need an explicit MRP.'],
            ['tax', 'Required. Total tax in rupees for the row. Apply the tax rate to (quantity x price minus discount), or to quantity x MRP for Third Schedule items. Use 0 for exempt or zero-rated goods.'],
            ['schedule_type', 'Optional. One of: ' . implode(', ', self::VALID_SCHEDULE_TYPES) . '. Blank = auto-detected from HS code, else standard.'],
            ['tax_rate', 'Optional. Percent (e.g. 18). Blank = derived from tax amount.'],
            ['mrp', 'Retail price — required for 3rd_schedule items (blank = defaults to price).'],
            ['sro_schedule_no', 'Optional. SRO / schedule number for reduced or exempt items (auto-filled when known).'],
            ['sro_serial_no', 'Optional. SRO item serial number (auto-filled when known).'],
            ['reference_invoice_number', 'Required for Credit Note / Debit Note rows: the original invoice number being adjusted.'],
            ['company_invoice_number', 'Optional for Sale Invoice. Enter your exact number as Text on every line of that bill. Blank = automatic. FBR assigns its own number separately.'],
            ['source_invoice_number', 'Optional grouping and reconciliation ID. This does not set the printed invoice number.'],
            ['invoice_date', 'Optional but IMPORTANT. The real sale date — this is the date your reports and FBR use. Blank = today. Formats: 2026-08-15 or 15/08/2026. Future dates are rejected.'],
            ['branch', 'Optional. Which of YOUR branches made the sale — write its CITY (e.g. Lahore) or its exact branch name. Set each branch\'s city under Branches first. Blank = your head office. Two branches in the same city cannot be told apart, so give each one its own city.'],
        ];
        foreach ($helpRows as $r => $cells) {
            foreach ($cells as $c => $value) {
                $help->setCellValue([$c + 1, $r + 1], $value);
            }
        }
        $help->getColumnDimension('A')->setWidth(30);
        $help->getColumnDimension('B')->setWidth(110);
        $help->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $spreadsheet->setActiveSheetIndex(0);

        return response()->streamDownload(function () use ($spreadsheet) {
            $writer = new XlsxWriter($spreadsheet);
            $writer->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, 'invoice_import_template.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Downloadable .xlsx of failed rows (validation failures + processing
     * failures) with a per-row reason column — fix and re-upload.
     */
    public function errorReportResponse(InvoiceImportBatch $batch): StreamedResponse
    {
        $columns = array_merge(self::REQUIRED_COLUMNS, self::OPTIONAL_COLUMNS);

        // Processing-stage failures (from the job), keyed by row number.
        $processingErrors = [];
        foreach (($batch->resultArray()['row_errors'] ?? []) as $entry) {
            $processingErrors[$entry['row']] = $entry['errors'] ?? [];
        }

        $failedRows = [];
        foreach ($batch->rowsArray() as $row) {
            $errors = [];
            if (!($row['valid'] ?? false)) {
                $errors = $row['errors'] ?? [];
            }
            if (isset($processingErrors[$row['row']])) {
                $errors = array_merge($errors, $processingErrors[$row['row']]);
            }
            if (!empty($errors)) {
                $failedRows[] = ['row' => $row['row'], 'data' => $row['data'] ?? [], 'errors' => $errors];
            }
        }

        // Task 1238: when the user asked for AI help on this batch, the same
        // hints go into an extra suggestion column so the fixes can also be
        // made in the original Excel file.
        $aiSuggestions = $batch->aiSuggestionsArray();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Errors');

        $sheet->setCellValue([1, 1], 'row_number');
        foreach ($columns as $i => $col) {
            $sheet->setCellValue([$i + 2, 1], $col);
        }
        $errorColIdx = count($columns) + 2;
        $sheet->setCellValue([$errorColIdx, 1], 'errors');
        $aiColIdx = null;
        if (!empty($aiSuggestions)) {
            $aiColIdx = $errorColIdx + 1;
            $sheet->setCellValue([$aiColIdx, 1], 'ai_suggestion');
        }
        $lastCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($aiColIdx ?? $errorColIdx);
        $sheet->getStyle('A1:' . $lastCol . '1')->getFont()->setBold(true);
        $sheet->getStyle('A1:' . $lastCol . '1')->getFill()
            ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
            ->getStartColor()->setRGB('FEE2E2');

        foreach (self::CODE_COLUMNS as $codeCol) {
            $idx = array_search($codeCol, $columns, true) + 2;
            $letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($idx);
            $sheet->getStyle($letter . ':' . $letter)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        }
        $sheet->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($errorColIdx))->setWidth(80);
        if ($aiColIdx !== null) {
            $sheet->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($aiColIdx))->setWidth(70);
        }

        $r = 2;
        foreach ($failedRows as $failed) {
            $sheet->setCellValue([1, $r], $failed['row']);
            foreach ($columns as $i => $col) {
                $value = (string) ($failed['data'][$col] ?? '');
                if (in_array($col, self::CODE_COLUMNS, true)) {
                    $sheet->setCellValueExplicit([$i + 2, $r], $value, DataType::TYPE_STRING);
                } else {
                    $sheet->setCellValue([$i + 2, $r], $value);
                }
            }
            $sheet->setCellValue([$errorColIdx, $r], implode(' | ', $failed['errors']));
            if ($aiColIdx !== null) {
                $sheet->setCellValueExplicit([$aiColIdx, $r], self::aiSuggestionText($aiSuggestions[(string) $failed['row']] ?? $aiSuggestions[$failed['row']] ?? null), DataType::TYPE_STRING);
            }
            $r++;
        }

        return response()->streamDownload(function () use ($spreadsheet) {
            $writer = new XlsxWriter($spreadsheet);
            $writer->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, 'invoice_import_errors_batch_' . $batch->id . '.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /** One-cell plain-language rendering of a stored AI suggestion entry. */
    private static function aiSuggestionText($entry): string
    {
        if (!is_array($entry)) {
            return '';
        }
        $parts = [];
        foreach ((array) ($entry['fixes'] ?? []) as $fix) {
            if (is_array($fix) && isset($fix['field'])) {
                $value = trim((string) ($fix['value'] ?? ''));
                $parts[] = $fix['field'] . ' -> ' . ($value === '' ? '(blank)' : $value);
            }
        }
        $note = trim((string) ($entry['note'] ?? ''));
        if ($note !== '') {
            $parts[] = $note;
        }

        return implode(' | ', $parts);
    }
}
