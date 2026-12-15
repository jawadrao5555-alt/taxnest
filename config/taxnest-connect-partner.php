<?php

return [
    'artwork_sandbox' => env('TAXNEST_CONNECT_PARTNER_ART_SANDBOX', false) === true,
    'reseller_sandbox' => env('TAXNEST_CONNECT_RESELLER_SANDBOX', false) === true,
    'reseller_production' => env('TAXNEST_CONNECT_RESELLER_PRODUCTION', false) === true,
    'enabled' => env('TAXNEST_CONNECT_PARTNER_ENABLED', false),
];
