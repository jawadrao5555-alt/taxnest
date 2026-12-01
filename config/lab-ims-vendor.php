<?php

return [
    // This gate enables only synthetic intake. It cannot enable fiscal dispatch.
    'synthetic_intake_enabled' => env('LAB_IMS_VENDOR_SYNTHETIC_INTAKE_ENABLED', false),
    'synthetic_company_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('LAB_IMS_VENDOR_SYNTHETIC_COMPANIES', ''))))),
    'fiscal' => [
        'sandbox_enabled' => env('LAB_IMS_VENDOR_FISCAL_SANDBOX_ENABLED', false),
        'production_enabled' => env('LAB_IMS_VENDOR_FISCAL_PRODUCTION_ENABLED', false),
        // Server-only review and scope: [environment][company ID][branch ID][service code].
        // This is mapping metadata, never API tokens or vendor input.
        'service_maps' => json_decode((string) env('LAB_IMS_VENDOR_FISCAL_SERVICE_MAPS', '{}'), true),
    ],
];
