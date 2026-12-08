<?php

namespace App\Console\Commands;

use App\Services\SwitchMigration\CsvSourcePreview;
use App\Services\SwitchMigration\LabStagingImport;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

final class StageSwitchLab extends Command
{
    protected $signature = 'switch:stage-lab
        {company : QA company ID}
        {branch : QA branch ID}
        {source : Opaque stable source code}
        {--dataset= : Lab dataset}
        {--file= : Local UTF-8 CSV, or a local tab-separated file saved from spreadsheet paste}
        {--authorization= : Opaque reference to approved scope}
        {--map=* : Canonical field=source header}
        {--delimiter=comma : comma, semicolon or tab}
        {--expected-records= : Independent source count for the exact extract}
        {--expected-total-paisa= : Independent money total for invoices, payments or balances}
        {--apply= : Exact approved preview digest; omit for a read-only preview}
        {--reconcile : Summarize previously staged records for this scope}';

    protected $description = 'Preview and stage authorized lab data in a local/testing database without native or fiscal writes';

    public function handle(LabStagingImport $staging): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('Lab migration staging is available only in local or testing environments.');

            return self::FAILURE;
        }

        try {
            $company = $this->number($this->argument('company'), 1);
            $branch = $this->number($this->argument('branch'), 1);
            if ($this->option('reconcile')) {
                $result = $staging->reconcile($company, $branch, (string) $this->argument('source'));
            } else {
                $mapping = [];
                foreach ($this->option('map') as $entry) {
                    $pair = explode('=', $entry, 2);
                    if (count($pair) !== 2 || isset($mapping[$pair[0]])) {
                        throw new InvalidArgumentException('Use one field=header mapping per canonical field.');
                    }
                    $mapping[$pair[0]] = $pair[1];
                }
                $path = (string) $this->option('file');
                if ($path === '' || str_contains($path, '://') || ! is_file($path) || ! is_readable($path)) {
                    throw new InvalidArgumentException('Select a readable local extract.');
                }
                $bytes = @file_get_contents($path, false, null, 0, CsvSourcePreview::MAX_BYTES + 1);
                if ($bytes === false) {
                    throw new InvalidArgumentException('The local extract could not be read.');
                }
                $total = $this->option('expected-total-paisa');
                $result = $staging->run(
                    $bytes, $company, $branch, (string) $this->argument('source'),
                    (string) $this->option('authorization'), (string) $this->option('dataset'),
                    $mapping, (string) $this->option('delimiter'), $this->number($this->option('expected-records'), 1),
                    $total === null ? null : $this->number($total, 0), $this->option('apply'),
                );
            }
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable) {
            // Never render tenant payload, bindings, filesystem paths or keys to the console.
            $this->error('Lab staging failed. No partial apply was committed.');

            return self::FAILURE;
        }

        $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return in_array($result['status'], ['blocked', 'unreconciled'], true) ? self::FAILURE : self::SUCCESS;
    }

    private function number(mixed $value, int $minimum): int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum]]);
        if ($number === false) {
            throw new InvalidArgumentException('Supply valid company and branch IDs, source counts and integer-paisa totals.');
        }

        return $number;
    }
}
