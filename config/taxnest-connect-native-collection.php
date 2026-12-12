<?php

$input = env('TAXNEST_CONNECT_NATIVE_COLLECTION_PROFILES', '{}');
$profiles = is_string($input) ? json_decode($input, true, 12) : null;

return ['enabled' => env('TAXNEST_CONNECT_NATIVE_COLLECTION_SANDBOX', false) === true,
    'profiles' => is_array($profiles) ? $profiles : []];
