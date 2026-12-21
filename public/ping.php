<?php

declare(strict_types=1);

use UptimeMonitor\Web;

require dirname(__DIR__) . '/vendor/autoload.php';

// Heartbeat endpoint. Token via "Authorization: Bearer <token>" or POST field
// "token", never the query string (it would end up in access logs).
// Responses are terse and identical for unknown and invalid tokens.

Web::securityHeaders();
if (!Web::isHttps()) {
    http_response_code(403);
    exit;
}

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
$token = str_starts_with($auth, 'Bearer ') ? substr($auth, 7) : ($_POST['token'] ?? '');
$token = is_string($token) ? trim($token) : '';

$app = Web::boot();
$hostId = $token === '' ? null : $app->config->hostForToken($token);
if ($hostId === null) {
    http_response_code(401);
    exit;
}

try {
    $app->monitor->ping($hostId);
} catch (Throwable $e) {
    error_log("uptime-monitor: ping of host $hostId failed: " . $e->getMessage());
    http_response_code(500);
    exit;
}
http_response_code(204);
