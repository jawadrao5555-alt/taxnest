<?php

return [
    // Owner enables the protected publisher separately after deployment.
    // Disabling it freezes the current manifest rather than silently reverting.
    'publication_enabled' => env('TAXNEST_ANDROID_WEBSITE_PUBLISH_ENABLED', false),
    'oidc_audience' => 'taxnest-download-publication',
];
