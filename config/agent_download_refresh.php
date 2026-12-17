<?php

return [
    // Enable only after the owner-approved app deployment, using the existing
    // shared cache and a matching explicit opt-in for the GitHub job.
    'enabled' => env('AGENT_DOWNLOAD_REFRESH_ENABLED', false),
];
