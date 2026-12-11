<?php

declare(strict_types=1);

use App\Models\HrLeaveRequest;
use App\Models\HrOrganization;
use App\Models\User;
use App\Services\HrLeave;
use App\Services\HrPolicySettings;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

$name = (string) getenv('DB_DATABASE');
$socket = (string) getenv('DB_SOCKET');
if (getenv('APP_ENV') !== 'rc-mariadb' || getenv('TAXNEST_RC_NO_EXTERNAL_FISCAL') !== '1'
    || !preg_match('/^taxnest_rc_[a-z0-9_]+_full$/D', $name)
    || !str_starts_with($socket, '/tmp/taxnest-rc-mariadb-')
    || getenv('DB_HOST') !== '127.0.0.1') {
    throw new RuntimeException('HR quota race requires the isolated native MariaDB harness.');
}

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$db = DB::connection();
if ($db->getDriverName() !== 'mysql' || $db->getDatabaseName() !== $name
    || $db->getConfig('unix_socket') !== $socket || $db->getConfig('host') !== '127.0.0.1') {
    throw new RuntimeException('Resolved HR quota race database is not the guarded target.');
}

function waitFor(callable $predicate, string $failure, int $seconds = 15): void
{
    $deadline = hrtime(true) + $seconds * 1_000_000_000;
    do {
        clearstatcache();
        if ($predicate()) {
            return;
        }
        usleep(50_000);
    } while (hrtime(true) < $deadline);

    throw new RuntimeException($failure);
}

$leave = $app->make(HrLeave::class);
if (($argv[1] ?? '') === 'review') {
    [$script, $action, $dir, $lane, $workspace, $actor, $request] = $argv;
    if (!preg_match('~^/tmp/taxnest-hr-quota-[a-f0-9]{16}$~D', $dir) || !is_dir($dir)
        || !in_array($lane, ['first', 'second'], true)) {
        throw new RuntimeException('Invalid review synchronization path.');
    }

    $connectionId = (int) $db->selectOne('select connection_id() as id')->id;
    file_put_contents("$dir/$lane.id.tmp", (string) $connectionId);
    rename("$dir/$lane.id.tmp", "$dir/$lane.id");

    if ($lane === 'first') {
        DB::listen(static function (QueryExecuted $query) use ($dir): void {
            // This is the actual service's quota read. Hold the open transaction
            // after it observes the remaining day but before it consumes it.
            $sql = strtolower($query->sql);
            if (str_starts_with($sql, 'select') && str_contains($sql, 'hr_leave_requests')
                && str_contains($sql, 'starts_on') && in_array('approved', $query->bindings, true)) {
                touch("$dir/after-read");
                // The coordinator can spend one timeout on child startup
                // and another observing the database lock. Hold past both.
                waitFor(static fn () => is_file("$dir/release"), 'First review never received release.', 40);
            }
        });
    }

    try {
        $leave->decide((int) $workspace, (int) $actor, (int) $request, ['decision' => 'approved']);
        echo "approved\n";
    } catch (ValidationException $exception) {
        $messages = $exception->errors()['decision'] ?? [];
        if ($lane !== 'second' || !in_array('This request exceeds the available annual leave balance.', $messages, true)) {
            throw $exception;
        }
        echo "quota-denied\n";
    }

    exit;
}

$dir = '/tmp/taxnest-hr-quota-'.bin2hex(random_bytes(8));
if (!mkdir($dir, 0700)) {
    throw new RuntimeException('Could not create HR race synchronization directory.');
}
$children = [];
try {
    $workspace = HrOrganization::create(['name' => 'Synthetic native HR quota', 'timezone' => 'Asia/Karachi']);
    $member = static function (string $role) use ($workspace): User {
        $user = User::factory()->create(['is_active' => true]);
        $workspace->memberships()->create(['user_id' => $user->id, 'role' => $role, 'active' => true]);
        return $user;
    };
    $owner = $member('owner');
    $manager = $member('manager');
    $employee = $member('employee');
    $workspace->employees()->create([
        'user_id' => $employee->id, 'employee_number' => 'QUOTA-1', 'full_name' => 'Synthetic employee',
    ]);
    $jan = now('Asia/Karachi')->addYearNoOverflow()->startOfYear();
    $app->make(HrPolicySettings::class)->publish($workspace->id, $owner->id, [
        'effective_from' => $jan->toDateString(),
        'grace_minutes' => 5, 'absent_after_minutes' => 30, 'annual_leave_days' => 1,
    ]);
    $submit = static function (int $day) use ($leave, $workspace, $employee, $jan): HrLeaveRequest {
        $date = $jan->copy()->day($day)->toDateString();
        return $leave->submit($workspace->id, $employee->id, [
            'request_key' => (string) Str::uuid(),
            'starts_on' => $date, 'ends_on' => $date, 'category' => 'annual',
        ]);
    };
    $first = $submit(6);
    $second = $submit(8);
    $start = static function (string $lane, User $actor, HrLeaveRequest $request) use (
        $dir, $workspace, &$children
    ): Process {
        $command = [PHP_BINARY];
        $ini = php_ini_loaded_file();
        if ($ini !== false) {
            array_push($command, '-c', $ini);
        }
        array_push($command, __FILE__, 'review', $dir, $lane, (string) $workspace->id,
            (string) $actor->id, (string) $request->id);
        // Use the same configured PHP runtime and allow the coordinator to
        // finish both bounded wait phases before the subprocess times out.
        $process = new Process($command, null, null, null, 60);
        $children[] = $process;
        $process->start();
        return $process;
    };

    $one = $start('first', $owner, $first);
    waitFor(static fn () => is_file("$dir/after-read") || !$one->isRunning(), 'First review did not reach quota read.');
    if (!is_file("$dir/after-read")) {
        throw new RuntimeException('First review exited before its quota read.');
    }

    $two = $start('second', $manager, $second);
    waitFor(static fn () => is_file("$dir/second.id") || !$two->isRunning(), 'Second review did not connect.');
    if (!is_file("$dir/second.id")) {
        throw new RuntimeException('Second review exited before connecting.');
    }
    $firstId = (int) file_get_contents("$dir/first.id");
    $secondId = (int) file_get_contents("$dir/second.id");
    if ($firstId < 1 || $secondId < 1 || $firstId === $secondId) {
        throw new RuntimeException('Reviews did not use independent MariaDB connections.');
    }
    waitFor(static function () use ($db, $two, $firstId, $secondId): bool {
        if (!$two->isRunning()) {
            throw new RuntimeException('Second review exited while the first still held the quota open.');
        }
        return $db->selectOne(
            'select 1 as held from information_schema.INNODB_LOCK_WAITS w '
            .'join information_schema.INNODB_TRX r on r.trx_id = w.requesting_trx_id '
            .'join information_schema.INNODB_TRX b on b.trx_id = w.blocking_trx_id '
            .'where r.trx_mysql_thread_id = ? and b.trx_mysql_thread_id = ? limit 1',
            [$secondId, $firstId],
        ) !== null;
    }, 'No genuine InnoDB lock wait observed between the two reviews.');

    touch("$dir/release");
    if ($one->wait() !== 0 || trim($one->getOutput()) !== 'approved'
        || $two->wait() !== 0 || trim($two->getOutput()) !== 'quota-denied') {
        throw new RuntimeException('The two HR reviews did not produce approve/deny outcomes.');
    }
    $savedFirst = $first->refresh();
    $savedSecond = $second->refresh();
    if ($savedFirst->status !== 'approved' || (int) $savedFirst->decided_by !== $owner->id
        || $savedSecond->status !== 'requested' || $savedSecond->decided_by !== null
        || HrLeaveRequest::where('organization_id', $workspace->id)->where('status', 'approved')->count() !== 1) {
        throw new RuntimeException('Persisted HR quota decisions did not preserve the last-day invariant.');
    }
    echo "PASS: two native HR reviewers contend for one remaining day; one approved and one unchanged\n";
} finally {
    touch("$dir/release");
    foreach ($children as $child) {
        $child->stop(1);
    }
    foreach (glob("$dir/*") ?: [] as $file) {
        unlink($file);
    }
    rmdir($dir);
}
