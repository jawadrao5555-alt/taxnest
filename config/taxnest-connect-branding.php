<?php

return [
    // Staging-only preview. This does not activate fiscal or customer features.
    'preview_enabled' => false,
    'receipts_enabled' => env('TAXNEST_CONNECT_RECEIPT_BRANDING', false),
];
