<?php

namespace App\Services\TaxNestConnect;

/** Deployment flags cannot authorize a Connect sandbox write from a production process. */
final class SandboxRuntime
{
    public static function permitsNewWork(): bool
    {
        return app()->environment(['local', 'testing', 'staging']);
    }
}
