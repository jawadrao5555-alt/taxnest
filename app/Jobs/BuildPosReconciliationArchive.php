<?php

namespace App\Jobs;

use App\Services\PosReconciliationArchive;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class BuildPosReconciliationArchive implements ShouldQueue
{
    use Queueable;

    public $tries = 3;
    public $timeout = 60;

    public function __construct(public string $archiveId)
    {
    }

    public function handle(): void
    {
        $more = PosReconciliationArchive::advance($this->archiveId);
        $connection = $this->connection ?? config('queue.default');
        $driver = config("queue.connections.{$connection}.driver", $connection);
        if ($driver !== 'sync') {
            if ($more) {
                self::dispatch($this->archiveId)->onConnection($connection);
            } else {
                BuildPosReconciliationPackage::schedule($this->archiveId, $connection);
            }
        }
    }
}
