<?php
/**
 * Self sign-up + subscription smoke test: register → trial → plan limits → pay (mock) →
 * active on the new plan → expire → read-only → renew. Also offline sync upload.
 *
 *   php tests/smoke/signup.php [base_url]
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap.php';
require __DIR__ . '/ApiClient.php';
require __DIR__ . '/Smoke.php';

$base = $argv[1] ?? 'http://localhost/pos/backend/public_html/api';

function signIn(string $base, string $shop, string $email, string $password): ApiClient
{
    $c = new ApiClient($base);
    $r = $c->call('POST', '/v1/auth/login', ['shop' => $shop, 'identifier' => $email, 'password' => $password, 'device' => $c->device()]);
    $d = $r['body']['data'] ?? [];
    if (in_array($d['status'] ?? '', ['mfa_enroll_required', 'mfa_required'], true)) {
        $secret = $d['secret'] ?? '';
        $r = $c->call('POST', '/v1/auth/mfa', ['challenge_token' => $d['challenge_token'] ?? '', 'code' => Totp::code($secret, Totp::currentStep())]);
        $d = $r['body']['data'] ?? [];
    }
    Smoke::check("sign in $email@$shop", isset($d['access_token']), $r['raw'] ?? null);
    $c->token = $d['access_token'] ?? null;
    return $c;
}

$anon = new ApiClient($base);
echo "== plans + register\n";
$r = $anon->call('GET', '/v1/public/plans', null, ['proof' => false]);
Smoke::check('public plans (3)', count($r['body']['data'] ?? []) === 3, $r['raw']);
$suffix = substr(bin2hex(random_bytes(3)), 0, 6);
$email = "owner.$suffix@accramobile.test";
$reg = ['shop_name' => 'Accra Mobile Hub ' . $suffix, 'owner_name' => 'Nana Adjei', 'email' => $email, 'phone' => '0245' . random_int(100000, 999999),
    'password' => 'Str0ng!Passw0rd#' . $suffix, 'plan' => 'starter', 'city' => 'Accra', 'region' => 'Greater Accra', 'accept_terms' => true];
$r = $anon->call('POST', '/v1/public/register', ['accept_terms' => false] + $reg, ['proof' => false]);
Smoke::status('terms required', $r, 422);
$r = $anon->call('POST', '/v1/public/register', ['password' => 'short'] + $reg, ['proof' => false]);
Smoke::status('weak password refused', $r, 422);
$r = $anon->call('POST', '/v1/public/register', $reg, ['proof' => false]);
Smoke::check('register → 201 trial', $r['status'] === 201 && ($r['body']['data']['subscription']['status'] ?? '') === 'trial', $r['raw']);
$slug = $r['body']['data']['shop']['slug'] ?? '';
$r = $anon->call('POST', '/v1/public/register', ['slug' => $slug] + $reg, ['proof' => false]);
Smoke::status('taken shop address refused', $r, 422);

echo "== first use\n";
$owner = signIn($base, $slug, $email, $reg['password']);
$r = $owner->call('GET', '/v1/auth/me');
$me = $r['body']['data'] ?? [];
Smoke::check('me: trial, starter, owner', ($me['subscription']['state'] ?? $me['subscription']['status'] ?? '') === 'trial' && ($me['subscription']['plan']['code'] ?? $me['subscription']['plan'] ?? '') !== '', $r['raw']);
$r = $owner->call('GET', '/v1/locations');
Smoke::check('main warehouse + first branch created', count($r['body']['data'] ?? []) === 2, $r['raw']);
$r = $owner->call('GET', '/v1/tax-classes');
Smoke::check('Ghana tax classes created', count($r['body']['data'] ?? []) === 3, $r['raw']);
$r = $owner->call('GET', '/v1/roles');
Smoke::check('roles copied from templates', count($r['body']['data'] ?? []) >= 5, $r['raw']);
$r = $owner->call('POST', '/v1/branches', ['name' => 'Second Branch', 'city' => 'Tema']);
Smoke::status('starter: 2nd branch blocked', $r, 403, 'PLAN_LIMIT_REACHED');
$r = $owner->call('GET', '/v1/billing');
Smoke::check('billing page', $r['status'] === 200 && ($r['body']['data']['plan']['code'] ?? '') === 'starter' && count($r['body']['data']['plans'] ?? []) === 3, $r['raw']);
$pro = 0;
foreach ($r['body']['data']['plans'] ?? [] as $p) {
    if ($p['code'] === 'pro') {
        $pro = $p['id'];
    }
}

echo "== subscribe (mock gateway)\n";
$r = $owner->call('POST', '/v1/billing/checkout', ['plan_id' => $pro, 'billing_cycle' => 'monthly', 'channel' => 'momo'], ['idem' => Uuid::v4()]);
Smoke::status('momo needs number', $r, 422);
$r = $owner->call('POST', '/v1/billing/checkout', ['plan_id' => $pro, 'billing_cycle' => 'monthly', 'channel' => 'momo', 'momo_network' => 'mtn', 'payer_phone' => '0244111222'], ['idem' => Uuid::v4()]);
Smoke::check('checkout → authorization_url', $r['status'] === 201 && str_contains((string) ($r['body']['data']['authorization_url'] ?? ''), '/pay/mock/')
    && ($r['body']['data']['amount'] ?? 0) === 35000, $r['raw']);
$ref = $r['body']['data']['reference'] ?? '';
$r = $anon->call('GET', "/v1/public/mock-checkout/$ref", null, ['proof' => false]);
Smoke::check('mock checkout page info', ($r['body']['data']['amount'] ?? 0) === 35000, $r['raw']);
$r = $anon->call('POST', "/v1/public/mock-checkout/$ref", ['outcome' => 'success'], ['proof' => false]);
Smoke::check('pay → paid', ($r['body']['data']['status'] ?? '') === 'paid', $r['raw']);
$r = $anon->call('POST', "/v1/public/mock-checkout/$ref", ['outcome' => 'success'], ['proof' => false]);
Smoke::check('second pay is a no-op', ($r['body']['message'] ?? '') === 'Already processed', $r['raw']);
$r = $owner->call('POST', "/v1/billing/payments/$ref/verify", []);
Smoke::check('verify: paid', ($r['body']['data']['status'] ?? '') === 'paid', $r['raw']);
$r = $owner->call('GET', '/v1/billing');
$b = $r['body']['data'] ?? [];
Smoke::check('subscription active on Pro, ~30 days', ($b['subscription']['status'] ?? '') === 'active' && ($b['plan']['code'] ?? '') === 'pro'
    && ($b['subscription']['days_left'] ?? 0) >= 28, $r['raw']);
$events = (int) DB::value('SELECT COUNT(*) FROM subscription_events e JOIN shops s ON s.id = e.shop_id WHERE s.slug = :s AND e.to_status = \'active\'', ['s' => $slug]);
Smoke::check('activated exactly once', $events === 1, $events);
$r = $owner->call('POST', '/v1/branches', ['name' => 'Tema Branch', 'city' => 'Tema']);
Smoke::status('pro: 2nd branch allowed', $r, 201);

echo "== use the shop\n";
$locs = $owner->call('GET', '/v1/locations')['body']['data'] ?? [];
$branch = 0;
$wh = 0;
foreach ($locs as $l) {
    if ($l['type'] === 'branch' && $branch === 0) {
        $branch = $l['id'];
    }
    if ($l['type'] === 'main_warehouse') {
        $wh = $l['id'];
    }
}
$r = $owner->call('POST', '/v1/products', ['name' => 'Phone Case', 'sell_price' => '25.00', 'buy_price' => '10.00', 'opening_stock' => [['location_id' => $branch, 'qty' => '20']]]);
Smoke::status('create product with stock', $r, 201);
$pid = (int) ($r['body']['data']['id'] ?? 0);
$r = $owner->call('POST', '/v1/shifts/open', ['location_id' => $branch, 'opening_float' => '50.00', 'client_uuid' => Uuid::v4()], ['idem' => Uuid::v4()]);
Smoke::status('open shift', $r, 201);
$r = $owner->call('POST', '/v1/sales', ['location_id' => $branch, 'client_uuid' => Uuid::v4(), 'items' => [['product_id' => $pid, 'qty' => '2']],
    'payments' => [['method' => 'cash', 'amount' => '50.00']]], ['idem' => Uuid::v4()]);
Smoke::check('first sale', $r['status'] === 201 && ($r['body']['data']['sale']['total'] ?? 0) === 5000, $r['raw']);

echo "== offline sync\n";
$u1 = Uuid::v4();
$offline = [
    ['location_id' => $branch, 'client_uuid' => $u1, 'client_ref' => 'OFF-1-0001', 'offline_created_at' => date('c', time() - 3600),
        'items' => [['product_id' => $pid, 'qty' => '1']], 'payments' => [['method' => 'momo', 'amount' => '25.00', 'momo_network' => 'telecel']]],
    ['location_id' => $branch, 'client_uuid' => Uuid::v4(), 'client_ref' => 'OFF-1-0002', 'offline_created_at' => date('c', time() - 1800),
        'items' => [['product_id' => $pid, 'qty' => '30']], 'payments' => [['method' => 'cash', 'amount' => '750.00']]],
    ['location_id' => $branch, 'client_uuid' => Uuid::v4(), 'items' => [['product_id' => $pid, 'qty' => '1']], 'payments' => [['method' => 'credit', 'amount' => '25.00']]],
];
$r = $owner->call('POST', '/v1/sync/sales', ['sales' => $offline], ['idem' => Uuid::v4()]);
$res = $r['body']['data']['results'] ?? [];
Smoke::check('sync: 2 accepted, credit rejected', $r['status'] === 200 && ($res[0]['status'] ?? '') === 'synced' && ($res[1]['status'] ?? '') === 'synced'
    && ($res[2]['status'] ?? '') === 'rejected' && ($res[2]['retry'] ?? true) === false, $r['raw']);
$r = $owner->call('POST', '/v1/sync/sales', ['sales' => [$offline[0]]], ['idem' => Uuid::v4()]);
Smoke::check('re-upload is a duplicate', ($r['body']['data']['results'][0]['status'] ?? '') === 'duplicate', $r['raw']);
$r = $owner->call('POST', '/v1/sync/manifest', ['client_uuids' => [$u1, Uuid::v4()]]);
Smoke::check('manifest knows uploaded sale', isset($r['body']['data']['known'][$u1]) && count($r['body']['data']['missing'] ?? []) === 1, $r['raw']);
$shopId = (int) DB::value('SELECT id FROM shops WHERE slug = :s', ['s' => $slug]);
$alerts = (int) DB::value("SELECT COUNT(*) FROM fraud_alerts WHERE shop_id = :s AND rule_key = 'offline_exception'", ['s' => $shopId]);
Smoke::check('oversold offline sale flagged for review', $alerts === 1, $alerts);
$r = $owner->call('GET', '/v1/catalog');
Smoke::check('catalog for offline till', $r['status'] === 200 && count($r['body']['data']['products'] ?? []) >= 1 && isset($r['body']['data']['tax']), $r['raw']);

echo "== expiry → read-only → renew\n";
DB::exec("UPDATE subscriptions SET status = 'active', current_period_end = :p, grace_ends_at = :g WHERE shop_id = :s",
    ['p' => Clock::plus(-10 * 86400), 'g' => Clock::plus(-5 * 86400), 's' => $shopId]);
$r = $owner->call('POST', '/v1/sales', ['location_id' => $branch, 'client_uuid' => Uuid::v4(), 'items' => [['product_id' => $pid, 'qty' => '1']],
    'payments' => [['method' => 'cash', 'amount' => '25.00']]], ['idem' => Uuid::v4()]);
Smoke::status('expired: selling blocked', $r, 402, 'SUBSCRIPTION_EXPIRED');
$r = $owner->call('GET', '/v1/billing');
Smoke::check('expired: billing still opens', $r['status'] === 200 && ($r['body']['data']['subscription']['status'] ?? '') === 'expired', $r['raw']);
$r = $owner->call('POST', '/v1/billing/checkout', ['plan_id' => $pro, 'billing_cycle' => 'annual', 'channel' => 'card'], ['idem' => Uuid::v4()]);
Smoke::check('annual = 10 months price', ($r['body']['data']['amount'] ?? 0) === 350000, $r['raw']);
$ref = $r['body']['data']['reference'] ?? '';
$anon->call('POST', "/v1/public/mock-checkout/$ref", ['outcome' => 'success'], ['proof' => false]);
$r = $owner->call('GET', '/v1/billing');
Smoke::check('renewed for a year', ($r['body']['data']['subscription']['status'] ?? '') === 'active' && ($r['body']['data']['subscription']['days_left'] ?? 0) >= 360, $r['raw']);
$r = $owner->call('POST', '/v1/sales', ['location_id' => $branch, 'client_uuid' => Uuid::v4(), 'items' => [['product_id' => $pid, 'qty' => '1']],
    'payments' => [['method' => 'cash', 'amount' => '25.00']]], ['idem' => Uuid::v4()]);
Smoke::check('subscription no longer blocks (stock is negative after the offline oversell → 409)', $r['status'] === 409 && ($r['body']['code'] ?? '') === 'INSUFFICIENT_STOCK', $r['raw']);

echo "== no-trial mode\n";
Settings::setPlatform('trial_days', 0, null);
$r = $anon->call('POST', '/v1/public/register', ['shop_name' => 'Pay First Shop ' . $suffix, 'email' => "pay.$suffix@first.test"] + $reg, ['proof' => false]);
Smoke::check('no trial → pending_payment', ($r['body']['data']['subscription']['status'] ?? '') === 'pending_payment', $r['raw']);
$slug2 = $r['body']['data']['shop']['slug'] ?? '';
Settings::setPlatform('trial_days', 14, null);
$o2 = signIn($base, $slug2, "pay.$suffix@first.test", $reg['password']);
$r = $o2->call('POST', '/v1/products', ['name' => 'X', 'sell_price' => '1.00']);
Smoke::status('unpaid shop cannot work', $r, 402, 'SUBSCRIPTION_EXPIRED');
$r = $o2->call('GET', '/v1/billing');
Smoke::status('unpaid shop can open billing', $r, 200);

echo "== super admin sees new shops + payments\n";
$adm = new ApiClient($base);
$r = $adm->call('POST', '/v1/admin/auth/login', ['email' => 'admin@platform.test', 'password' => 'Password@123', 'device' => $adm->device()]);
$d = $r['body']['data'] ?? [];
$secret = $d['secret'] ?? null;
if ($secret === null) {
    $row = DB::one('SELECT secret_enc FROM mfa_secrets WHERE platform_admin_id IS NOT NULL ORDER BY id DESC LIMIT 1');
    $secret = $row ? Crypto::decrypt($row['secret_enc']) : '';
}
$r = $adm->call('POST', '/v1/admin/auth/mfa', ['challenge_token' => $d['challenge_token'] ?? '', 'code' => Totp::code($secret, Totp::currentStep())]);
$adm->token = $r['body']['data']['access_token'] ?? null;
$r = $adm->call('GET', '/v1/admin/shops?q=' . urlencode('Accra Mobile Hub'));
Smoke::check('admin lists registered shop', ($r['body']['meta']['total'] ?? 0) >= 1, $r['raw']);
$r = $adm->call('GET', '/v1/admin/payments?shop_id=' . $shopId);
Smoke::check('admin sees 2 paid payments', ($r['body']['meta']['total'] ?? 0) === 2, $r['raw']);

Smoke::finish();
