<?php

namespace App\Services\SwitchMigration;

use InvalidArgumentException;
use RuntimeException;

final class CsvSourcePreview
{
    public const MAX_BYTES = 1_048_576;
    public const MAX_RECORDS = 5000;

    private const REQUIRED_FIELDS = ['source_id', 'display_name'];
    private const OPTIONAL_FIELDS = ['email', 'phone'];
    private const SEPARATORS = ['comma' => ',', 'semicolon' => ';', 'tab' => "\t"];

    /**
     * Prepare a customer-master dry run from bytes read from an authorized extract.
     * Only manifest metadata and digests are returned. The authorization reference
     * is supplied by the operator and does not independently verify access.
     * The optional expected count must come from a separate count of the same
     * source scope, excluding the CSV header.
     *
     * @param array<string, string> $sourceColumns Canonical field to source header.
     */
    public function preview(
        string $sourceBytes,
        string $source,
        string $scope,
        string $authorizationReference,
        array $sourceColumns = [],
        ?int $expectedRecords = null,
        string $delimiter = 'comma',
    ): array
    {
        foreach ([$source, $scope, $authorizationReference] as $identifier) {
            if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,95}\z/', $identifier) !== 1) {
                throw new InvalidArgumentException('Use non-empty reference codes of at most 96 characters for the source, scope and authorization.');
            }
        }
        if (strlen($sourceBytes) > self::MAX_BYTES) {
            throw new InvalidArgumentException('The CSV extract exceeds the preview size limit.');
        }
        if ($expectedRecords !== null && $expectedRecords < 0) {
            throw new InvalidArgumentException('Use a non-negative expected source record count.');
        }
        $separator = self::SEPARATORS[$delimiter] ?? throw new InvalidArgumentException('Choose comma, semicolon or tab as the source delimiter.');

        $manifest = [
            'schema_version' => 1,
            'dataset' => 'customer-master',
            'mode' => 'dry-run',
            'source' => $source,
            'scope' => $scope,
            'authorization_reference' => $authorizationReference,
            'input_sha256' => hash('sha256', $sourceBytes),
            'input_bytes' => strlen($sourceBytes),
            'source_delimiter' => $delimiter,
        ];
        if ($expectedRecords !== null) {
            $manifest['expected_source_records'] = $expectedRecords;
        }
        if (str_contains($sourceBytes, "\0") || !mb_check_encoding($sourceBytes, 'UTF-8')) {
            return $this->report($manifest, 0, [], [$this->issue(null, 'invalid_text_encoding')], false);
        }

        $csv = str_starts_with($sourceBytes, "\xEF\xBB\xBF") ? substr($sourceBytes, 3) : $sourceBytes;
        $stream = fopen('php://memory', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('Could not open the in-memory CSV preview.');
        }

        try {
            if (fwrite($stream, $csv) !== strlen($csv) || !rewind($stream)) {
                throw new RuntimeException('Could not initialize the CSV preview.');
            }

            $header = $this->readRecord($stream, $csv, $separator);
            if ($header === null || !$header['well_formed']) {
                return $this->report($manifest, 0, [], [$this->issue(1, 'invalid_header')], false);
            }

            $fields = array_map(function ($field) use ($sourceColumns) {
                $label = trim((string) $field);

                return $sourceColumns === [] ? strtolower($label) : mb_strtolower($label, 'UTF-8');
            }, $header['fields']);
            $columns = [...self::REQUIRED_FIELDS, ...self::OPTIONAL_FIELDS];
            if (count(array_unique($fields)) !== count($fields)) {
                return $this->report($manifest, 0, [], [$this->issue(1, 'duplicate_header')], false);
            }
            if ($sourceColumns === [] && (array_diff(self::REQUIRED_FIELDS, $fields) || array_diff($fields, $columns))) {
                return $this->report($manifest, 0, [], [$this->issue(1, 'invalid_header_columns')], false);
            }

            $columnIndexes = $sourceColumns === [] ? array_flip($fields) : $this->resolveColumns($fields, $columns, $sourceColumns);
            if ($columnIndexes === null) {
                return $this->report($manifest, 0, [], [$this->issue(1, 'invalid_column_mapping')], false);
            }
            if ($sourceColumns !== []) {
                // Keep the mapping auditable without exposing source headers.
                $manifest['source_column_indexes'] = $columnIndexes;
                $manifest['ignored_source_columns'] = count($fields) - count($columnIndexes);
            }

            return $this->scan($stream, $csv, $separator, $manifest, count($fields), $columnIndexes, $columns);
        } finally {
            fclose($stream);
        }
    }

    /** @return array<string, int>|null Zero-based source offsets in canonical field order. */
    private function resolveColumns(array $fields, array $columns, array $sourceColumns): ?array
    {
        if (array_diff(self::REQUIRED_FIELDS, array_keys($sourceColumns)) || array_diff(array_keys($sourceColumns), $columns)) {
            return null;
        }

        $indexes = [];
        foreach ($columns as $column) {
            if (!array_key_exists($column, $sourceColumns)) {
                continue;
            }
            $label = $sourceColumns[$column];
            if (!is_string($label) || trim($label) === '' || !mb_check_encoding($label, 'UTF-8')) {
                return null;
            }
            $index = array_search(mb_strtolower(trim($label), 'UTF-8'), $fields, true);
            if ($index === false || in_array($index, $indexes, true)) {
                return null;
            }
            $indexes[$column] = $index;
        }

        return $indexes;
    }

    private function scan($stream, string $csv, string $separator, array $manifest, int $headerWidth, array $columnIndexes, array $columns): array
    {
        $seen = [];
        $accepted = [];
        $issues = [];
        $records = 0;
        $complete = true;

        while (($record = $this->readRecord($stream, $csv, $separator)) !== null) {
            if ($records === self::MAX_RECORDS) {
                $issues[] = $this->issue(null, 'record_limit_exceeded');
                $complete = false;
                break;
            }

            $records++;
            $number = $records + 1;
            if (!$record['well_formed']) {
                $issues[] = $this->issue($number, 'malformed_record');
                $complete = false;
                continue;
            }
            if (count($record['fields']) !== $headerWidth) {
                $issues[] = $this->issue($number, 'column_count_mismatch');
                continue;
            }

            $canonical = array_fill_keys($columns, '');
            foreach ($columnIndexes as $column => $index) {
                $canonical[$column] = trim((string) $record['fields'][$index]);
            }
            $sourceId = $canonical['source_id'];
            if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $sourceId) !== 1) {
                $issues[] = $this->issue($number, 'invalid_source_id');
                continue;
            }

            $key = 'source:'.$sourceId;
            if (isset($seen[$key])) {
                if (count($seen[$key]) === 1) {
                    $first = $seen[$key][0];
                    unset($accepted[$first]);
                    $issues[] = $this->issue($first, 'duplicate_source_id');
                }
                $seen[$key][] = $number;
                $issues[] = $this->issue($number, 'duplicate_source_id');
                continue;
            }
            $seen[$key] = [$number];

            if (!$this->validFields($canonical)) {
                $issues[] = $this->issue($number, 'invalid_customer_fields');
                continue;
            }

            $accepted[$number] = [
                'record' => $number,
                'sha256' => hash('sha256', json_encode(['customer-master-v1', $canonical], JSON_THROW_ON_ERROR)),
            ];
        }

        if ($records === 0) {
            $issues[] = $this->issue(null, 'no_records');
        }

        return $this->report($manifest, $records, $accepted, $issues, $complete);
    }

    private function readRecord($stream, string $csv, string $separator): ?array
    {
        $offset = ftell($stream);
        $fields = fgetcsv($stream, null, $separator, '"', '');
        if ($fields === false) {
            return null;
        }

        // fgetcsv accepts malformed quoting. Validate the exact consumed bytes
        // before treating its decoded fields as a logical source record.
        $raw = substr($csv, $offset, ftell($stream) - $offset);
        $escapedSeparator = preg_quote($separator, '/');
        $field = '(?:"(?:[^"]++|"")*+"|[^'.$escapedSeparator.'"\r\n]*+)';
        $wellFormed = preg_match('/\A'.$field.'(?:'.$escapedSeparator.$field.')*+(?:\r?\n)?\z/', $raw) === 1;

        return ['fields' => $fields, 'well_formed' => $wellFormed];
    }

    private function validFields(array $customer): bool
    {
        return $customer['display_name'] !== ''
            && mb_strlen($customer['display_name']) <= 120
            && preg_match('/[\x00-\x1F\x7F]/', $customer['display_name']) !== 1
            && ($customer['email'] === '' || filter_var($customer['email'], FILTER_VALIDATE_EMAIL) !== false)
            && ($customer['phone'] === '' || preg_match('/\A(?=.*[0-9])[0-9+(). -]{3,32}\z/', $customer['phone']) === 1);
    }

    private function issue(?int $record, string $code): array
    {
        return ['record' => $record, 'code' => $code];
    }

    private function report(array $manifest, int $records, array $accepted, array $issues, bool $complete): array
    {
        if (isset($manifest['expected_source_records'])) {
            $reconciliation = 'scan_incomplete';
            if ($complete) {
                $reconciliation = 'matched';
                if ($records !== $manifest['expected_source_records']) {
                    $reconciliation = 'mismatch';
                    $issues[] = $this->issue(null, 'source_record_count_mismatch');
                }
            }
            $manifest['source_count_reconciliation'] = $reconciliation;
        }

        usort($issues, fn ($left, $right) => ($left['record'] ?? 0) <=> ($right['record'] ?? 0));
        $acceptedCount = count($accepted);

        return $manifest + [
            'status' => $issues === [] ? 'valid' : 'rejected',
            'record_scan_complete' => $complete,
            'observed_records' => $records,
            'accepted_records' => $acceptedCount,
            'rejected_observed_records' => $records - $acceptedCount,
            'record_checksums' => array_values($accepted),
            'issues' => $issues,
        ];
    }
}
