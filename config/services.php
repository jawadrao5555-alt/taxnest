<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'openai' => [
        'key' => env('OPENAI_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'pra' => [
        // Shared secret for the nestpay PRA relay (X-Relay-Token header).
        // Actual value lives ONLY in live .env / relay host env — never in the repo.
        'relay_token' => env('PRA_RELAY_TOKEN', ''),
        // Exact HTTPS relay hostnames approved by operations. A company setting
        // is never an authority to forward a production PRA token to an
        // arbitrary URL (including a LAN/metadata address). Comma-separated
        // PRA_RELAY_TRUSTED_HOSTS; deliberately empty until configured.
        'relay_trusted_hosts' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('PRA_RELAY_TRUSTED_HOSTS', ''))
        ))),
        // Optional host:443:IP cURL resolver pins for approved relay hosts.
        // This is operations configuration (never tenant data); it permits a
        // fixed relay DNS answer without widening the URL host allowlist.
        'relay_resolve' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('PRA_RELAY_RESOLVE', ''))
        ))),
    ],

    'cloudflare' => [
        'monitoring_enabled' => env('CLOUDFLARE_MONITORING_ENABLED', false),
        // API token with Zone Settings Edit permission (auto-fix Rocket Loader).
        'api_token' => env('CLOUDFLARE_API_TOKEN', ''),
        'zone_id' => env('CLOUDFLARE_ZONE_ID', ''),
    ],

    'uptime_watch' => [
        // Public URL probed through public DNS by site:uptime-watch. Deliberately not
        // APP_URL: dev/staging point APP_URL at the workspace, and the watchdog
        // must always measure the real live site.
        'url' => env('UPTIME_WATCH_URL', 'https://taxnest.pk/up'),
        // Origin IP for the direct HTTPS probe. Since the move to our own
        // Islamabad server there is no cPanel hostname to resolve, so this must
        // be pinned in .env — the old fallback would guess a name that either
        // does not exist or points somewhere else entirely, and the watchdog
        // would then cry ORIGIN-DOWN while the site is perfectly healthy.
        'origin_ip' => env('UPTIME_WATCH_ORIGIN_IP', ''),
    ],

    'vapid' => [
        'public'  => env('VAPID_PUBLIC_KEY'),
        'private' => env('VAPID_PRIVATE_KEY'),
        'subject' => env('VAPID_SUBJECT', 'mailto:support@taxnest.pk'),
    ],

    'fcm' => [
        // Firebase service-account credential for rider-app push (Task #1106).
        // Preferred on cPanel live: upload the service-account JSON file to
        // storage/app/firebase/rider-fcm.json (outside the public repo; the
        // whole storage/app dir is gitignored). Alternatively paste the JSON
        // (raw or base64) into FIREBASE_CREDENTIALS_JSON in .env.
        // Missing credential = push silently disabled; 15-min poll fallback
        // keeps working. NEVER commit the JSON — repo is public.
        'credentials_file' => env('FIREBASE_CREDENTIALS_FILE', storage_path('app/firebase/rider-fcm.json')),
        'credentials_json' => env('FIREBASE_CREDENTIALS_JSON', ''),
    ],

];
