<?php

// Sandbox-only deployment inputs. POS ID and Agent authorization still belong
// to the reviewed Lab branch, never to this map or the caller's request.
$serviceMaps = env('TAXNEST_CONNECT_LAB_SERVICE_MAPS', '{}');
$serviceMaps = is_string($serviceMaps) ? json_decode($serviceMaps, true, 12) : null;

$saleProfiles = env('TAXNEST_CONNECT_IMS_SALE_PROFILES', '{}');
$saleProfiles = is_string($saleProfiles) ? json_decode($saleProfiles, true, 12) : null;

return [
    // Reviewed external sale scopes are independent of Lab and never enable production.
    'ims_sale_profiles' => is_array($saleProfiles) ? $saleProfiles : [],
    'enabled' => env('TAXNEST_CONNECT_SANDBOX_ENABLED', false) === true,
    // Separate from intake; app and device checks still gate every claim.
    'lab_ims_pilot' => env('TAXNEST_CONNECT_LAB_IMS_SANDBOX_PILOT', false) === true,
    'lab_service_maps' => is_array($serviceMaps) ? $serviceMaps : [],
    // Internal localhost/test rehearsal only. No public enrollment route.
    'lab_enrollment' => false,
];
