<?php
/**
 * Local development only: drop and re-create the configured database, import
 * database/database.sql, and (with --demo) load the demo data set.
 *
 *   php pos_app/tools/reset_db.php          clean seed (3 sample sales)
 *   php pos_app/tools/reset_db.php --demo   seed + 30 days of demo trading + demo shops
 *
 * After a reset every account must enrol its authenticator app again on first sign-in.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}
if (Config::get('app.env') === 'production') {
    fwrite(STDERR, "Refusing to reset a production database.\n");
    exit(1);
}

$db = Config::get('db');
$name = (string) $db['name'];
if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
    fwrite(STDERR, "Unexpected database name.\n");
    exit(1);
}
$sqlFile = dirname(__DIR__, 3) . '/database/database.sql';
if (!is_file($sqlFile)) {
    $sqlFile = dirname(__DIR__, 2) . '/database/database.sql';
}
if (!is_file($sqlFile)) {
    fwrite(STDERR, "database/database.sql not found.\n");
    exit(1);
}

$mysql = 'mysql';
foreach (['C:/xampp/mysql/bin/mysql.exe', '/opt/lampp/bin/mysql', '/Applications/XAMPP/xamppfiles/bin/mysql'] as $candidate) {
    if (is_file($candidate)) {
        $mysql = $candidate;
        break;
    }
}
$args = ' -h' . escapeshellarg((string) ($db['host'] ?? '127.0.0.1')) . ' -P' . (int) ($db['port'] ?? 3306) . ' -u' . escapeshellarg((string) $db['user']);
if ((string) ($db['pass'] ?? '') !== '') {
    $args .= ' -p' . escapeshellarg((string) $db['pass']);
}

echo "Resetting database `$name`…\n";
DB::disconnect();
$create = "DROP DATABASE IF EXISTS `$name`; CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;";
passthru(escapeshellarg($mysql) . $args . ' -e ' . escapeshellarg($create), $rc);
if ($rc !== 0) {
    fwrite(STDERR, "Could not re-create the database (is MySQL running?).\n");
    exit(1);
}
passthru(escapeshellarg($mysql) . $args . ' ' . escapeshellarg($name) . ' < ' . escapeshellarg($sqlFile), $rc);
if ($rc !== 0) {
    fwrite(STDERR, "Import failed.\n");
    exit(1);
}
echo "Imported database.sql.\n";

if (in_array('--demo', $argv, true)) {
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/seed_demo.php'), $rc);
    exit($rc);
}
