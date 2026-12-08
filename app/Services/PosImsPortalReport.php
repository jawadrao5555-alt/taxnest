<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

/**
 * Read a table copied from the eFBR Live IMS report. The operator must
 * independently confirm Live mode. A pasted table cannot prove its origin.
 */
final class PosImsPortalReport
{
    public const MAX_ROWS = 250;
    public const MAX_BYTES = 524288;

    private const HEADERS = [
        'fbr inv no' => 'fiscal_number',
        'fbr invoice no' => 'fiscal_number',
        'usin' => 'usin',
        'pos id' => 'pos_id',
        'date time' => 'invoice_date',
        'sale value' => 'sale_value',
        'quantity' => 'quantity',
        'tax charged' => 'tax_charged',
        'discount' => 'discount',
        'further tax' => 'further_tax',
        'total balance' => 'total_amount',
        'invoice type' => 'invoice_type',
    ];

    /** @return list<array<string, string|int>> Only fiscal matching fields leave this parser. */
    public static function parse(string $text): array
    {
        if (strlen($text) > self::MAX_BYTES || !preg_match('//u', $text)
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text)) {
            self::fail('Use a UTF-8 table of at most 512 KiB.');
        }

        $text = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $text);
        $lines = explode("\n", trim(preg_replace('/^\xEF\xBB\xBF/', '', $text), "\n "), self::MAX_ROWS + 2);
        if (count($lines) < 2 || count($lines) > self::MAX_ROWS + 1) {
            self::fail('Include the eFBR Live column headings and 1 to 250 invoices.');
        }

        $separator = str_contains($lines[0], "\t") ? "\t" : ',';
        $columns = [];
        foreach (self::cells(array_shift($lines), $separator, 1) as $label) {
            $key = strtolower(trim(preg_replace('/ +/', ' ', str_replace(['.', '#'], '', $label))));
            $column = self::HEADERS[$key] ?? (in_array($key, ['sr', 'sr no', 'buyer ntn', 'buyer cnic'], true) ? $key : null);
            if ($column === null || in_array($column, $columns, true)) {
                self::fail('Unrecognised or repeated column. Copy the eFBR Live invoice table with its headings.');
            }
            $columns[] = $column;
        }
        if (array_diff(self::HEADERS, $columns)) {
            self::fail('Missing fiscal columns. Include the complete eFBR Live invoice headings.');
        }

        $rows = [];
        foreach ($lines as $i => $line) {
            $n = $i + 2;
            $cells = self::cells($line, $separator, $n);
            if (count($cells) !== count($columns)) {
                self::fail("Row {$n} has the wrong number of columns.");
            }
            $row = array_intersect_key(array_combine($columns, $cells), array_flip(self::HEADERS));
            if (!FbrPosFiscalResult::number($row['fiscal_number'])
                || !preg_match('/^[0-9]{1,6}$/D', $row['pos_id']) || (int) $row['pos_id'] < 1
                || $row['usin'] === '' || mb_strlen($row['usin']) > 100) {
                self::fail("Check the FBR invoice number, POS ID and USIN on row {$n}.");
            }
            if (!preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})(?:[ T](?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?)?$/D', $row['invoice_date'], $date)
                || !checkdate((int) $date[2], (int) $date[3], (int) $date[1])) {
                self::fail("Use YYYY-MM-DD with optional 24-hour time on row {$n}.");
            }
            $row['invoice_date'] = substr($row['invoice_date'], 0, 10);
            $row['invoice_type'] = match (strtoupper($row['invoice_type'])) {
                'SALE', '1' => 1,
                'RETURN', 'SALE RETURN', '3' => 3,
                default => self::fail("Unsupported invoice type on row {$n}."),
            };
            foreach (['sale_value', 'quantity', 'tax_charged', 'discount', 'further_tax', 'total_amount'] as $field) {
                $scale = $field === 'quantity' ? 3 : 2;
                if (!preg_match('/^(?:[0-9]{1,12}|[0-9]{1,3}(?:,[0-9]{3}){1,3})(?:\.[0-9]{1,'.$scale.'})?$/D', $row[$field])) {
                    self::fail("Invalid {$field} on row {$n}. Use a non-negative number with a decimal point if needed.");
                }
                $row[$field] = str_replace(',', '', $row[$field]);
            }
            $rows[] = ['environment' => 'production'] + $row;
        }

        return $rows;
    }

    private static function cells(string $line, string $separator, int $n): array
    {
        // One physical line per invoice. Reject malformed quoting before PHP's
        // permissive CSV reader can silently shift a value into another column.
        $cell = '(?:"(?:[^"]++|"")*+"|[^"'.$separator.']*+)';
        if ($line === '' || strlen($line) > 4096 || !preg_match('/^'.$cell.'(?:'.$separator.$cell.')*+$/D', $line)) {
            self::fail("Invalid or oversized row {$n}. Use one line per invoice.");
        }

        return array_map('trim', str_getcsv($line, $separator, '"', ''));
    }

    private static function fail(string $message): never
    {
        throw ValidationException::withMessages(['report' => $message]);
    }
}
