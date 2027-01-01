<?php

if (function_exists('opcache_reset')) {
    $versionFile = dirname(__DIR__) . '/storage/framework/.deploy_version';
    $currentVersion = '20260402_v6';
    $lastVersion = file_exists($versionFile) ? file_get_contents($versionFile) : '';
    if ($lastVersion !== $currentVersion) {
        opcache_reset();
        file_put_contents($versionFile, $currentVersion);
    }
}

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    // Pre-rendered HTML is useful for navigation, but is not a successful JSON read.
    // Only this pre-bootstrap response certifies the handler never ran.
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (in_array($method, ['GET', 'HEAD'], true)
        && (str_contains(strtolower($_SERVER['HTTP_ACCEPT'] ?? ''), '/json')
            || str_contains(strtolower($_SERVER['HTTP_ACCEPT'] ?? ''), '+json')
            || strcasecmp($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '', 'XMLHttpRequest') === 0)) {
        http_response_code(503);
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        header('Retry-After: 4');
        if ($method === 'GET') {
            echo '{"success":false,"error":"deploy_maintenance"}';
        }
        exit;
    }
    require $maintenance;
}

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

$app->handleRequest(Request::capture());
