<?php

namespace App\Jobs;

use App\Services\HotelPaidPrintSnapshot;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class BuildHotelPaidPrintSnapshot implements ShouldQueue
{
    use Queueable;

    // Delayed duplicate deliveries consume an attempt while waiting for a
    // dead worker's private lease to expire.
    public $tries = 8;
    public $timeout = 300;

    public function __construct(public string $snapshotId)
    {
    }

    public function handle(): void
    {
        $retryIn = HotelPaidPrintSnapshot::process($this->snapshotId);
        if ($retryIn > 0) $this->release($retryIn);
    }
}
