<?php

return [
    // Sandbox control plane and independently authenticated receipt reads. No TLS issuance or production switch.
    'enabled' => env('TAXNEST_CONNECT_DOMAIN_SANDBOX', false) === true,
    'receipts_enabled' => env('TAXNEST_CONNECT_CUSTOM_DOMAIN_RECEIPTS', false) === true,
    'operator_dns_checks_enabled' => env('TAXNEST_CONNECT_STAGING_DNS_TXT_CHECKS', false) === true,
    'reserved_domains' => ['taxnest.pk', 'taxnest.com.pk'],
];
