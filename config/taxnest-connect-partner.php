<?php

return [
    'reseller_sandbox' => env('TAXNEST_CONNECT_RESELLER_SANDBOX', false) === true,
    'enabled' => env('TAXNEST_CONNECT_PARTNER_ENABLED', false),
];
