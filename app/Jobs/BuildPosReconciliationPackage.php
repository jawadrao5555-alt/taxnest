<?php

namespace App\Jobs;

use App\Services\PosReconciliationPackage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class BuildPosReconciliationPackage implements ShouldQueue
{
    use Queueable;

    public $tries = 3;
    public $timeout = 300;

    public function __construct(public string $archiveId)
    {
    }

    public function handle(): void
    {
        PosReconciliationPackage::build($this->archiveId);
    }
}
