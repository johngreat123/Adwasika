<?php
/**
 * Apply pending database migrations (database/migrations/NNNN_description.sql), oldest first.
 * Each file runs once; applied files are recorded in schema_migrations with their SHA-256 so a
 * file edited after it was applied is reported instead of silently re-run.
 *
 * Usage (cPanel Terminal, or a one-off cron job during an update):
 *   php /home/USER/pos_app/cron/migrate.php            apply everything pending
 *   php /home/USER/pos_app/cron/migrate.php --status   list applied / pending, change nothing
 *   php /home/USER/pos_app/cron/migrate.php --dir=/path/to/migrations
 *
 * Always take a backup first (docs/DEPLOYMENT.md step 12). MySQL commits DDL immediately, so a
 * migration that fails halfway must be fixed forward with a new migration file.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/bootstrap.php';

$opts = getopt('', ['status', 'dir::']);
$candidates = [
    isset($opts['dir']) && $opts['dir'] !== false ? (string) $opts['dir'] : null,
    dirname(__DIR__) . '/migrations',              // production: pos_app/migrations
    dirname(__DIR__, 3) . '/database/migrations',  // repository layout
];
$dir = null;
foreach ($candidates as $c) {
    if ($c !== null && is_dir($c)) {
        $dir = $c;
        break;
    }
}
if ($dir === null) {
    fwrite(STDERR, "No migrations folder found. Upload database/migrations to pos_app/migrations or pass --dir=.\n");
    exit(2);
}

DB::pdo()->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    filename VARCHAR(190) NOT NULL,
    checksum CHAR(64) NOT NULL,
    applied_at DATETIME NOT NULL,
    duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
    UNIQUE KEY uq_schema_migrations_filename (filename)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

$applied = [];
foreach (DB::all('SELECT filename, checksum, applied_at FROM schema_migrations ORDER BY filename') as $r) {
    $applied[$r['filename']] = $r;
}

$files = glob($dir . '/*.sql') ?: [];
$files = array_values(array_filter($files, static fn (string $f): bool => (bool) preg_match('/^\d{4}_[a-z0-9_]+\.sql$/', basename($f))));
sort($files, SORT_STRING);

$pending = [];
foreach ($files as $f) {
    $name = basename($f);
    $sum = hash_file('sha256', $f);
    if (isset($applied[$name])) {
        if (!hash_equals($applied[$name]['checksum'], $sum)) {
            fwrite(STDERR, "WARNING: $name was changed after it was applied on {$applied[$name]['applied_at']}. Write a new migration instead.\n");
        }
        if (isset($opts['status'])) {
            echo "applied  $name  ({$applied[$name]['applied_at']})\n";
        }
        continue;
    }
    $pending[] = [$f, $name, $sum];
}

if (isset($opts['status'])) {
    foreach ($pending as [, $name]) {
        echo "pending  $name\n";
    }
    echo count($pending) . " pending.\n";
    exit(0);
}
if ($pending === []) {
    echo "Database is up to date.\n";
    exit(0);
}

foreach ($pending as [$file, $name, $sum]) {
    $sql = (string) file_get_contents($file);
    $t0 = microtime(true);
    echo "Applying $name ... ";
    try {
        // PDO (emulated prepares) runs a multi-statement script in one call; drain every result set
        // so an error in a later statement is raised here.
        $stmt = DB::pdo()->query($sql);
        if ($stmt !== false) {
            do {
                // nothing to read
            } while ($stmt->nextRowset());
            $stmt->closeCursor();
        }
    } catch (Throwable $e) {
        echo "FAILED\n";
        fwrite(STDERR, $e->getMessage() . "\n");
        Logger::exception($e, ['where' => 'cron/migrate.php', 'file' => $name]);
        exit(1);
    }
    $ms = (int) round((microtime(true) - $t0) * 1000);
    DB::insert('schema_migrations', ['filename' => $name, 'checksum' => $sum, 'applied_at' => Clock::now(), 'duration_ms' => $ms]);
    echo "ok ({$ms} ms)\n";
}
echo count($pending) . " migration(s) applied.\n";
