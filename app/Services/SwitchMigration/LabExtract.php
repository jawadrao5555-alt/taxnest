<?php

namespace App\Services\SwitchMigration;

use DateTimeImmutable;
use InvalidArgumentException;

final class LabExtract
{
    // The lab bridge stages reference records; these are not native clinical or fiscal events.
    public const REQUIRED = [
        'patients' => ['mrn', 'name'],
        'tests' => ['test_code', 'name', 'amount_paisa'],
        'orders' => ['patient_id', 'test_id'],
        'samples' => ['order_id', 'barcode'],
        'results' => ['sample_id', 'report_ref', 'result', 'verified_date'],
        'invoices' => ['patient_id', 'invoice_number', 'amount_paisa'],
        'payments' => ['invoice_id', 'payment_reference', 'amount_paisa'],
        'balances' => ['invoice_id', 'amount_paisa'],
        'stock' => ['stock_code', 'quantity', 'unit'],
    ];

    public const REFERENCES = [
        'orders' => ['patient_id' => 'patients', 'test_id' => 'tests'],
        'samples' => ['order_id' => 'orders'],
        'results' => ['sample_id' => 'samples'],
        'invoices' => ['patient_id' => 'patients'],
        'payments' => ['invoice_id' => 'invoices'],
        'balances' => ['invoice_id' => 'invoices'],
    ];

    public const RECONCILE_MONEY = ['invoices', 'payments', 'balances'];

    public const BUSINESS_KEYS = [
        'patients' => 'mrn',
        'tests' => 'test_code',
        'samples' => 'barcode',
        'invoices' => 'invoice_number',
        'payments' => 'payment_reference',
        'balances' => 'invoice_id',
        'stock' => 'stock_code',
    ];

    public function parse(string $bytes, string $dataset, array $mapping, string $delimiter): array
    {
        $required = ['source_id', 'source_date', 'source_revision', ...(self::REQUIRED[$dataset] ?? throw new InvalidArgumentException('Unknown lab dataset.'))];
        $allowed = [...$required, ...($dataset === 'invoices' ? ['fiscal_reference'] : [])];
        $separator = match ($delimiter) {
            'comma' => ',',
            'semicolon' => ';',
            'tab' => "\t",
            default => throw new InvalidArgumentException('Choose comma, semicolon or tab.'),
        };
        if (strlen($bytes) > CsvSourcePreview::MAX_BYTES || str_contains($bytes, "\0") || ! mb_check_encoding($bytes, 'UTF-8')) {
            throw new InvalidArgumentException('Use a UTF-8 extract within the size limit.');
        }

        $csv = str_starts_with($bytes, "\xEF\xBB\xBF") ? substr($bytes, 3) : $bytes;
        $stream = fopen('php://memory', 'w+b');
        try {
            fwrite($stream, $csv);
            rewind($stream);
            $rawHeader = $this->readRecord($stream, $csv, $separator) ?? [];
            $header = array_map($this->header(...), $rawHeader);
            $mapping = $mapping === [] ? array_combine($header, $header) : $mapping;
            if (! $header || in_array('', $header, true) || count($header) !== count(array_unique($header))
                || array_diff($required, array_keys($mapping)) || array_diff(array_keys($mapping), $allowed)) {
                throw new InvalidArgumentException('Header columns or field mapping are invalid.');
            }
            $indexes = [];
            foreach ($allowed as $field) {
                if (! array_key_exists($field, $mapping)) {
                    continue;
                }
                $index = array_search($this->header($mapping[$field]), $header, true);
                if ($index === false || in_array($index, $indexes, true)) {
                    throw new InvalidArgumentException('Map each canonical field to a distinct existing source column.');
                }
                $indexes[$field] = $index;
            }

            $rows = $issues = $seen = $business = [];
            $count = $total = 0;
            while (($fields = $this->readRecord($stream, $csv, $separator)) !== null) {
                if (++$count > CsvSourcePreview::MAX_RECORDS) {
                    throw new InvalidArgumentException('The extract exceeds the record limit.');
                }
                $line = $count + 1;
                if (count($fields) !== count($header)) {
                    $issues[] = ['record' => $line, 'code' => 'column_count_mismatch'];

                    continue;
                }
                $row = [];
                foreach ($indexes as $field => $index) {
                    $row[$field] = trim((string) $fields[$index]);
                }
                if (array_filter($required, fn ($field) => ! $this->valid($field, $row[$field]))) {
                    $issues[] = ['record' => $line, 'code' => 'invalid_required_field'];

                    continue;
                }
                if (isset($row['fiscal_reference']) && strlen($row['fiscal_reference']) > 128) {
                    $issues[] = ['record' => $line, 'code' => 'invalid_fiscal_reference'];

                    continue;
                }

                $key = 'id:'.$row['source_id'];
                $businessKey = self::BUSINESS_KEYS[$dataset] ?? null;
                $businessValue = $businessKey ? 'key:'.mb_strtolower($row[$businessKey]) : null;
                if (isset($seen[$key]) || ($businessValue !== null && isset($business[$businessValue]))) {
                    $issues[] = ['record' => $line, 'code' => 'conflicting_source_or_business_id', 'conflicts_with' => $seen[$key] ?? $business[$businessValue]];

                    continue;
                }
                $seen[$key] = $line;
                if ($businessValue !== null) {
                    $business[$businessValue] = $line;
                }
                $rows[$line] = $row;
                if (in_array($dataset, self::RECONCILE_MONEY, true)) {
                    $total += (int) $row['amount_paisa'];
                }
            }

            return ['rows' => $rows, 'issues' => $issues, 'source_count' => $count, 'total_paisa' => $total, 'indexes' => $indexes];
        } finally {
            fclose($stream);
        }
    }

    private function header(?string $text): string
    {
        return mb_strtolower(trim((string) $text), 'UTF-8');
    }

    private function readRecord($stream, string $csv, string $separator): ?array
    {
        $start = ftell($stream);
        $fields = fgetcsv($stream, null, $separator, '"', '');
        if ($fields === false) {
            return null;
        }
        $sep = preg_quote($separator, '/');
        $field = '(?:"(?:[^"]++|"")*+"|[^'.$sep.'"\r\n]*+)';
        if (preg_match('/\A'.$field.'(?:'.$sep.$field.')*+(?:\r?\n)?\z/', substr($csv, $start, ftell($stream) - $start)) !== 1) {
            throw new InvalidArgumentException('Malformed CSV quoting; no records were applied.');
        }

        return $fields;
    }

    private function valid(string $field, string $value): bool
    {
        if ($field === 'source_date' || $field === 'verified_date') {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

            return $date !== false && $date->format('Y-m-d') === $value;
        }
        if ($field === 'source_revision') {
            return preg_match('/\A[1-9][0-9]{0,8}\z/', $value) === 1;
        }
        if ($field === 'amount_paisa') {
            return preg_match('/\A(?:0|[1-9][0-9]{0,11})\z/', $value) === 1;
        }
        if ($field === 'quantity') {
            return preg_match('/\A(?:0|[1-9][0-9]{0,8})(?:\.[0-9]{1,4})?\z/', $value) === 1;
        }
        if (str_ends_with($field, '_id')) {
            return preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $value) === 1;
        }

        return $value !== '' && mb_strlen($value, 'UTF-8') <= ($field === 'result' ? 4096 : 128);
    }
}
