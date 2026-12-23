<?php
/**
 * Acceptance check: no PHP sessions, cookies or JWT anywhere in the code base, and no stray
 * debugging calls. Run: php backend/pos_app/tests/static_scan.php   (exit 1 on any finding)
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 3);
$rules = [
    'php' => [
        '/\bsession_(start|id|regenerate_id|destroy)\s*\(/' => 'PHP session call',
        '/\$_SESSION\b/'                                     => '$_SESSION',
        '/\bsetcookie\s*\(|\bsetrawcookie\s*\(/'             => 'cookie set',
        '/\$_COOKIE\b/'                                      => '$_COOKIE',
        '/\bJWT\b|firebase\\\\jwt|\bjwt_(encode|decode)\b/i' => 'JWT',
        '/\b(var_dump|print_r|dd)\s*\(/'                     => 'debug output',
        '/\/\/\s*TODO\b/'                                    => 'TODO marker',
    ],
    'js' => [
        '/document\.cookie/'                                 => 'document.cookie',
        '/\bjwt\b|jsonwebtoken|jwt-decode/i'                 => 'JWT',
        '/localStorage\.setItem\([^)]*(token|refresh)/i'     => 'token in localStorage',
        '/\/\/\s*TODO\b/'                                    => 'TODO marker',
        '/\bdebugger\b/'                                     => 'debugger statement',
    ],
];
$dirs = ['backend' => 'php', 'frontend/src' => 'js'];
$skip = ['/tests/static_scan.php', '/node_modules/', '/dist/', '/vendor/'];
$findings = 0;
$scanned = 0;

foreach ($dirs as $dir => $kind) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        $path = str_replace('\\', '/', $file->getPathname());
        $ext = strtolower($file->getExtension());
        if (($kind === 'php' && $ext !== 'php') || ($kind === 'js' && !in_array($ext, ['js', 'jsx', 'mjs'], true))) {
            continue;
        }
        foreach ($skip as $s) {
            if (str_contains($path, $s)) {
                continue 2;
            }
        }
        $scanned++;
        foreach (file($path) ?: [] as $no => $line) {
            $trim = ltrim($line);
            // Comments that explain the rule ("no cookies, no JWT") are allowed.
            $isComment = str_starts_with($trim, '*') || str_starts_with($trim, '/*') || (str_starts_with($trim, '//') && !preg_match('/\/\/\s*TODO\b/', $trim)) || str_starts_with($trim, '#');
            foreach ($rules[$kind] as $re => $label) {
                if ($isComment && $label !== 'TODO marker') {
                    continue;
                }
                if (preg_match($re, $line)) {
                    $findings++;
                    printf("%s:%d  %s\n    %s\n", substr($path, strlen($root) + 1), $no + 1, $label, trim($line));
                }
            }
        }
    }
}
printf("Scanned %d files: %s\n", $scanned, $findings === 0 ? 'no findings' : "$findings finding(s)");
exit($findings === 0 ? 0 : 1);
