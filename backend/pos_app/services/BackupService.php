<?php
/**
 * Nightly database backup (and optional uploads archive):
 *   mysqldump --single-transaction  →  gzip (streamed)  →  envelope encryption  →  retention 7 daily / 4 weekly / 6 monthly  →  optional off-site copy.
 *
 * Encryption: a random AES-256 key encrypts the file (AES-256-CBC, streamed in 1 MiB blocks, HMAC-SHA256 over the ciphertext);
 * the AES+HMAC keys are wrapped with the RSA public key in config backup.recipient_cert. Only the holder of the private key
 * (kept OFF the server) can restore: php tools/decrypt_backup.php file.enc private.pem > dump.sql.gz
 * Without a certificate the backup is still written (gzip only, chmod 600) and the job output says "unencrypted" so Health shows it.
 *
 * File format "POSBK1": magic(6) | u16 wrapped-key length | wrapped key (RSA-OAEP of aesKey(32)+macKey(32)) | iv(16) | ciphertext | hmac(32)
 */

declare(strict_types=1);

final class BackupService
{
    public const MAGIC = 'POSBK1';
    private const BLOCK = 1048576;

    public static function run(): array
    {
        $dir = rtrim((string) Config::get('backup.dir', POS_APP_ROOT . '/storage/backups'), '/\\');
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create backup folder');
        }
        $stamp = gmdate('Ymd-His');
        $gz = "$dir/db-$stamp.sql.gz";
        $bytes = self::dump($gz);
        $out = ['file' => basename($gz), 'dump_bytes' => $bytes];
        $final = self::encryptIfPossible($gz, $out);
        $out['file'] = basename($final);
        $out['size'] = filesize($final);
        if (Config::get('backup.include_uploads', true)) {
            $up = self::archiveUploads($dir, $stamp);
            if ($up !== null) {
                $upFinal = self::encryptIfPossible($up, $out);
                $out['uploads_file'] = basename($upFinal);
            }
        }
        $out['deleted'] = self::retention($dir);
        $out['offsite'] = self::offsite($final);
        if (isset($upFinal) && $out['offsite'] !== 'none') {
            $out['offsite_uploads'] = self::offsite($upFinal);
        }
        AuditService::logAs('system', null, null, 'backup.created', 'backup', null, null, ['file' => $out['file'], 'size' => $out['size'], 'encrypted' => $out['encrypted'] ?? false], null);
        return $out;
    }

    /** Stream mysqldump output into a gzip file. The password goes in a temporary defaults file, never on the command line. */
    private static function dump(string $gzPath): int
    {
        $db = (array) Config::get('db');
        $cnf = tempnam(sys_get_temp_dir(), 'posdb');
        file_put_contents($cnf, "[client]\nuser=\"" . addcslashes((string) $db['user'], "\"\\") . "\"\npassword=\"" . addcslashes((string) $db['pass'], "\"\\")
            . "\"\nhost=\"" . $db['host'] . "\"\nport=" . (int) ($db['port'] ?? 3306) . "\n");
        @chmod($cnf, 0600);
        $bin = (string) Config::get('backup.mysqldump_path', 'mysqldump');
        $cmd = escapeshellarg($bin) . ' --defaults-extra-file=' . escapeshellarg($cnf)
            . ' --single-transaction --quick --routines --triggers --hex-blob --default-character-set=utf8mb4 --no-tablespaces ' . escapeshellarg((string) $db['name']);
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            @unlink($cnf);
            throw new RuntimeException('Cannot start mysqldump');
        }
        $gz = gzopen($gzPath, 'wb6');
        $total = 0;
        while (!feof($pipes[1])) {
            $chunk = fread($pipes[1], self::BLOCK);
            if ($chunk === false || $chunk === '') {
                continue;
            }
            $total += strlen($chunk);
            gzwrite($gz, $chunk);
        }
        gzclose($gz);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        @unlink($cnf);
        @chmod($gzPath, 0600);
        if ($code !== 0 || $total < 100) {
            @unlink($gzPath);
            throw new RuntimeException('mysqldump failed (exit ' . $code . '): ' . mb_substr(trim((string) $err), 0, 300));
        }
        return $total;
    }

    /**
     * One ZIP with both file stores: private/ (expense receipts, supplier documents — storage/private)
     * and public/ (shop logos, product images — public_html/uploads). Exports and tmp files are skipped.
     */
    private static function archiveUploads(string $dir, string $stamp): ?string
    {
        if (!class_exists('ZipArchive')) {
            return null;
        }
        $sources = [
            'private' => (string) Config::get('app.private_path'),
            'public'  => (string) Config::get('app.public_uploads_path'),
        ];
        $sources = array_filter($sources, static fn (string $p): bool => $p !== '' && is_dir($p));
        if ($sources === []) {
            return null;
        }
        $zipPath = "$dir/files-$stamp.zip";
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            return null;
        }
        $n = 0;
        foreach ($sources as $prefix => $src) {
            $base = strlen(rtrim(str_replace('\\', '/', $src), '/')) + 1;
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS)) as $f) {
                $path = str_replace('\\', '/', $f->getPathname());
                if (!$f->isFile() || str_contains($path, '/exports/') || str_contains($path, '/tmp/') || basename($path) === '.htaccess') {
                    continue;
                }
                $zip->addFile($f->getPathname(), $prefix . '/' . substr($path, $base));
                $n++;
            }
        }
        $zip->close();
        if ($n === 0) {
            @unlink($zipPath);
            return null;
        }
        @chmod($zipPath, 0600);
        return $zipPath;
    }

    private static function encryptIfPossible(string $path, array &$out): string
    {
        $cert = (string) Config::get('backup.recipient_cert', '');
        if ($cert === '' || !is_file($cert)) {
            $out['encrypted'] = false;
            $out['warning'] = 'unencrypted: no backup recipient certificate (see docs/BACKUP_RESTORE_RUNBOOK.md)';
            return $path;
        }
        $pub = openssl_pkey_get_public((string) file_get_contents($cert));
        if ($pub === false) {
            throw new RuntimeException('Backup certificate cannot be read');
        }
        $aes = random_bytes(32);
        $mac = random_bytes(32);
        if (!openssl_public_encrypt($aes . $mac, $wrapped, $pub, OPENSSL_PKCS1_OAEP_PADDING)) {
            throw new RuntimeException('Cannot wrap backup key');
        }
        $iv = random_bytes(16);
        $dest = $path . '.enc';
        $in = fopen($path, 'rb');
        $o = fopen($dest, 'wb');
        fwrite($o, self::MAGIC . pack('n', strlen($wrapped)) . $wrapped . $iv);
        $h = hash_init('sha256', HASH_HMAC, $mac);
        hash_update($h, $iv);
        $prev = $iv;
        $buf = '';
        while (!feof($in)) {
            $buf .= (string) fread($in, self::BLOCK);
            $full = intdiv(strlen($buf), 16) * 16;
            if (!feof($in) && $full > 0) {
                // Keep at least one partial block back so the final call can add padding.
                $take = strlen($buf) % 16 === 0 ? $full - 16 : $full;
                if ($take > 0) {
                    $ct = openssl_encrypt(substr($buf, 0, $take), 'aes-256-cbc', $aes, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $prev);
                    $buf = substr($buf, $take);
                    $prev = substr($ct, -16);
                    hash_update($h, $ct);
                    fwrite($o, $ct);
                }
            }
        }
        $ct = openssl_encrypt($buf, 'aes-256-cbc', $aes, OPENSSL_RAW_DATA, $prev);
        hash_update($h, $ct);
        fwrite($o, $ct);
        fwrite($o, hash_final($h, true));
        fclose($in);
        fclose($o);
        @chmod($dest, 0600);
        unlink($path);
        $out['encrypted'] = true;
        return $dest;
    }

    /** Decrypt a POSBK1 file with the private key, streaming to $destPath. Used by tools/decrypt_backup.php (off the server). */
    public static function decrypt(string $encPath, string $privatePem, string $destPath, ?string $passphrase = null): void
    {
        $key = openssl_pkey_get_private($privatePem, (string) $passphrase);
        if ($key === false) {
            throw new RuntimeException('Private key cannot be read');
        }
        $size = filesize($encPath);
        $in = fopen($encPath, 'rb');
        if (fread($in, 6) !== self::MAGIC) {
            throw new RuntimeException('Not a POS backup file');
        }
        $len = unpack('n', fread($in, 2))[1];
        $wrapped = fread($in, $len);
        if (!openssl_private_decrypt($wrapped, $keys, $key, OPENSSL_PKCS1_OAEP_PADDING)) {
            throw new RuntimeException('This private key does not match the backup');
        }
        [$aes, $mac] = [substr($keys, 0, 32), substr($keys, 32, 32)];
        $iv = fread($in, 16);
        $ctStart = 6 + 2 + $len + 16;
        $ctLen = $size - $ctStart - 32;
        // Verify the HMAC before writing anything.
        $h = hash_init('sha256', HASH_HMAC, $mac);
        hash_update($h, $iv);
        $left = $ctLen;
        while ($left > 0) {
            $chunk = fread($in, min(self::BLOCK, $left));
            $left -= strlen($chunk);
            hash_update($h, $chunk);
        }
        if (!hash_equals(hash_final($h, true), fread($in, 32))) {
            throw new RuntimeException('Backup file is damaged or was altered (HMAC mismatch)');
        }
        fseek($in, $ctStart);
        $o = fopen($destPath, 'wb');
        $prev = $iv;
        $left = $ctLen;
        while ($left > 0) {
            $chunk = fread($in, min(self::BLOCK, $left));
            $left -= strlen($chunk);
            $last = $left === 0;
            $pt = openssl_decrypt($chunk, 'aes-256-cbc', $aes, OPENSSL_RAW_DATA | ($last ? 0 : OPENSSL_ZERO_PADDING), $prev);
            if ($pt === false) {
                throw new RuntimeException('Decryption failed');
            }
            $prev = substr($chunk, -16);
            fwrite($o, $pt);
        }
        fclose($in);
        fclose($o);
    }

    /** Keep the newest 7 daily, the newest per ISO week for 4 weeks, the newest per month for 6 months. */
    public static function retention(string $dir): int
    {
        $deleted = 0;
        foreach (['db-', 'files-'] as $prefix) {
            $files = glob($dir . '/' . $prefix . '*') ?: [];
            rsort($files);
            $keep = [];
            $weeks = [];
            $months = [];
            $daily = 0;
            foreach ($files as $f) {
                if (!preg_match('/' . preg_quote($prefix, '/') . '(\d{8})-\d{6}/', basename($f), $m)) {
                    continue;
                }
                $ts = strtotime($m[1] . ' UTC');
                $w = gmdate('o-W', $ts);
                $mo = gmdate('Y-m', $ts);
                if ($daily < (int) Config::get('backup.keep_daily', 7)) {
                    $keep[$f] = true;
                    $daily++;
                }
                if (!isset($weeks[$w]) && count($weeks) < (int) Config::get('backup.keep_weekly', 4)) {
                    $weeks[$w] = true;
                    $keep[$f] = true;
                }
                if (!isset($months[$mo]) && count($months) < (int) Config::get('backup.keep_monthly', 6)) {
                    $months[$mo] = true;
                    $keep[$f] = true;
                }
            }
            foreach ($files as $f) {
                if (!isset($keep[$f]) && @unlink($f)) {
                    $deleted++;
                }
            }
        }
        return $deleted;
    }

    private static function offsite(string $file): string
    {
        $driver = (string) Config::get('backup.offsite.driver', 'none');
        if ($driver === 'none') {
            return 'none';
        }
        if ($driver === 'ftps') {
            $c = (array) Config::get('backup.offsite.ftps');
            $conn = @ftp_ssl_connect((string) $c['host'], (int) ($c['port'] ?? 21), 30);
            if ($conn === false || !@ftp_login($conn, (string) $c['user'], (string) $c['pass'])) {
                throw new RuntimeException('Off-site FTPS login failed');
            }
            ftp_pasv($conn, true);
            $ok = ftp_put($conn, rtrim((string) $c['dir'], '/') . '/' . basename($file), $file, FTP_BINARY);
            ftp_close($conn);
            if (!$ok) {
                throw new RuntimeException('Off-site FTPS upload failed');
            }
            return 'ftps';
        }
        if ($driver === 'email') {
            $c = (array) Config::get('backup.offsite.email');
            if (filesize($file) > (int) ($c['max_mb'] ?? 20) * 1048576) {
                return 'email skipped: file too large';
            }
            // Mailer is plain text only; the encrypted file is base64 armoured inside the body.
            $body = "Encrypted POS backup " . basename($file) . "\nSave the text between the markers as .b64 and run: base64 -d file.b64 > " . basename($file)
                . "\n-----BEGIN POS BACKUP-----\n" . chunk_split(base64_encode((string) file_get_contents($file)), 76, "\n") . "-----END POS BACKUP-----\n";
            if (!Mailer::send((string) $c['to'], 'POS backup ' . basename($file), $body)) {
                throw new RuntimeException('Off-site e-mail failed');
            }
            return 'email';
        }
        if ($driver === 's3') {
            $c = (array) Config::get('backup.offsite.s3');
            S3Upload::put($c, rtrim((string) ($c['prefix'] ?? ''), '/') . '/' . basename($file), $file);
            return 's3';
        }
        throw new RuntimeException('Unknown off-site driver ' . $driver);
    }
}

/** Minimal AWS Signature V4 PUT for S3-compatible storage (no SDK). */
final class S3Upload
{
    public static function put(array $c, string $key, string $file): void
    {
        $region = (string) ($c['region'] ?: 'us-east-1');
        $host = parse_url((string) $c['endpoint'], PHP_URL_HOST) ?: ('s3.' . $region . '.amazonaws.com');
        $uri = '/' . $c['bucket'] . '/' . implode('/', array_map('rawurlencode', explode('/', $key)));
        $now = gmdate('Ymd\THis\Z');
        $date = substr($now, 0, 8);
        $hash = hash_file('sha256', $file);
        $headers = ['host' => $host, 'x-amz-content-sha256' => $hash, 'x-amz-date' => $now];
        ksort($headers);
        $canonHeaders = '';
        foreach ($headers as $k => $v) {
            $canonHeaders .= $k . ':' . $v . "\n";
        }
        $signed = implode(';', array_keys($headers));
        $canon = "PUT\n$uri\n\n$canonHeaders\n$signed\n$hash";
        $scope = "$date/$region/s3/aws4_request";
        $sts = "AWS4-HMAC-SHA256\n$now\n$scope\n" . hash('sha256', $canon);
        $k = hash_hmac('sha256', 'aws4_request', hash_hmac('sha256', 's3', hash_hmac('sha256', $region, hash_hmac('sha256', $date, 'AWS4' . $c['secret_key'], true), true), true), true);
        $sig = hash_hmac('sha256', $sts, $k);
        $auth = "AWS4-HMAC-SHA256 Credential={$c['access_key']}/$scope, SignedHeaders=$signed, Signature=$sig";
        $ch = curl_init('https://' . $host . $uri);
        $fh = fopen($file, 'rb');
        curl_setopt_array($ch, [CURLOPT_PUT => true, CURLOPT_INFILE => $fh, CURLOPT_INFILESIZE => filesize($file), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 300,
            CURLOPT_HTTPHEADER => ['Authorization: ' . $auth, 'x-amz-content-sha256: ' . $hash, 'x-amz-date: ' . $now]]);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        fclose($fh);
        if ($code < 200 || $code >= 300) {
            throw new RuntimeException('S3 upload failed with HTTP ' . $code);
        }
    }
}
