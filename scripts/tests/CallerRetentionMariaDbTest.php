<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Invoked only by the disposable native supplemental job. */
final class CallerRetentionMariaDbTest extends TestCase
{
    public function test_caller_windows_and_writer_lock_in_disposable_mariadb(): void
    {
        config(['features.enable_caller_id_pruning' => true]);
        $database = getenv('TAXNEST_MARIADB_TEST_DATABASE');
        $this->assertSame('1', getenv('TAXNEST_REQUIRE_MARIADB_SCHEMA'));
        $this->assertSame('127.0.0.1', getenv('TAXNEST_MARIADB_TEST_HOST'));
        $this->assertMatchesRegularExpression('/^taxnest_rc_[a-z0-9_]+_probe$/D', $database);
        $config = [
            'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => getenv('TAXNEST_MARIADB_TEST_PORT'),
            'database' => $database, 'username' => getenv('TAXNEST_MARIADB_TEST_USERNAME'),
            'password' => getenv('TAXNEST_MARIADB_TEST_PASSWORD'),
        ];
        config(['database.connections.caller_probe' => $config, 'database.connections.caller_peer' => $config]);
        $original = DB::getDefaultConnection();
        DB::setDefaultConnection('caller_probe');
        \Illuminate\Support\Facades\Schema::clearResolvedInstance('db.schema');
        try {
            $this->assertSame($database, DB::selectOne('select database() as db')->db);
            $peer = DB::connection('caller_peer');
            $event = collect(app(Schedule::class)->events())->sole(
                fn ($event) => str_contains($event->command ?? '', 'caller-id:prune')
            );
            $this->assertTrue($event->withoutOverlapping);
            $this->assertTrue($event->mutex->create($event));
            $this->assertFalse($event->mutex->create($event));
            $lock = 'caller-prune:'.substr(hash('sha256', $database), 0, 40);
            $tables = ['pos_caller_events', 'pos_caller_dial_requests'];
            foreach ($tables as $table) {
                DB::statement("CREATE TABLE $table (id bigint unsigned primary key, company_id bigint unsigned,
                    ring_at datetime, created_at datetime, expires_at datetime, status varchar(12), delivered_at datetime,
                    key(company_id,id), key(company_id,status)) ENGINE=InnoDB");
                DB::statement("INSERT INTO $table SELECT seq,1,stamp,stamp,stamp,'expired',null
                    FROM (SELECT seq,if(seq%10000=0,now()-interval 4 day,now()) stamp FROM seq_1_to_100000) fixture");
            }

            $queries = [];
            $tested = false;
            DB::listen(function ($query) use (&$tested, &$queries, $peer, $event, $lock) {
                if (!$tested && str_contains($query->sql, 'AS acquired')) {
                    $tested = true;
                    $this->travel($event->expiresAt + 1)->minutes();
                    $this->assertTrue($event->mutex->create($event));
                    $this->assertSame(0, (int) $peer->selectOne('SELECT GET_LOCK(?,0) AS got', [$lock])->got);
                    $event->mutex->forget($event);
                    $this->travelBack();
                }
                if (str_starts_with($query->sql, 'select ') && str_contains($query->sql, 'force index')) {
                    $queries[] = [$query->sql, $query->bindings];
                }
            });

            foreach (['sparse', 'dense'] as $mode) {
                if ($mode === 'dense') {
                    foreach ($tables as $table) {
                        DB::statement("UPDATE $table SET created_at=now()-interval 4 day, ring_at=now()-interval 4 day, expires_at=now()-interval 4 day");
                    }
                }
                $queries = [];
                $start = hrtime(true);
                $this->assertSame(0, Artisan::call('caller-id:prune'));
                $ms = (hrtime(true) - $start) / 1e6;
                $this->assertSame($mode === 'dense' ? 'Removed 500 rings and 500 callbacks.' : 'Removed 0 rings and 0 callbacks.', trim(Artisan::output()));
                $this->assertCount(2, $queries);
                foreach ($queries as [$sql, $bindings]) {
                    $plan = DB::select('ANALYZE '.$sql, $bindings)[0];
                    $this->assertSame('PRIMARY', $plan->key);
                    $this->assertLessThanOrEqual(5000, (float) $plan->r_rows);
                    printf("Caller %s %s: %s rows=%s batch_ms=%.2f\n", $mode, $plan->table, $plan->type, $plan->r_rows, $ms);
                }
            }
            $this->assertTrue($tested);
            $this->assertSame(1, (int) $peer->selectOne('SELECT GET_LOCK(?,0) AS got', [$lock])->got);
            $this->assertSame(0, Artisan::call('caller-id:prune'));
            $this->assertStringContainsString('lock unavailable', Artisan::output());
            $peer->selectOne('SELECT RELEASE_LOCK(?)', [$lock]);

            // Block the next callback delete. The rings must roll back too.
            DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
            $peer->beginTransaction();
            $peer->selectOne('SELECT id FROM pos_caller_dial_requests WHERE id=5501 FOR UPDATE');
            try {
                Artisan::call('caller-id:prune');
                $this->fail('Expected a row lock timeout');
            } catch (QueryException $e) {
                $this->assertSame(1205, (int) $e->errorInfo[1]);
            } finally {
                $peer->rollBack();
            }
            $this->assertSame(1, (int) $peer->selectOne('SELECT IS_FREE_LOCK(?) AS available', [$lock])->available);
            foreach ($tables as $table) {
                $this->assertSame(99500, DB::table($table)->count());
            }
            $this->assertSame(0, Artisan::call('caller-id:prune'));
            $this->assertSame('Removed 500 rings and 500 callbacks.', trim(Artisan::output()));
        } finally {
            DB::setDefaultConnection($original);
            \Illuminate\Support\Facades\Schema::clearResolvedInstance('db.schema');
            DB::purge('caller_probe');
            DB::purge('caller_peer');
        }
    }
}
