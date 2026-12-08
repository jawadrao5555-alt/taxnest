<?php

return [
    // Owner-operated deployment controls. Neither a subscription nor a setup
    // case can set these. Each branch also needs separate reviewed device proof.
    'sandbox_enabled' => (bool) env('LAB_IMS_SANDBOX_ENABLED', false),
    'production_enabled' => (bool) env('LAB_IMS_PRODUCTION_ENABLED', false),
];
