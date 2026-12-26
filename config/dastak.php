<?php

// Only server-managed, reviewed HR bindings. Empty and malformed configuration disables intake.
// Secret material stays on the worker. Only the token's SHA-256 digest is configured here.
$profiles = json_decode((string) env('HR_DASTAK_PROFILES_JSON', '{}'), true, 16);

return ['profiles' => is_array($profiles) ? $profiles : []];
