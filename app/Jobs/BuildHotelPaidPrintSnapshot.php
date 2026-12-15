<?php

namespace App\Jobs;

use App\Services\HotelPaidPrintSnapshot;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class BuildHotelPaidPrintSnapshot implements ShouldQueue
{
    use Queueable;

    public $tries = 3;
    public $timeout = 300;

    public function __construct(public string $snapshotId)
    {
    }

    public function handle(): void
    {
        HotelPaidPrintSnapshot::process($this->snapshotId);
    }
}
