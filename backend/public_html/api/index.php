<?php
/**
 * API front controller. Everything else lives in ../../pos_app (outside the web root on cPanel).
 * No sessions, no cookies.
 */

declare(strict_types=1);

define('POS_START', microtime(true));

$bootstrap = dirname(__DIR__, 2) . '/pos_app/bootstrap.php';
if (!is_file($bootstrap)) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo '{"success":false,"data":null,"message":"Server is not configured.","errors":{"code":"APP_MISSING"},"meta":null}';
    exit;
}

try {
    require $bootstrap;
} catch (Throwable $e) {
    error_log('POS bootstrap failed: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo '{"success":false,"data":null,"message":"Server configuration error.","errors":{"code":"CONFIG_ERROR"},"meta":null}';
    exit;
}

Kernel::handleGlobals();
