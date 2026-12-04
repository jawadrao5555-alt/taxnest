<?php

return [
    // Sandbox control plane only. No Host routing, TLS issuance or production switch.
    'enabled' => env('TAXNEST_CONNECT_DOMAIN_SANDBOX', false) === true,
    'operator_dns_checks_enabled' => env('TAXNEST_CONNECT_STAGING_DNS_TXT_CHECKS', false) === true,
    'reserved_domains' => ['taxnest.pk', 'taxnest.com.pk'],
];
