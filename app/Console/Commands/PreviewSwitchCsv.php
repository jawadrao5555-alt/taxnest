<?php

namespace App\Console\Commands;

use App\Services\SwitchMigration\CsvSourcePreview;
use Illuminate\Console\Command;
use InvalidArgumentException;

final class PreviewSwitchCsv extends Command
{
    protected $signature = 'switch:preview-csv
        {file : Local UTF-8 CSV with source_id, display_name, optional email and phone}
        {source : Stable source system reference code}
        {scope : Stable approved customer scope reference code}
        {authorization : Reference to the recorded authorization for this extract}
        {--map=* : Assign a canonical field to a source header using field=header (repeat for every mapped field)}
        {--expected-records= : Independent source count for the same scope, excluding the header}
        {--delimiter=comma : Source separator: comma, semicolon or tab}';

    protected $description = 'Validate an authorized local CSV extract and print a dry-run manifest';

    public function handle(CsvSourcePreview $preview): int
    {
        if (!app()->environment(['local', 'testing'])) {
            $this->error('CSV dry runs are available only in local or testing environments.');

            return self::FAILURE;
        }

        $sourceColumns = [];
        foreach ($this->option('map') as $mapping) {
            $parts = explode('=', $mapping, 2);
            if (count($parts) !== 2 || isset($sourceColumns[$parts[0]])) {
                $this->error('Use one field=header mapping per canonical field.');

                return self::FAILURE;
            }
            $sourceColumns[$parts[0]] = $parts[1];
        }

        $expectedRecords = $this->option('expected-records');
        if ($expectedRecords !== null || $this->input->hasParameterOption('--expected-records', true)) {
            $expectedRecords = filter_var($expectedRecords, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($expectedRecords === false) {
                $this->error('Use a non-negative expected source record count.');

                return self::FAILURE;
            }
        }

        $path = (string) $this->argument('file');
        if (str_contains($path, '://') || !is_file($path) || !is_readable($path)) {
            $this->error('Select a readable local file.');

            return self::FAILURE;
        }

        $file = @fopen($path, 'rb');
        if ($file === false) {
            $this->error('Could not read the local CSV extract.');

            return self::FAILURE;
        }

        try {
            $bytes = stream_get_contents($file, CsvSourcePreview::MAX_BYTES + 1);
        } finally {
            fclose($file);
        }
        if ($bytes === false) {
            $this->error('Could not read the local CSV extract.');

            return self::FAILURE;
        }

        try {
            $manifest = $preview->preview(
                $bytes,
                (string) $this->argument('source'),
                (string) $this->argument('scope'),
                (string) $this->argument('authorization'),
                $sourceColumns,
                $expectedRecords,
                (string) $this->option('delimiter'),
            );
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->line(json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return $manifest['status'] === 'valid' ? self::SUCCESS : self::FAILURE;
    }
}
