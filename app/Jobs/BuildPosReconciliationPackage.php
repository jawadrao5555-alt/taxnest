<?php

namespace App\Jobs;

use App\Services\PosReconciliationPackage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Throwable;

class BuildPosReconciliationPackage implements ShouldQueue
{
    use Queueable;

    // Database visibility is at least 360s, longer than the 300s worker
    // deadline. Leave room for hard deaths and lease-only redeliveries.
    public $tries = 8;
    public $timeout = 300;
    public ?string $requestId = null;

    public function __construct(public string $archiveId, ?string $requestId = null)
    {
        $this->requestId = $requestId;
    }

    public static function schedule(string $id, ?string $connection = null): void
    {
        $connection ??= config('queue.default');
        $configuration = config('queue.connections.'.$connection, []);
        if (($configuration['driver'] ?? $connection) === 'sync') return;
        $request = null;
        $dispatch = function () use ($id, $connection, &$request) {
            $request = PosReconciliationPackage::request($id);
            if ($request !== null) Bus::dispatch((new self($id, $request))->onConnection($connection));
        };
        try {
            if (($configuration['driver'] ?? null) === 'database' && !($configuration['after_commit'] ?? false)
                && in_array($configuration['connection'] ?? null, [null, DB::getDefaultConnection()], true)) {
                // The package request and DB queue insertion commit together;
                // a worker cannot consume a job whose request was not stored.
                DB::transaction($dispatch);
            } else {
                $dispatch();
            }
        } catch (Throwable $error) {
            if ($request !== null) PosReconciliationPackage::failRequest($id, $request, 0);
            report($error);
        }
    }

    public function handle(): void
    {
        // Queue payload UUID identifies older serialized commands too.
        $legacy = $this->job?->uuid();
        $owner = $this->requestId ?? PosReconciliationPackage::request($this->archiveId, $legacy, $legacy !== null);
        if ($owner === null) return;
        $retryIn = PosReconciliationPackage::build($this->archiveId, $owner, $this->attempts());
        if ($retryIn > 0) $this->release($retryIn);
    }

    public function failed(?Throwable $error): void
    {
        $owner = $this->requestId ?? $this->job?->uuid();
        if ($owner !== null) PosReconciliationPackage::failRequest($this->archiveId, $owner, $this->attempts());
    }
}
