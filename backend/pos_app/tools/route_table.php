<?php
/**
 * Prints docs/API.md from routes.php and reports routes whose controller/action is missing.
 *   php tools/route_table.php > ../../docs/API.md
 *   php tools/route_table.php --check      (exit 1 if any handler is missing)
 */

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

$routes = require dirname(__DIR__) . '/routes.php';
$check = in_array('--check', $argv, true);
$missing = [];
$groups = [];
foreach ($routes as $r) {
    [$method, $path, $handler, $perm, $scope] = $r;
    $o = $r[5] ?? [];
    [$cls, $act] = explode('@', $handler);
    if (!class_exists($cls) || !method_exists($cls, $act)) {
        $missing[] = "$method $path → $handler";
    }
    $seg = explode('/', trim($path, '/'))[1] ?? '';
    if ($seg === 'admin') {
        $seg = 'admin/' . (explode('/', trim($path, '/'))[2] ?? '');
    }
    $groups[$seg][] = [$method, $path, $handler, $perm, $scope, $o];
}
if ($check) {
    echo count($routes) . " routes, " . count($missing) . " without a handler\n";
    foreach ($missing as $m) {
        echo "  - $m\n";
    }
    exit($missing === [] ? 0 : 1);
}

$auth = static fn (array $o): string => $o['auth'] ?? 'tenant';
$idem = static function (string $m, array $o): string {
    if (isset($o['idem'])) {
        return $o['idem'];
    }
    return in_array($m, ['POST', 'PUT', 'PATCH', 'DELETE'], true) ? 'optional' : '—';
};
echo "# API reference\n\n";
echo "Generated from `pos_app/routes.php` by `tools/route_table.php` — do not edit by hand.\n\n";
echo "Base URL: `/api`. Every response uses the envelope `{success, data, message, errors, meta}`.\n";
echo "Auth modes: **tenant** (pos_at / pos_ak), **public**, **optional**, **device** (pos_dv till credential), **admin** (pos_sa), **refresh** (refresh token in body).\n";
echo "Flags: **pos** = allowed for PIN (till) grants, **api** = allowed for API keys (GET), **proof** = X-Device-Proof required, ";
echo "**step-up** = re-auth within 5 min, **tx=false** = not wrapped in the idempotency transaction, **sub** = exempt/readonly when the subscription lapsed.\n\n";
echo "Total routes: **" . count($routes) . "**\n\n";
ksort($groups);
foreach ($groups as $g => $rows) {
    echo "## /v1/$g\n\n| Method | Path | Handler | Permission | Scope | Auth | Idempotency | Flags |\n|---|---|---|---|---|---|---|---|\n";
    foreach ($rows as [$m, $p, $h, $perm, $scope, $o]) {
        $flags = [];
        foreach (['pos', 'api', 'proof', 'etag'] as $f) {
            if (!empty($o[$f])) {
                $flags[] = $f;
            }
        }
        if (!empty($o['stepup'])) {
            $flags[] = 'step-up';
        }
        if (isset($o['tx']) && $o['tx'] === false) {
            $flags[] = 'tx=false';
        }
        foreach (['sub', 'feature', 'limit', 'rate', 'period'] as $f) {
            if (isset($o[$f])) {
                $flags[] = "$f=" . $o[$f];
            }
        }
        printf("| %s | `%s` | %s | %s | %s | %s | %s | %s |\n", $m, $p, $h, $perm !== null ? '`' . str_replace('|', ' \| ', $perm) . '`' : '—',
            $scope ?? '—', $auth($o), $idem($m, $o), implode(', ', $flags));
    }
    echo "\n";
}
