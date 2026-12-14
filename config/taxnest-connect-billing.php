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
    'admission_enabled' => false,
    'di_metering_enabled' => false,
];
