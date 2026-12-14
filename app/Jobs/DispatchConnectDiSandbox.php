<?php

namespace App\Jobs;

use App\Services\TaxNestConnect\DiSandboxDispatch;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Queue payload contains only the reservation ID. Duplicate deliveries consume no additional attempts. */
final class DispatchConnectDiSandbox implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 90;

    public function __construct(public int $inboxId) {}

    public function handle(DiSandboxDispatch $dispatch): void
    {
        $dispatch->send($this->inboxId);
    }
}
