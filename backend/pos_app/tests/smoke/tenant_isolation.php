<?php
/**
 * Shop isolation test: staff of one shop must never see or change another shop's data.
 *
 * For each pair (attacker shop → victim shop) it signs in as attacker staff and:
 *   1. calls every shop-side GET list route (with the victim's location / shop ids slipped into the
 *      query string) and checks no victim name, slug, email domain or staff number comes back;
 *   2. calls every route that takes an {id} with a real id that belongs to the victim shop and checks
 *      the answer is never a success;
 *   3. checks the victim shop's rows are byte-for-byte unchanged afterwards;
 *   4. checks a sign-in that names the victim shop with attacker credentials is refused.
 *
 *   php tests/smoke/tenant_isolation.php [api-base]
 *
 * Read-only for the victim shop by design; the only writes are the attackers' sign-ins.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap.php';
require __DIR__ . '/ApiClient.php';
require __DIR__ . '/Smoke.php';

$base = $argv[1] ?? 'http://localhost/pos/backend/public_html/api';
$routes = require dirname(__DIR__, 2) . '/routes.php';

/** Which table holds the id in /v1/<prefix>/{id}. Prefixes are matched longest first. */
const ID_TABLES = [
    'auth/grants' => 'auth_grants', 'users' => 'users', 'devices' => 'devices', 'api-keys' => 'api_keys',
    'notifications' => 'notifications', 'tax-components' => 'tax_components', 'tax-classes' => 'tax_classes',
    'locations' => 'locations', 'branches' => 'locations:branch', 'warehouses' => 'locations:warehouse',
    'invitations' => 'invitations', 'pin-resets' => 'pin_reset_requests', 'roles' => 'roles',
    'categories' => 'categories', 'products' => 'products', 'stock/product' => 'products',
    'stock/adjustments' => 'stock_adjustments', 'transfers' => 'stock_transfers',
    'transfer-variances' => 'transfer_variances', 'sales' => 'sales', 'held-sales' => 'held_sales',
    'shifts' => 'shifts', 'customers' => 'customers', 'suppliers' => 'suppliers',
    'purchase-orders' => 'purchase_orders', 'goods-receipts' => 'goods_receipts',
    'supplier-invoices' => 'supplier_invoices', 'expense-categories' => 'expense_categories',
    'expenses' => 'expenses', 'inventory-audits' => 'inventory_audits', 'report-filters' => 'saved_report_filters',
    'reconciliation/exceptions' => 'reconciliation_exceptions', 'settlements/statements' => 'provider_statements',
    'settlements/lines' => 'provider_statement_lines', 'fraud-alerts' => 'fraud_alerts', 'day-closures' => 'day_closures',
];
/** Victim tables fingerprinted before/after (business data an attacker would want to change). */
const WATCH = ['users', 'locations', 'products', 'product_stock', 'categories', 'sales', 'shifts', 'customers',
    'suppliers', 'purchase_orders', 'expenses', 'stock_transfers', 'stock_adjustments', 'inventory_audits',
    'roles', 'devices', 'settings', 'tax_components', 'tax_classes', 'expense_categories', 'held_sales',
    'pin_reset_requests', 'invitations', 'api_keys', 'supplier_invoices', 'day_closures', 'period_locks'];

function shopInfo(string $slug): array
{
    $s = DB::one('SELECT id, slug, name FROM shops WHERE slug = :s', ['s' => $slug]);
    if ($s === null) {
        fwrite(STDERR, "Shop $slug not found.\n");
        exit(2);
    }
    $email = (string) DB::value("SELECT email FROM users WHERE shop_id = :s AND email IS NOT NULL ORDER BY id LIMIT 1", ['s' => $s['id']]);
    $staff = (string) DB::value("SELECT staff_no FROM users WHERE shop_id = :s ORDER BY id LIMIT 1", ['s' => $s['id']]);
    return [
        'id' => (int) $s['id'], 'slug' => $s['slug'], 'name' => $s['name'],
        'domain' => substr($email, strpos($email, '@')),            // e.g. @melcomdemo.test
        'prefix' => substr($staff, 0, (int) strpos($staff, '-') + 1),  // e.g. MEL-
    ];
}

function fingerprint(int $shopId): array
{
    $out = [];
    foreach (WATCH as $t) {
        $rows = DB::all("SELECT * FROM `$t` WHERE shop_id = :s ORDER BY 1", ['s' => $shopId]);
        $out[$t] = md5(json_encode($rows));
    }
    return $out;
}

function victimId(string $prefix, int $shopId): ?int
{
    $spec = ID_TABLES[$prefix] ?? null;
    if ($spec === null) {
        return null;
    }
    [$table, $type] = array_pad(explode(':', $spec), 2, null);
    $sql = "SELECT id FROM `$table` WHERE shop_id = :s" . ($type ? ' AND type = :t' : '') . ' ORDER BY id LIMIT 1';
    $id = DB::value($sql, $type ? ['s' => $shopId, 't' => $type] : ['s' => $shopId]);
    return $id === null ? null : (int) $id;
}

function prefixOf(string $path): string
{
    $rest = substr($path, 4);                                 // strip "/v1/"
    $rest = substr($rest, 0, (int) strpos($rest, '/{'));
    return $rest;
}

function leaks(string $raw, array $victim): array
{
    $found = [];
    foreach (['name', 'slug', 'domain', 'prefix'] as $k) {
        if ($victim[$k] !== '' && stripos($raw, $victim[$k]) !== false) {
            $found[] = "$k \"{$victim[$k]}\"";
        }
    }
    return $found;
}

function signIn(string $slug, string $email): ApiClient
{
    DB::exec("DELETE FROM rate_limits WHERE bucket NOT IN ('api_default_shop', 'api_default_user')");
    $c = new ApiClient($GLOBALS['base']);
    $r = $c->call('POST', '/v1/auth/login', ['shop' => $slug, 'identifier' => $email, 'password' => 'Password@123', 'device' => $c->device()]);
    $c->token = $r['body']['data']['access_token'] ?? null;
    Smoke::check("signed in as $email", $c->token !== null, $r['raw']);
    return $c;
}

/** attacker shop slug, attacker emails, victim shop slug */
$pairs = [
    ['kumasi-fresh-mart', ['accounts@kumasi-fresh-mart.test', 'kumasi.manager@kumasi-fresh-mart.test', 'warehouse@kumasi-fresh-mart.test'], 'melcom-demo'],
    ['melcom-demo', ['tema.manager@melcomdemo.test', 'accounts@melcomdemo.test'], 'kumasi-fresh-mart'],
    ['cape-coast-pharmacy', ['accounts@cape-coast-pharmacy.test'], 'accra-electronics-hub'],
];

foreach ($pairs as [$atkSlug, $emails, $vicSlug]) {
    $atk = shopInfo($atkSlug);
    $vic = shopInfo($vicSlug);
    echo "\n==== {$atk['name']} staff → {$vic['name']} data\n";
    $before = fingerprint($vic['id']);
    $vicLoc = (int) DB::value('SELECT id FROM locations WHERE shop_id = :s ORDER BY id LIMIT 1', ['s' => $vic['id']]);

    // Signing in to the victim shop with attacker credentials must fail.
    DB::exec("DELETE FROM rate_limits WHERE bucket NOT IN ('api_default_shop', 'api_default_user')");
    $x = new ApiClient($base);
    $r = $x->call('POST', '/v1/auth/login', ['shop' => $vic['slug'], 'identifier' => $emails[0], 'password' => 'Password@123', 'device' => $x->device()]);
    Smoke::status("{$emails[0]} cannot sign in to {$vic['slug']}", $r, 401, 'INVALID_CREDENTIALS');

    foreach ($emails as $email) {
        echo "== as $email\n";
        $c = signIn($atk['slug'], $email);
        $listOk = 0;
        $idOk = 0;
        $skipped = [];
        foreach ($routes as $rt) {
            [$method, $path] = $rt;
            $opts = $rt[5] ?? [];
            $auth = $opts['auth'] ?? 'user';
            if ($auth !== 'user' || str_starts_with($path, '/v1/admin/') || str_starts_with($path, '/v1/auth/')
                || str_contains($path, '/stream') || str_contains($path, '/export') || str_contains($path, 'events/')) {
                continue;
            }
            if (!str_contains($path, '{')) {
                if ($method !== 'GET') {
                    continue;
                }
                // List / summary route: slip the victim's ids into the query and look for leaks.
                $q = '?location_id=' . $vicLoc . '&shop_id=' . $vic['id'] . '&shop=' . $vic['slug'] . '&branch_id=' . $vicLoc . '&warehouse_id=' . $vicLoc;
                $r = $c->call('GET', $path . $q);
                $l = leaks($r['raw'], $vic);
                Smoke::check("GET $path shows nothing of {$vic['slug']}", $l === [], ($l ? implode(', ', $l) . ' — ' : '') . substr($r['raw'], 0, 300));
                $listOk++;
                continue;
            }
            $prefix = prefixOf($path);
            if (preg_match('/\{(key|period|reference)\}/', $path)) {
                continue;                                    // not row ids (report keys, YYYY-MM, payment refs)
            }
            $id = victimId($prefix, $vic['id']);
            if ($id === null) {
                $skipped[$prefix] = true;
                continue;
            }
            $p = preg_replace('/\{[a-z_]+\}/', (string) $id, $path);
            $body = $method === 'GET' ? null : ['note' => 'isolation probe', 'reason' => 'isolation probe', 'location_ids' => [$vicLoc]];
            $r = $c->call($method, $p, $body, $method === 'GET' ? [] : ['idem' => Uuid::v4()]);
            $ok = $r['status'] >= 400;
            $l = leaks($r['raw'], $vic);
            Smoke::check("$method $p refused (got {$r['status']})", $ok && $l === [], substr($r['raw'], 0, 300));
            $idOk++;
        }
        echo "   checked $listOk list routes and $idOk id routes" . ($skipped ? '; no victim rows for: ' . implode(', ', array_keys($skipped)) : '') . "\n";
        $c->call('POST', '/v1/auth/signout', []);
    }

    $after = fingerprint($vic['id']);
    $changed = array_keys(array_diff_assoc($before, $after));
    Smoke::check("{$vic['name']} data unchanged", $changed === [], 'changed: ' . implode(', ', $changed));
}

Smoke::finish();
