<?php

// Sandbox-only deployment inputs. POS ID and Agent authorization still belong
// to the reviewed Lab branch, never to this map or the caller's request.
$serviceMaps = env('TAXNEST_CONNECT_LAB_SERVICE_MAPS', '{}');
$serviceMaps = is_string($serviceMaps) ? json_decode($serviceMaps, true, 12) : null;

$profile = static function (string $key): array {
    $raw = env($key, '{}');
    $decoded = is_string($raw) ? json_decode($raw, true, 12) : null;
    return is_array($decoded) ? $decoded : [];
};

// Retained public keys are a JSON list; malformed configuration fails closed.
$retiredImsKeys = env('TAXNEST_CONNECT_IMS_REVIEW_RETIRED_PUBLIC_KEYS', '[]');
$retiredImsKeys = is_string($retiredImsKeys) ? json_decode($retiredImsKeys, false, 12) : null;

return [
    'ims_review_retired_public_keys' => is_array($retiredImsKeys) && array_is_list($retiredImsKeys) ? $retiredImsKeys : [],
    'ims_review_public_key' => env('TAXNEST_CONNECT_IMS_REVIEW_PUBLIC_KEY', ''),
    'ims_production_dispatch' => env('TAXNEST_CONNECT_IMS_PRODUCTION_DISPATCH', false) === true,
    'ims_sale_profiles' => $profile('TAXNEST_CONNECT_IMS_SALE_PROFILES'),
    'di_sandbox_intake' => env('TAXNEST_CONNECT_DI_SANDBOX_INTAKE', false) === true,
    'di_sandbox_dispatch' => env('TAXNEST_CONNECT_DI_SANDBOX_DISPATCH', false) === true,
    'di_sandbox_profiles' => $profile('TAXNEST_CONNECT_DI_SANDBOX_PROFILES'),
    'di_sandbox_item_maps' => $profile('TAXNEST_CONNECT_DI_SANDBOX_ITEM_MAPS'),
    // The deployment custodian supplies this company- and branch-scoped profile from a retained private review record.
    // This configuration does not record provider acceptance or grant dispatch permission.
    'di_production_dispatch' => env('TAXNEST_CONNECT_DI_PRODUCTION_DISPATCH', false) === true,
    'di_production_profiles' => $profile('TAXNEST_CONNECT_DI_PRODUCTION_PROFILES'),
    'pra_cloud_production' => env('TAXNEST_CONNECT_PRA_CLOUD_PRODUCTION', false) === true,
    'pra_production_profiles' => $profile('TAXNEST_CONNECT_PRA_PRODUCTION_PROFILES'),
    'pra_cloud_sandbox' => env('TAXNEST_CONNECT_PRA_CLOUD_SANDBOX', false) === true,
    'pra_sandbox_profiles' => $profile('TAXNEST_CONNECT_PRA_SANDBOX_PROFILES'),
    'enabled' => env('TAXNEST_CONNECT_SANDBOX_ENABLED', false) === true,
    // Separate from intake; app and device checks still gate every claim.
    'lab_ims_pilot' => env('TAXNEST_CONNECT_LAB_IMS_SANDBOX_PILOT', false) === true,
    'lab_service_maps' => is_array($serviceMaps) ? $serviceMaps : [],
    // Staging setup requires its own private host and exactly one previously reviewed device.
    'lab_staging_setup' => env('TAXNEST_CONNECT_LAB_STAGING_SETUP', false) === true,
    'lab_staging_origin' => env('TAXNEST_CONNECT_LAB_STAGING_ORIGIN', ''),
    'lab_staging_ipv4' => env('TAXNEST_CONNECT_LAB_STAGING_IPV4', ''),
    'lab_staging_scope' => $profile('TAXNEST_CONNECT_LAB_STAGING_SCOPE'),
    'lab_enrollment' => env('TAXNEST_CONNECT_LAB_ENROLLMENT', false) === true,
];
