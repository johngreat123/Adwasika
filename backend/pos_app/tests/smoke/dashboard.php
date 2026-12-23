<?php
/** Smoke: dashboard endpoints for the owner (all locations) and scope for a branch manager. Seed DB required. */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap.php';
require __DIR__ . '/ApiClient.php';
require __DIR__ . '/Smoke.php';

$base = $argv[1] ?? 'http://localhost/pos/backend/public_html/api';

// Branch manager (no MFA in the seed) sees only branch 2 + warehouse 4.
$m = new ApiClient($base);
$r = $m->call('POST', '/v1/auth/login', ['shop' => 'melcom-demo', 'identifier' => (string) DB::value('SELECT email FROM users WHERE id = 2'), 'password' => 'Password@123', 'device' => $m->device()]);
Smoke::check('manager login', ($r['body']['data']['status'] ?? '') === 'ok', $r['raw']);
$m->token = $r['body']['data']['access_token'] ?? null;

$r = $m->call('GET', '/v1/dashboard');
$d = $r['body']['data'] ?? [];
Smoke::check('dashboard loads', $r['status'] === 200 && count($d['sales_trend'] ?? []) === 7, $r['raw']);
Smoke::check('KPI fields present', isset($d['total_sales']['amount'], $d['branches_active']['count'], $d['warehouse_stock']['units'], $d['daily_transactions']['count']), $d);
Smoke::check('manager sees one branch', ($d['branches_active']['count'] ?? 0) === 1, $d['branches_active'] ?? null);
Smoke::check('recent products, no cost fields', count($d['recent_products'] ?? []) > 0 && !isset($d['recent_products'][0]['buy_price']), $d['recent_products'] ?? null);

$r = $m->call('GET', '/v1/dashboard/branches');
Smoke::check('branch cards limited to scope', $r['status'] === 200 && count($r['body']['data'] ?? []) === 1, $r['raw']);
$r = $m->call('GET', '/v1/dashboard/warehouses');
Smoke::check('warehouse cards limited to scope', $r['status'] === 200 && array_column($r['body']['data'] ?? [], 'id') === [4], $r['raw']);
$r = $m->call('GET', '/v1/dashboard?location_id=3');
Smoke::status('other branch via ?location_id', $r, 403, 'LOCATION_SCOPE_DENIED');

echo "\nSample: " . json_encode(['total_sales' => $d['total_sales'] ?? null, 'branches' => $d['branches_active'] ?? null, 'stock' => $d['warehouse_stock'] ?? null]) . "\n";
Smoke::finish();
