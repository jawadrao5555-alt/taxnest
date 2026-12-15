<?php

return [
    // This is a static contract preview, not an entitlement or deployment switch.
    'preview' => false,
    'sandbox_management' => env('TAXNEST_CONNECT_DEVELOPER_SANDBOX_MANAGEMENT', false) === true,
    'production_management' => env('TAXNEST_CONNECT_DEVELOPER_PRODUCTION_MANAGEMENT', false) === true,
];
