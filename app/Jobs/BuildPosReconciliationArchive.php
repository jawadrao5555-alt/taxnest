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
        if (config('queue.default') !== 'sync') {
            if ($more) {
                self::dispatch($this->archiveId);
            } else {
                BuildPosReconciliationPackage::dispatch($this->archiveId);
            }
        }
    }
}
