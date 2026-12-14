<?php

// Staging purchases use fictional quotes and bank evidence. A production
// process ignores all three opt-ins even if staging settings were copied.
$rehearsal = in_array(env('APP_ENV', 'production'), ['local', 'testing', 'staging'], true)
    && env('TAXNEST_CONNECT_BILLING_REHEARSAL', false) === true;

return [
    'enabled' => $rehearsal,
    'activation_enabled' => $rehearsal && env('TAXNEST_CONNECT_TERM_REHEARSAL', false) === true,
    'purchase_enabled' => $rehearsal && env('TAXNEST_CONNECT_PURCHASE_REHEARSAL', false) === true,
    'finance_enabled' => $rehearsal && env('TAXNEST_CONNECT_FINANCE_REHEARSAL', false) === true,
    // Separate commissioning controls; do not reuse rehearsal flags in production.
    'production_purchase_enabled' => env('TAXNEST_CONNECT_PRODUCTION_PURCHASE', false) === true,
    'production_usage_enabled' => env('TAXNEST_CONNECT_PRODUCTION_USAGE', false) === true,
    'production_purchase_company_ids' => env('TAXNEST_CONNECT_PRODUCTION_PURCHASE_COMPANY_IDS', ''),
    'admission_enabled' => false,
    'di_metering_enabled' => false,
];
