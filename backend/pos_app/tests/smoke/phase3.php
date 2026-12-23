<?php
/**
 * Phase 3 + Super Admin console smoke test against the SEED database.
 *
 *   php tests/smoke/phase3.php [base_url]
 *
 * Re-import database/database.sql first (owner and platform admin MFA get enrolled here).
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap.php';
require __DIR__ . '/ApiClient.php';
require __DIR__ . '/Smoke.php';

$base = $argv[1] ?? 'http://localhost/pos/backend/public_html/api';
$shop = 'melcom-demo';

function idem(): string
{
    return Uuid::v4();
}

function tenantLogin(string $base, string $shop, string $email): array
{
    $c = new ApiClient($base);
    $r = $c->call('POST', '/v1/auth/login', ['shop' => $shop, 'identifier' => $email, 'password' => 'Password@123', 'device' => $c->device()]);
    $d = $r['body']['data'] ?? [];
    $secret = null;
    if (in_array($d['status'] ?? '', ['mfa_enroll_required', 'mfa_required'], true)) {
        $secret = $d['secret'] ?? '';
        $r = $c->call('POST', '/v1/auth/mfa', ['challenge_token' => $d['challenge_token'] ?? '', 'code' => Totp::code($secret, Totp::currentStep())]);
        $d = $r['body']['data'] ?? [];
    }
    Smoke::check("login $email", isset($d['access_token']), $r['raw']);
    $c->token = $d['access_token'] ?? null;
    return [$c, $secret];
}

echo "== logins\n";
[$owner] = tenantLogin($base, $shop, 'owner@melcomdemo.test');
[$ama] = tenantLogin($base, $shop, 'accra.manager@melcomdemo.test');
[$kofi] = tenantLogin($base, $shop, 'warehouse@melcomdemo.test');

echo "== locations / branches / warehouses\n";
$r = $owner->call('GET', '/v1/locations?detail=1');
Smoke::check('GET /locations (5 seeded)', $r['status'] === 200 && count($r['body']['data'] ?? []) === 5, $r['raw']);
$r = $owner->call('GET', '/v1/branches');
Smoke::check('GET /branches', $r['status'] === 200 && count($r['body']['data'] ?? []) === 2, $r['raw']);
$r = $owner->call('GET', '/v1/branches/2');
Smoke::status('GET /branches/2', $r, 200);
$r = $owner->call('GET', '/v1/warehouses');
Smoke::check('GET /warehouses', $r['status'] === 200 && count($r['body']['data'] ?? []) === 3, $r['raw']);
$r = $owner->call('GET', '/v1/warehouses/1');
Smoke::status('GET /warehouses/1', $r, 200);

$r = $owner->call('POST', '/v1/branches', ['name' => 'Takoradi Branch', 'city' => 'Takoradi', 'region' => 'Western', 'create_warehouse' => true]);
Smoke::check('create branch + warehouse → 201', $r['status'] === 201 && isset($r['body']['data']['id']), $r['raw']);
$newBranch = (int) ($r['body']['data']['id'] ?? 0);
$r = $owner->call('PATCH', "/v1/branches/$newBranch", ['phone' => '0244000099']);
Smoke::status('update branch', $r, 200);
$r = $owner->call('POST', '/v1/branches', ['name' => 'Tamale Branch', 'city' => 'Tamale']);
Smoke::status('4th branch blocked by plan', $r, 403, 'PLAN_LIMIT_REACHED');
$r = $ama->call('POST', '/v1/branches', ['name' => 'Ho Branch']);
Smoke::status('manager cannot create branch', $r, 403);

echo "== roles\n";
$r = $owner->call('GET', '/v1/roles');
Smoke::check('GET /roles', $r['status'] === 200 && count($r['body']['data'] ?? []) >= 5, $r['raw']);
$r = $owner->call('GET', '/v1/roles/9');
Smoke::status('GET /roles/9', $r, 200);

echo "== users\n";
$r = $owner->call('GET', '/v1/users');
Smoke::check('GET /users', $r['status'] === 200 && count($r['body']['data'] ?? []) === 5, $r['raw']);
$r = $owner->call('POST', '/v1/users', ['name' => 'Esi Cashier', 'email' => 'esi@melcomdemo.test', 'role_id' => 9, 'location_ids' => [$newBranch], 'password' => 'Temp@Pass1234', 'pin' => '3691']);
Smoke::check('create cashier → 201 MEL-S006', $r['status'] === 201 && ($r['body']['data']['staff_no'] ?? '') === 'MEL-S006', $r['raw']);
$esi = (int) ($r['body']['data']['id'] ?? 0);
$r = $owner->call('POST', '/v1/users', ['name' => 'Bad Owner', 'email' => 'x@melcomdemo.test', 'role_id' => 6, 'password' => 'Temp@Pass1234']);
Smoke::status('second owner refused', $r, 403, 'OWNER_ROLE_RESTRICTED');
$r = $owner->call('GET', "/v1/users/$esi");
Smoke::status('GET user', $r, 200);
$r = $owner->call('PATCH', "/v1/users/$esi", ['phone' => '0244111222']);
Smoke::status('update user', $r, 200);
$r = $owner->call('POST', "/v1/users/$esi/transfer", ['to_location_id' => 3, 'reason' => 'Kumasi needs help']);
Smoke::status('worker transfer → Kumasi', $r, 200);
$r = $owner->call('GET', "/v1/users/$esi/transfer-history");
Smoke::check('transfer history', $r['status'] === 200 && count($r['body']['data'] ?? []) >= 1, $r['raw']);
$r = $owner->call('POST', '/v1/users/invite', ['name' => 'Invited Person', 'email' => 'invited@melcomdemo.test', 'role_id' => 10]);
Smoke::check('invite → link', $r['status'] === 201 && str_contains((string) ($r['body']['data']['invite_link'] ?? ''), 'accept-invite'), $r['raw']);
$inv = (int) ($r['body']['data']['id'] ?? ($r['body']['data']['invitation']['id'] ?? 0));
$r = $owner->call('GET', '/v1/invitations');
Smoke::status('GET invitations', $r, 200);
$r = $owner->call('POST', "/v1/users/$esi/suspend", ['reason' => 'test']);
Smoke::status('suspend without step-up', $r, 403, 'STEP_UP_REQUIRED');
$r = $owner->call('POST', '/v1/auth/step-up', ['password' => 'Password@123']);
Smoke::status('step-up (password)', $r, 200);
$r = $owner->call('POST', "/v1/users/$esi/suspend", ['reason' => 'test']);
Smoke::status('suspend user', $r, 200);
$r = $owner->call('POST', "/v1/users/$esi/activate");
Smoke::status('re-activate user', $r, 200);
$r = $owner->call('POST', "/v1/users/$esi/suspend", ['reason' => 'test 2']);
$r = $owner->call('POST', '/v1/users/1/suspend', ['reason' => 'x']);
Smoke::check('owner cannot be suspended', in_array($r['status'], [403, 409, 422], true), $r['raw']);

echo "== products / barcodes / stock\n";
$r = $owner->call('POST', '/v1/products', ['name' => 'Golden Tree Chocolate 100g', 'unit' => 'pcs', 'buy_price' => '8.50', 'sell_price' => '12.00',
    'opening_stock' => [['location_id' => 1, 'qty' => '200']]]);
Smoke::check('create product + opening stock → MEL-0011', $r['status'] === 201 && ($r['body']['data']['sku'] ?? '') === 'MEL-0011', $r['raw']);
$pid = (int) ($r['body']['data']['id'] ?? 0);
$r = $owner->call('GET', '/v1/products/lookup?barcode=MEL-0011&location_id=1');
Smoke::check('lookup by barcode', $r['status'] === 200 && (int) ($r['body']['data']['id'] ?? 0) === $pid, $r['raw']);
$r = $owner->call('PATCH', "/v1/products/$pid", ['sell_price' => '13.00']);
Smoke::check('price change', $r['status'] === 200 && (int) ($r['body']['data']['sell_price'] ?? 0) === 1300, $r['raw']);
$r = $owner->call('GET', "/v1/products/$pid/price-history");
Smoke::check('price history', $r['status'] === 200 && count($r['body']['data'] ?? []) >= 2, $r['raw']);
$r = $owner->call('POST', "/v1/products/$pid/barcode", ['barcode' => '6034000123456', 'reason' => 'Supplier barcode']);
Smoke::status('change barcode', $r, 200);
$r = $owner->call('POST', "/v1/products/$pid/barcode", ['barcode' => '6034000123457', 'reason' => 'Relabel']);
Smoke::status('change barcode again', $r, 200);
$r = $owner->call('GET', '/v1/products/lookup?barcode=6034000123456&location_id=1');
Smoke::status('old barcode retired', $r, 404, 'BARCODE_RETIRED');
$r = $owner->call('GET', '/v1/products?per_page=50&location_id=1');
Smoke::check('GET /products', $r['status'] === 200 && count($r['body']['data'] ?? []) === 11, $r['raw']);
$r = $owner->call('GET', '/v1/stock?location_id=1');
Smoke::check('GET /stock (warehouse)', $r['status'] === 200 && count($r['body']['data'] ?? []) >= 11, $r['raw']);
$r = $owner->call('GET', "/v1/stock/product/$pid");
Smoke::status('stock by product', $r, 200);
$r = $owner->call('GET', '/v1/stock/movements?location_id=1');
Smoke::check('movements include opening', $r['status'] === 200 && count($r['body']['data'] ?? []) >= 1, $r['raw']);
$r = $owner->call('GET', '/v1/stock/low');
Smoke::status('low stock', $r, 200);
$r = $owner->call('GET', '/v1/catalog');
Smoke::check('catalog delta', in_array($r['status'], [200, 304], true), $r['raw']);
$r = $owner->call('GET', '/v1/categories');
Smoke::status('categories', $r, 200);

echo "== adjustments (maker-checker)\n";
$r = $owner->call('POST', '/v1/stock/adjustments', ['location_id' => 1, 'reason' => 'Stock count correction', 'items' => [['product_id' => $pid, 'qty_change' => '-5']]], ['idem' => idem()]);
Smoke::check('create adjustment', $r['status'] === 201, $r['raw']);
$adj = (int) ($r['body']['data']['id'] ?? 0);
$state = $r['body']['data']['status'] ?? '';
if ($state === 'pending') {
    $r = $owner->call('POST', "/v1/stock/adjustments/$adj/approve", [], ['idem' => idem()]);
    Smoke::status('maker cannot approve own', $r, 403, 'MAKER_CHECKER');
    $r = $kofi->call('POST', "/v1/stock/adjustments/$adj/approve", [], ['idem' => idem()]);
    Smoke::check('warehouse manager approves', $r['status'] === 200 && ($r['body']['data']['status'] ?? '') === 'approved', $r['raw']);
} else {
    Smoke::check('auto-approved small adjustment', $state === 'approved', $r['raw']);
}
$qty = (string) DB::value('SELECT qty FROM product_stock WHERE shop_id = 1 AND product_id = :p AND location_id = 1', ['p' => $pid]);
Smoke::check('stock now 195', (float) $qty === 195.0, $qty);
$r = $owner->call('GET', '/v1/stock/adjustments');
Smoke::status('list adjustments', $r, 200);

echo "== transfers (pull: Accra requests from Tema)\n";
$r = $ama->call('POST', '/v1/transfers', ['from_location_id' => 1, 'to_location_id' => 2, 'direction' => 'pull', 'reason' => 'replenishment',
    'items' => [['product_id' => $pid, 'qty' => '20']]], ['idem' => idem()]);
Smoke::check('Ama requests transfer → pending', $r['status'] === 201 && ($r['body']['data']['status'] ?? '') === 'pending', $r['raw']);
$tid = (int) ($r['body']['data']['id'] ?? 0);
$r = $kofi->call('GET', '/v1/transfers?needs_action=1');
Smoke::check('Kofi sees it needing action', $r['status'] === 200 && count($r['body']['data'] ?? []) >= 1, $r['raw']);
$r = $ama->call('POST', "/v1/transfers/$tid/approve", [], ['idem' => idem()]);
Smoke::check('requester cannot approve', $r['status'] === 403, $r['raw']);
$r = $kofi->call('POST', "/v1/transfers/$tid/approve", ['items' => [['product_id' => $pid, 'qty_approved' => '15']]], ['idem' => idem()]);
Smoke::check('Kofi approves 15 (partial)', $r['status'] === 200 && in_array($r['body']['data']['status'] ?? '', ['approved', 'partially_approved'], true), $r['raw']);
$r = $kofi->call('POST', "/v1/transfers/$tid/dispatch", [], ['idem' => idem()]);
Smoke::check('dispatch → in_transit', $r['status'] === 200 && ($r['body']['data']['status'] ?? '') === 'in_transit', $r['raw']);
$r = $ama->call('POST', "/v1/transfers/$tid/receive", ['items' => [['product_id' => $pid, 'qty_received' => '14']], 'note' => 'One box short'], ['idem' => idem()]);
Smoke::check('receive 14 → variance', $r['status'] === 200 && in_array($r['body']['data']['status'] ?? '', ['received', 'completed'], true), $r['raw']);
$q1 = (float) DB::value('SELECT qty FROM product_stock WHERE shop_id = 1 AND product_id = :p AND location_id = 1', ['p' => $pid]);
$q2 = (float) DB::value('SELECT qty FROM product_stock WHERE shop_id = 1 AND product_id = :p AND location_id = 2', ['p' => $pid]);
Smoke::check('stock 180 at Tema / 14 at Accra', $q1 === 180.0 && $q2 === 14.0, "$q1 / $q2");
$r = $owner->call('GET', '/v1/transfer-variances');
Smoke::check('variance listed', $r['status'] === 200 && count($r['body']['data'] ?? []) >= 1, $r['raw']);
$vid = (int) ($r['body']['data'][0]['id'] ?? 0);
$r = $owner->call('POST', "/v1/transfer-variances/$vid/resolve", ['resolution' => 'loss', 'note' => 'Lost in transit'], ['idem' => idem()]);
Smoke::status('resolve variance', $r, 200);
$r = $owner->call('GET', "/v1/transfers/$tid");
Smoke::status('transfer detail', $r, 200);

echo "== push transfer (owner, warehouse → Kumasi)\n";
$r = $owner->call('POST', '/v1/transfers', ['from_location_id' => 1, 'to_location_id' => 3, 'direction' => 'push', 'items' => [['product_id' => $pid, 'qty' => '10']]], ['idem' => idem()]);
Smoke::check('push transfer created', $r['status'] === 201, $r['raw']);
$r = $owner->call('POST', '/v1/transfers', ['from_location_id' => 1, 'to_location_id' => 3, 'direction' => 'push', 'items' => [['product_id' => $pid, 'qty' => '99999']]], ['idem' => idem()]);
Smoke::check('push more than available refused', in_array($r['status'], [409, 422], true), $r['raw']);

echo "== super admin console\n";
$a = new ApiClient($base);
$email = (string) DB::value('SELECT email FROM platform_admins ORDER BY id LIMIT 1');
$r = $a->call('POST', '/v1/admin/auth/login', ['email' => $email, 'password' => 'Password@123', 'device' => $a->device()]);
$secret = $r['body']['data']['secret'] ?? (getenv('ADMIN_TOTP_SECRET') ?: '');
$r = $a->call('POST', '/v1/admin/auth/mfa', ['challenge_token' => $r['body']['data']['challenge_token'] ?? '', 'code' => Totp::code($secret, Totp::currentStep())]);
Smoke::check('admin login', isset($r['body']['data']['access_token']), $r['raw']);
$a->token = $r['body']['data']['access_token'] ?? null;
foreach (['/v1/admin/dashboard', '/v1/admin/shops', '/v1/admin/shops/1', '/v1/admin/plans', '/v1/admin/payments', '/v1/admin/revenue',
          '/v1/admin/status', '/v1/admin/jobs', '/v1/admin/outbox', '/v1/admin/security-events', '/v1/admin/reconciliation', '/v1/admin/audit-logs'] as $p) {
    $r = $a->call('GET', $p);
    Smoke::status("GET $p", $r, 200);
}
$r = $a->call('POST', '/v1/admin/shops/1/extend', ['days' => 14, 'reason' => 'Goodwill extension'], ['idem' => idem()]);
Smoke::status('extend needs step-up', $r, 403, 'STEP_UP_REQUIRED');
sleep(1);
$step = Totp::currentStep();
// the login MFA step consumed the current step; wait for the next one
while (Totp::currentStep() === $step) {
    sleep(1);
}
$r = $a->call('POST', '/v1/admin/auth/step-up', ['code' => Totp::code($secret, Totp::currentStep())]);
Smoke::status('admin step-up', $r, 200);
$r = $a->call('POST', '/v1/admin/shops/1/extend', ['days' => 14, 'reason' => 'Goodwill extension'], ['idem' => idem()]);
Smoke::status('extend subscription', $r, 200);
$r = $a->call('POST', '/v1/admin/shops/1/impersonate', ['reason' => 'Support ticket 123']);
Smoke::check('impersonate → backoffice token', $r['status'] === 200 && str_starts_with((string) ($r['body']['data']['access_token'] ?? ''), 'pos_at_'), $r['raw']);
$imp = new ApiClient($base);
$imp->token = $r['body']['data']['access_token'] ?? null;
$r = $owner->call('GET', '/v1/users', null, []);
$r = $a->call('GET', '/v1/auth/me', null, ['token' => $imp->token]);
Smoke::check('impersonation token works on tenant API', $r['status'] === 200, $r['raw']);
$r = $owner->call('GET', '/v1/admin/dashboard');
Smoke::status('tenant token rejected on admin', $r, 401);

Smoke::finish();
