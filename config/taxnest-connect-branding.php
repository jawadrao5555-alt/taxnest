<?php

return [
    // Staging-only preview. This does not activate fiscal or customer features.
    'preview_enabled' => false,
    'receipts_enabled' => env('TAXNEST_CONNECT_RECEIPT_BRANDING', false),
    'production_workspace' => env('TAXNEST_CONNECT_PRODUCTION_RECEIPT_ARTWORK', false) === true,
];
