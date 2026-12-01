<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PreviewSwitchCsvCommandTest extends TestCase
{
    public function test_authorized_local_preview_does_not_query_or_write_database_rows(): void
    {
        $file = tmpfile();
        self::assertIsResource($file);
        try {
            fwrite($file, "source_id,display_name\ncustomer-1,Example Customer\n");
            $path = stream_get_meta_data($file)['uri'];
            $queries = [];
            DB::listen(function ($event) use (&$queries) {
                $queries[] = $event->sql;
            });

            $status = Artisan::call('switch:preview-csv', [
                'file' => $path, 'source' => 'fixture-source', 'scope' => 'scope-1', 'authorization' => 'approval-001',
            ]);

            self::assertSame(0, $status);
            $manifest = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('valid', $manifest['status']);
            self::assertSame('dry-run', $manifest['mode']);
            self::assertSame([], $queries);
        } finally {
            fclose($file);
        }
    }

    public function test_production_environment_refuses_to_open_the_extract(): void
    {
        $this->app->instance('env', 'production');

        $this->artisan('switch:preview-csv', [
            'file' => '/does-not-exist.csv', 'source' => 'fixture-source', 'scope' => 'scope-1', 'authorization' => 'approval-001',
        ])->expectsOutputToContain('available only in local or testing environments')->assertExitCode(1);
    }

    public function test_explicit_mapping_accepts_an_authorized_nonstandard_header_without_exposing_it(): void
    {
        $file = tmpfile();
        self::assertIsResource($file);
        try {
            fwrite($file, "Customer Ref;Customer Name;Ignored\nref-1;Synthetic Customer;do-not-show\n");
            $args = [
                'file' => stream_get_meta_data($file)['uri'],
                'source' => 'fixture-source',
                'scope' => 'scope-1',
                'authorization' => 'approval-001',
                '--map' => ['source_id=Customer Ref', 'display_name=Customer Name'],
                '--delimiter' => 'semicolon',
            ];
            self::assertSame(0, Artisan::call('switch:preview-csv', $args));
            $output = Artisan::output();
            $manifest = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(1, $manifest['accepted_records']);
            self::assertSame('semicolon', $manifest['source_delimiter']);
            self::assertSame(['source_id' => 0, 'display_name' => 1], $manifest['source_column_indexes']);
            self::assertStringNotContainsString('Customer Ref', $output);
            self::assertStringNotContainsString('Synthetic Customer', $output);
            self::assertStringNotContainsString('do-not-show', $output);

            $args['--map'][] = 'source_id=Ignored';
            self::assertSame(1, Artisan::call('switch:preview-csv', $args));
            self::assertStringContainsString('Use one field=header mapping per canonical field.', Artisan::output());
        } finally {
            fclose($file);
        }
    }

    public function test_expected_count_mismatch_exits_unsuccessfully_with_a_manifest(): void
    {
        $file = tmpfile();
        self::assertIsResource($file);
        try {
            fwrite($file, "source_id,display_name\nref-1,Synthetic Customer\n");
            $args = [
                'file' => stream_get_meta_data($file)['uri'],
                'source' => 'fixture-source',
                'scope' => 'scope-1',
                'authorization' => 'approval-001',
                '--expected-records' => '2',
            ];

            self::assertSame(1, Artisan::call('switch:preview-csv', $args));
            $manifest = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(2, $manifest['expected_source_records']);
            self::assertSame('mismatch', $manifest['source_count_reconciliation']);

            $args['--expected-records'] = '-1';
            self::assertSame(1, Artisan::call('switch:preview-csv', $args));
            self::assertStringContainsString('Use a non-negative expected source record count.', Artisan::output());
        } finally {
            fclose($file);
        }
    }

    public function test_unsupported_stream_wrappers_are_rejected(): void
    {
        $this->artisan('switch:preview-csv', [
            'file' => 'https://example.invalid/extract.csv', 'source' => 'fixture-source', 'scope' => 'scope-1', 'authorization' => 'approval-001',
        ])->expectsOutputToContain('Select a readable local file')->assertExitCode(1);
    }
}
