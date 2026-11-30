<?php

return [
    // This gate enables only synthetic intake. It cannot enable fiscal dispatch.
    'synthetic_intake_enabled' => env('LAB_IMS_VENDOR_SYNTHETIC_INTAKE_ENABLED', false),
    'synthetic_company_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('LAB_IMS_VENDOR_SYNTHETIC_COMPANIES', ''))))),
];
