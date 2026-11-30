<?php

namespace Tests\Unit;

use App\Services\SwitchMigration\CsvSourcePreview;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SwitchCsvSourcePreviewTest extends TestCase
{
    public function test_explicit_non_comma_delimiters_keep_canonical_checksums_and_validate_quoting(): void
    {
        $preview = new CsvSourcePreview();
        $prefix = ['fixture-source', 'scope-1', 'approval-001'];
        $comma = $preview->preview("source_id,display_name\nref-1,Example; Customer\n", ...$prefix);

        foreach (['semicolon' => ';', 'tab' => "\t"] as $name => $separator) {
            $bytes = "source_id{$separator}display_name\r\nref-1{$separator}\"Example; Customer\"\r\n";
            $result = $preview->preview($bytes, ...$prefix, delimiter: $name);
            self::assertSame('valid', $result['status']);
            self::assertSame($name, $result['source_delimiter']);
            self::assertSame(hash('sha256', $bytes), $result['input_sha256']);
            self::assertSame($comma['record_checksums'], $result['record_checksums']);

            $malformed = $preview->preview($bytes . "ref-2{$separator}broken\"quote\r\n", ...$prefix, delimiter: $name);
            self::assertSame('rejected', $malformed['status']);
            self::assertSame([['record' => 3, 'code' => 'malformed_record']], $malformed['issues']);
            self::assertSame('rejected', $preview->preview($bytes, ...$prefix)['status']);
        }
    }

    public function test_unsupported_delimiter_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new CsvSourcePreview())->preview('', 'fixture-source', 'scope-1', 'approval-001', delimiter: '|');
    }

    public function test_source_and_record_checksums_distinguish_original_bytes_from_canonical_records(): void
    {
        $original = "source_id,display_name,email\ncustomer-07,\"Example \"\"South\"\", Office\",office@example.invalid\n";
        $reordered = "\xEF\xBB\xBFEMAIL,display_name,SOURCE_ID,phone\r\noffice@example.invalid,\"Example \"\"South\"\", Office\",customer-07,\r\n";
        $preview = new CsvSourcePreview();
        $first = $preview->preview($original, 'fixture-source', 'example-installation', 'approval-001');
        $second = $preview->preview($reordered, 'fixture-source', 'example-installation', 'approval-001');

        self::assertSame('valid', $first['status']);
        self::assertSame('valid', $second['status']);
        self::assertSame(hash('sha256', $original), $first['input_sha256']);
        self::assertSame(hash('sha256', $reordered), $second['input_sha256']);
        self::assertNotSame($first['input_sha256'], $second['input_sha256']);
        self::assertSame($first['record_checksums'], $second['record_checksums']);
        self::assertSame('approval-001', $first['authorization_reference']);
        self::assertSame(1, $first['observed_records']);
        self::assertSame(1, $first['accepted_records']);
        self::assertSame(0, $first['rejected_observed_records']);
        $serialized = json_encode($first, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('customer-07', $serialized);
        self::assertStringNotContainsString('office@example.invalid', $serialized);
        self::assertStringNotContainsString('Example', $serialized);
    }

    public function test_all_records_in_a_duplicate_identity_group_are_rejected(): void
    {
        $preview = new CsvSourcePreview();
        $result = $preview->preview(
            "source_id,display_name\nalpha,First\nbeta,Valid\nalpha,Repeated\nalpha,Third\n",
            'fixture-source',
            'example-installation',
            'approval-002',
        );

        self::assertSame('rejected', $result['status']);
        self::assertTrue($result['record_scan_complete']);
        self::assertSame(4, $result['observed_records']);
        self::assertSame(1, $result['accepted_records']);
        self::assertSame(3, $result['rejected_observed_records']);
        self::assertSame([3], array_column($result['record_checksums'], 'record'));
        self::assertSame([2, 4, 5], array_column($result['issues'], 'record'));
        self::assertSame(['duplicate_source_id', 'duplicate_source_id', 'duplicate_source_id'], array_column($result['issues'], 'code'));
    }

    public function test_explicit_source_mapping_keeps_canonical_checksums_and_omits_headers_and_values(): void
    {
        $preview = new CsvSourcePreview();
        $canonical = $preview->preview(
            "source_id,display_name,email\na-11,Example Customer,example@example.invalid\n",
            'source', 'scope', 'approval-1',
        );
        $mapped = $preview->preview(
            "Private Ref,Contact Mail,Customer Label,Internal Note\na-11,example@example.invalid,Example Customer,private-detail\n",
            'source', 'scope', 'approval-1',
            ['display_name' => 'Customer Label', 'source_id' => ' private ref ', 'email' => 'CONTACT MAIL'],
        );

        self::assertSame('valid', $mapped['status']);
        self::assertSame($canonical['record_checksums'], $mapped['record_checksums']);
        self::assertNotSame($canonical['input_sha256'], $mapped['input_sha256']);
        self::assertArrayNotHasKey('source_column_indexes', $canonical);
        self::assertSame(['source_id' => 0, 'display_name' => 2, 'email' => 1], $mapped['source_column_indexes']);
        self::assertSame(1, $mapped['ignored_source_columns']);
        $json = json_encode($mapped, JSON_THROW_ON_ERROR);
        foreach (['Private Ref', 'Contact Mail', 'Customer Label', 'Internal Note', 'Example Customer', 'private-detail'] as $privateValue) {
            self::assertStringNotContainsString($privateValue, $json);
        }
    }

    #[DataProvider('invalidMappings')]
    public function test_invalid_explicit_mapping_fails_before_any_record_is_accepted(array $mapping): void
    {
        $report = (new CsvSourcePreview())->preview("Ref,Full Name\na-11,Example Customer\n", 'source', 'scope', 'approval-1', $mapping);

        self::assertSame('rejected', $report['status']);
        self::assertSame(0, $report['observed_records']);
        self::assertFalse($report['record_scan_complete']);
        self::assertSame([['record' => 1, 'code' => 'invalid_column_mapping']], $report['issues']);
    }

    public static function invalidMappings(): array
    {
        return [
            'missing required field' => [['source_id' => 'Ref']],
            'missing source header' => [['source_id' => 'Ref', 'display_name' => 'Absent']],
            'one header for two fields' => [['source_id' => 'Ref', 'display_name' => ' ref ']],
            'unexpected canonical field' => [['source_id' => 'Ref', 'display_name' => 'Full Name', 'other' => 'Extra']],
        ];
    }

    public function test_explicit_mapping_still_validates_each_records_original_column_count(): void
    {
        $report = (new CsvSourcePreview())->preview(
            "Ref,Full Name,Ignored\na-11,Example Customer\n", 'source', 'scope', 'approval-1',
            ['source_id' => 'Ref', 'display_name' => 'Full Name'],
        );

        self::assertSame('rejected', $report['status']);
        self::assertSame([['record' => 2, 'code' => 'column_count_mismatch']], $report['issues']);
    }

    public function test_a_valid_looking_extract_must_match_the_expected_source_count_when_supplied(): void
    {
        $preview = new CsvSourcePreview();
        $input = "source_id,display_name\na-11,Example Customer\n";
        $default = $preview->preview($input, 'source', 'scope', 'approval-1');
        $matched = $preview->preview($input, 'source', 'scope', 'approval-1', expectedRecords: 1);
        $mismatch = $preview->preview($input, 'source', 'scope', 'approval-1', expectedRecords: 2);

        self::assertArrayNotHasKey('expected_source_records', $default);
        self::assertArrayNotHasKey('source_count_reconciliation', $default);
        self::assertSame('valid', $matched['status']);
        self::assertSame('matched', $matched['source_count_reconciliation']);
        self::assertSame('rejected', $mismatch['status']);
        self::assertSame('mismatch', $mismatch['source_count_reconciliation']);
        self::assertSame(2, $mismatch['expected_source_records']);
        self::assertSame(1, $mismatch['observed_records']);
        self::assertSame([['record' => null, 'code' => 'source_record_count_mismatch']], $mismatch['issues']);
        self::assertSame($default['record_checksums'], $mismatch['record_checksums']);
        self::assertSame($default['input_sha256'], $mismatch['input_sha256']);
    }

    public function test_an_incomplete_scan_does_not_claim_to_match_the_expected_count(): void
    {
        $report = (new CsvSourcePreview())->preview(
            "source_id,display_name\na-11,\"Unclosed quote\n",
            'source', 'scope', 'approval-1', expectedRecords: 1,
        );

        self::assertSame('rejected', $report['status']);
        self::assertSame('scan_incomplete', $report['source_count_reconciliation']);
        self::assertSame(1, $report['observed_records']);
        self::assertFalse($report['record_scan_complete']);
        self::assertSame([['record' => 2, 'code' => 'malformed_record']], $report['issues']);
    }

    public static function invalidFiles(): array
    {
        return [
            ['source_id,display_name, SOURCE_ID', 'duplicate_header', 0, false],
            ['source_id,display_name,password', 'invalid_header_columns', 0, false],
            ['source_id,phone', 'invalid_header_columns', 0, false],
            ["source_id,display_name\na,\"No closing quote\nb,Other", 'malformed_record', 1, false],
            ["source_id,display_name\na,\"Valid close\"trailing", 'malformed_record', 1, false],
            ["source_id,display_name\na,Unescaped\"quote", 'malformed_record', 1, false],
            ["source_id,display_name\na,Extra,Third", 'column_count_mismatch', 1, true],
            ["source_id,display_name\n,Bad source", 'invalid_source_id', 1, true],
            ["source_id,display_name,email\na,Name,bad-address", 'invalid_customer_fields', 1, true],
            ["source_id,display_name\n", 'no_records', 0, true],
            ["source_id,display_name\na,\xFF", 'invalid_text_encoding', 0, false],
        ];
    }

    #[DataProvider('invalidFiles')]
    public function test_invalid_sources_cannot_produce_a_valid_preview(string $input, string $code, int $records, bool $complete): void
    {
        $result = (new CsvSourcePreview())->preview($input, 'fixture-source', 'scope-1', 'approval-003');

        self::assertSame('rejected', $result['status']);
        self::assertSame($records, $result['observed_records']);
        self::assertSame($records, $result['rejected_observed_records']);
        self::assertSame($complete, $result['record_scan_complete']);
        self::assertSame([$code], array_column($result['issues'], 'code'));
        self::assertSame([], $result['record_checksums']);
    }

    public function test_record_limit_marks_the_manifest_incomplete(): void
    {
        $input = "source_id,display_name\n";
        for ($number = 0; $number <= CsvSourcePreview::MAX_RECORDS; $number++) {
            $input .= "customer-{$number},Example\n";
        }

        $result = (new CsvSourcePreview())->preview($input, 'fixture-source', 'scope-1', 'approval-004');

        self::assertSame('rejected', $result['status']);
        self::assertFalse($result['record_scan_complete']);
        self::assertSame(CsvSourcePreview::MAX_RECORDS, $result['observed_records']);
        self::assertSame(['record_limit_exceeded'], array_column($result['issues'], 'code'));
    }

    public function test_preview_requires_an_authorization_reference(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new CsvSourcePreview())->preview("source_id,display_name\na,Customer", 'fixture-source', 'scope-1', '');
    }
}
