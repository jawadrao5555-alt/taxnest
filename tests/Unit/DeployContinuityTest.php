<?php

namespace Tests\Unit;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class DeployContinuityTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/deploy-check-'.bin2hex(random_bytes(8));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_front_controller_distinguishes_maintenance_from_json_success(): void
    {
        mkdir($this->dir.'/public');
        mkdir($this->dir.'/storage/framework', 0700, true);
        copy(dirname(__DIR__, 2).'/public/index.php', $this->dir.'/public/index.php');
        file_put_contents($this->dir.'/storage/framework/maintenance.php', '<?php http_response_code(200); echo "<html>Updating</html>"; exit;');
        $entry = <<<'PHP'
            $_SERVER['REQUEST_METHOD'] = $argv[1];
            $_SERVER['HTTP_ACCEPT'] = $argv[2];
            register_shutdown_function(static fn () => fwrite(STDERR, (string) http_response_code()));
            require 'public/index.php';
            PHP;
        foreach ([
            ['GET', 'application/json', '503', '{"success":false,"error":"deploy_maintenance"}'],
            ['GET', 'application/problem+json', '503', '{"success":false,"error":"deploy_maintenance"}'],
            ['HEAD', 'application/json', '503', ''],
            ['GET', 'text/html', '200', '<html>Updating</html>'],
            ['POST', 'application/json', '200', '<html>Updating</html>'],
        ] as [$method, $accept, $code, $body]) {
            $p = new Process([PHP_BINARY, '-r', $entry, $method, $accept], $this->dir);
            $p->mustRun();
            self::assertSame($code, $p->getErrorOutput());
            self::assertSame($body, $p->getOutput());
        }
    }

    public function test_route_cache_command_clears_only_disposable_candidate_and_boots_it(): void
    {
        $pending = $this->dir.'/candidate.php';
        $build = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
            $kernel->bootstrap();
            if ($app->getCachedRoutesPath() !== $argv[1]) exit(11);
            if ($argv[2] === 'build') exit($kernel->call('route:cache'));
            if (!$app->routesAreCached() || !$app['router']->has('pos.restaurant.table-status')) exit(12);
            PHP;
        foreach (['build', 'verify'] as $phase) {
            $p = new Process([PHP_BINARY, '-r', $build, $pending, $phase], dirname(__DIR__, 2), [
                'APP_ROUTES_CACHE' => $pending, 'APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:',
            ]);
            $p->mustRun();
            self::assertFileExists($pending);
        }
    }

    public function test_reader_across_atomic_publication_sees_only_complete_files(): void
    {
        $script = file_get_contents(dirname(__DIR__, 2).'/scripts/lib/live-remote-apply.sh');
        self::assertStringNotContainsString('artisan route:clear', $script);
        self::assertLessThan(strpos($script, 'composer install --'), strpos($script, 'export APP_ROUTES_CACHE='));
        $active = $this->dir.'/routes-v7.php';
        $pending = $this->dir.'/candidate.php';
        file_put_contents($active, '<?php return 0;');
        $read = <<<'PHP'
            $seen = 0;
            do {
                clearstatcache();
                $n = require $argv[1];
                if (!is_int($n) || $n < $seen || $n > 12) exit(1);
                if (!isset($started)) { echo "ready\n"; $started = true; }
                $seen = $n;
                if ($seen === 12) exit(0);
                usleep(500);
            } while (microtime(true) - $_SERVER['REQUEST_TIME_FLOAT'] < 15);
            exit(2);
            PHP;
        $reader = new Process([PHP_BINARY, '-d', 'opcache.enable_cli=0', '-r', $read, $active]);
        $reader->start();
        try {
            self::assertTrue($reader->waitUntil(static fn ($type, $out) => str_contains($out, 'ready')));
            for ($i = 1; $i <= 12; $i++) {
                file_put_contents($pending, "<?php return $i;");
                (new Process([PHP_BINARY, dirname(__DIR__, 2).'/scripts/lib/publish-route-cache.php', $pending, $active]))->mustRun();
            }
            self::assertSame(0, $reader->wait(), $reader->getErrorOutput());
        } finally {
            $reader->stop();
        }
    }
}
