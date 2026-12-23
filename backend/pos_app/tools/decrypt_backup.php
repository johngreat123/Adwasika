<?php
/**
 * Decrypt an encrypted backup ON A TRUSTED MACHINE (not the server — the private key must never be uploaded).
 *   php tools/decrypt_backup.php db-20261222-013000.sql.gz.enc backup-private.pem out.sql.gz [passphrase]
 * Then: gunzip out.sql.gz && mysql -u USER -p DBNAME < out.sql   (see docs/BACKUP_RESTORE_RUNBOOK.md)
 * Needs only PHP with openssl — no database connection.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc < 4) {
    fwrite(STDERR, "Usage: php decrypt_backup.php <file.enc> <private.pem> <out-file> [passphrase]\n");
    exit(2);
}
define('POS_APP_ROOT', dirname(__DIR__));
require POS_APP_ROOT . '/services/BackupService.php';
try {
    BackupService::decrypt($argv[1], (string) file_get_contents($argv[2]), $argv[3], $argv[4] ?? null);
    echo "Decrypted to {$argv[3]} (HMAC verified)\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Failed: ' . $e->getMessage() . "\n");
    exit(1);
}
