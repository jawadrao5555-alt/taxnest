<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class DomainMigrationInventory extends Command
{
    protected $signature = 'ops:domain-inventory {--after=0 : Exclusive numeric ID cursor for all tables}';

    protected $description = 'Read a bounded migration inventory. Outputs counts and classifications only.';

    public function handle(): int
    {
        $after = filter_var($this->option('after'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($after === false) {
            return self::INVALID;
        }

        $out = ['after' => $after, 'observed_utc' => now('UTC')->toIso8601String()];
        foreach (['app.url', 'app.asset_url', 'session.domain', 'mail.from.address'] as $key) {
            $value = strtolower(trim((string) config($key)));
            $out['config'][$key] = match (true) {
                $value === '' => 'unset',
                str_contains($value, 'taxnest.com.pk') => 'legacy-reference',
                $key === 'session.domain' && in_array($value, ['taxnest.pk', '.taxnest.pk'], true) => 'primary-scope',
                $key === 'mail.from.address' && filter_var($value, FILTER_VALIDATE_EMAIL) && str_ends_with($value, '@taxnest.pk') => 'primary',
                str_starts_with($key, 'app.') && in_array($value, ['https://taxnest.pk', 'https://taxnest.pk/'], true) => 'primary',
                $key === 'app.asset_url' && $value === '/' => 'relative',
                default => 'review',
            };
        }

        $complete = true;
        $next = [];
        $cutoff = now()->subMinutes(2);
        $ends = [];
        $fields = [
            'system_settings' => ['value'],
            'app_updates' => ['points', 'image_path'],
            'companies' => ['fbr_sandbox_url', 'fbr_production_url', 'pra_proxy_url'],
            'pos_agent_devices' => ['agent_version', 'last_seen_at'],
        ];
        foreach ($fields as $table => $columns) {
            try {
                if (! Schema::hasTable($table) || ! Schema::hasColumns($table, ['id', ...$columns])) {
                    $out['tables'][$table] = 'unknown-schema';
                    $complete = false;

                    continue;
                }
                $ids = DB::table($table)->where('id', '>', $after)->orderBy('id')->limit(501)->pluck('id');
                $end = $ids->take(500)->last() ?? $after;
                if ($ids->count() > 500) {
                    $next[] = $end;
                }
                $ends[$table] = $end;
            } catch (Throwable) {
                $out['tables'][$table] = 'unknown-read';
                $complete = false;
            }
        }
        $out['next_after'] = $next ? min($next) : null;
        foreach ($ends as $table => $end) {
            try {
                $query = DB::table($table)->where('id', '>', $after)->where('id', '<=', min($end, $out['next_after'] ?? $end));
                $counts = ['rows' => (clone $query)->count()];
                if ($table === 'pos_agent_devices') {
                    $counts['recent'] = (clone $query)->where('last_seen_at', '>', $cutoff)->count();
                    $counts['never_seen'] = (clone $query)->whereNull('last_seen_at')->count();
                    $counts['stale'] = (clone $query)->where('last_seen_at', '<=', $cutoff)->count();
                    $counts['version_1_0_0'] = (clone $query)->whereIn('agent_version', ['1.0.0', 'v1.0.0'])->count();
                } else {
                    foreach ($fields[$table] as $column) {
                        $counts['legacy_matches'][$column] = (clone $query)->whereRaw("LOWER($column) LIKE ?", ['%taxnest.com.pk%'])->count();
                    }
                }
                $out['tables'][$table] = $counts;
            } catch (Throwable) {
                $out['tables'][$table] = 'unknown-read';
                $complete = false;
            }
        }
        $this->line(json_encode($out, JSON_THROW_ON_ERROR));

        return $complete ? self::SUCCESS : self::FAILURE;
    }
}
