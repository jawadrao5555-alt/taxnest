<?php

namespace App\Services\TaxNestConnect;

final class CommercialRehearsal
{
    public static function enabled(): bool
    {
        return app()->environment('local', 'testing', 'staging')
            && config('taxnest-connect-billing.enabled') === true;
    }

    public static function finance(): bool
    {
        return self::enabled() && config('taxnest-connect-billing.finance_enabled') === true
            && config('taxnest-connect-billing.activation_enabled') === true
            && BankTransferClaim::enabled();
    }
}
