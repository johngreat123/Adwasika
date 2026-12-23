<?php
/**
 * Application bootstrap — shared by the HTTP front controller, cron and the test runner.
 *
 *  - Class autoloader (no Composer): one class per file, looked up in a fixed list of folders.
 *  - Loads and validates config/config.php.
 *  - Converts PHP warnings/notices into exceptions so nothing fails silently.
 *
 * This file never starts a PHP session and never sets cookies (Section 3A.1).
 */

declare(strict_types=1);

define('POS_APP_ROOT', __DIR__);
if (!defined('POS_START')) {
    define('POS_START', microtime(true));
}

spl_autoload_register(static function (string $class): void {
    static $dirs = [
        'core', 'core/Exceptions', 'middleware',
        'services', 'services/PaymentGateway', 'services/SmsProvider', 'services/Reconciliation',
        'controllers', 'controllers/SuperAdmin',
    ];
    $class = ltrim($class, '\\');
    $pos = strrpos($class, '\\');
    if ($pos !== false) {
        $class = substr($class, $pos + 1);
    }
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $class)) {
        return;
    }
    foreach ($dirs as $dir) {
        $file = POS_APP_ROOT . '/' . $dir . '/' . $class . '.php';
        if (is_file($file)) {
            require $file;
            return;
        }
    }
});

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);
mb_internal_encoding('UTF-8');

set_error_handler(static function (int $no, string $str, string $file, int $line): bool {
    if (!(error_reporting() & $no)) {
        return false;
    }
    throw new ErrorException($str, 0, $no, $file, $line);
});

Config::load(POS_APP_ROOT . '/config/config.php');
date_default_timezone_set((string) Config::get('app.timezone', 'Africa/Accra'));
