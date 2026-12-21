<?php

namespace Tests\Support;

/** Isolated real queue runner for file-backed synthetic report fixtures. */
trait RunsReportArchiveProofWorker
{
    private function runReportArchiveProofWorker(string $dir, string $database, string $storage, int $jobs): void
    {
        $views = $storage.'/framework/views';
        $this->assertTrue(is_dir($views) || mkdir($views, 0700, true));
        $script = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->loadEnvironmentFrom('.never-load-real-taxnest-env');
        $app->useStoragePath($argv[1]);
        $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
        $kernel->bootstrap();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $argv[2],
            'database.connections.sqlite.url' => null,
            'queue.default' => 'database',
            'queue.connections.database.connection' => 'sqlite',
            'queue.connections.database.queue' => 'archive-proof',
            'queue.connections.database.retry_after' => 360,
            'queue.failed.driver' => 'null',
            'filesystems.disks.local.root' => $argv[1],
            'cache.default' => 'array',
        ]);
        if (app()->bound('currentCompanyId')) exit(98);
        exit($kernel->call('queue:work', [
            'connection' => 'database', '--queue' => 'archive-proof', '--sleep' => 0, '--tries' => 1,
            '--max-jobs' => (int) $argv[3], '--max-time' => 90, '--timeout' => 75, '--stop-when-empty' => true,
        ], new Symfony\Component\Console\Output\ConsoleOutput()));
        PHP;
        $env = array_fill_keys(array_keys(getenv()), false);
        // Preserve the existing CI egress guard in the worker, not app credentials.
        unset($env['LD_PRELOAD'], $env['RC_SAFE_RUN']);
        $env = array_replace($env, [
            'APP_ENV' => 'testing', 'APP_KEY' => 'base64:'.base64_encode(str_repeat('t', 32)),
            'APP_CONFIG_CACHE' => $dir.'/no-config-cache.php',
            'APP_ROUTES_CACHE' => $dir.'/no-routes-cache.php',
            'APP_EVENTS_CACHE' => $dir.'/no-events-cache.php',
            'APP_URL' => 'http://127.0.0.1', 'BROADCAST_CONNECTION' => 'null',
            'TAXNEST_RC_NO_EXTERNAL_FISCAL' => '1',
            'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database, 'QUEUE_CONNECTION' => 'database',
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'LOG_CHANNEL' => 'stderr', 'MAIL_MAILER' => 'array',
        ]);
        $process = new \Symfony\Component\Process\Process(
            [PHP_BINARY, '-r', $script, $storage, $database, (string) $jobs], base_path(), $env, null, 105,
        );
        $process->mustRun();
        $this->assertStringNotContainsString('FAIL', $process->getOutput());
    }
}
