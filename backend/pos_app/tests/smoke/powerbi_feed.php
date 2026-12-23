<?php
/**
 * Power BI / Excel data feed: an owner creates a read-only "analytics" API key; Power Query
 * calls GET /v1/reports/{key} with "Authorization: Bearer pos_ak_…" (no device proof).
 * The key reads every report of its own shop only, cannot write, cannot reach non-API routes,
 * and stops working when revoked.
 *
 *   php tests/smoke/powerbi_feed.php [api-base]
 *
 * Creates its own throwaway Enterprise-trial shop and closes it at the end.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap.php';
require __DIR__ . '/ApiClient.php';
require __DIR__ . '/Smoke.php';

$base = $argv[1] ?? 'http://localhost/pos/backend/public_html/api';
DB::exec("DELETE FROM rate_limits WHERE bucket NOT IN ('api_default_shop', 'api_default_user')");
$shopId = null;

try {
    $anon = new ApiClient($base);
    $sfx = substr(bin2hex(random_bytes(3)), 0, 6);
    $email = "owner.$sfx@powerbi.test";
    $pw = 'Power-B1$-' . $sfx;
    $r = $anon->call('POST', '/v1/public/register', ['shop_name' => 'Power BI Test ' . $sfx, 'owner_name' => 'Efua Mensah', 'email' => $email,
        'phone' => '0244' . random_int(100000, 999999), 'password' => $pw, 'plan' => 'enterprise', 'city' => 'Accra', 'region' => 'Greater Accra',
        'accept_terms' => true, 'business_type' => 'general'], ['proof' => false]);
    Smoke::check('enterprise trial shop registered', $r['status'] === 201, $r['raw']);
    $shopId = (int) ($r['body']['data']['shop']['id'] ?? 0);
    $slug = $r['body']['data']['shop']['slug'] ?? '';

    $o = new ApiClient($base);
    $r = $o->call('POST', '/v1/auth/login', ['shop' => $slug, 'identifier' => $email, 'password' => $pw, 'device' => $o->device()]);
    $d = $r['body']['data'] ?? [];
    $secret = $d['secret'] ?? '';
    if (in_array($d['status'] ?? '', ['mfa_enroll_required', 'mfa_required'], true)) {
        $r = $o->call('POST', '/v1/auth/mfa', ['challenge_token' => $d['challenge_token'] ?? '', 'code' => Totp::code($secret, Totp::currentStep())]);
        $d = $r['body']['data'] ?? [];
    }
    $o->token = $d['access_token'] ?? null;
    Smoke::check('owner signed in', $o->token !== null, $r['raw']);

    echo "== create an analytics key\n";
    $r = $o->call('POST', '/v1/api-keys', ['name' => 'Power BI', 'scopes' => ['analytics']], ['idem' => Uuid::v4()]);
    if ($r['status'] === 403 && ($r['body']['errors'][0]['code'] ?? $r['body']['code'] ?? '') !== 'FEATURE_NOT_IN_PLAN') {
        $s = $o->call('POST', '/v1/auth/step-up', ['password' => $pw]);
        Smoke::check('step-up confirmed', $s['status'] === 200, $s['raw']);
        $r = $o->call('POST', '/v1/api-keys', ['name' => 'Power BI', 'scopes' => ['analytics']], ['idem' => Uuid::v4()]);
    }
    Smoke::check('key created', $r['status'] === 201 || $r['status'] === 200, $r['raw']);
    $key = $r['body']['data']['token'] ?? '';
    $keyId = (int) ($r['body']['data']['api_key']['id'] ?? 0);
    Smoke::check('token is a pos_ak key', str_starts_with($key, 'pos_ak'), $key);
    $r = $o->call('POST', '/v1/api-keys', ['name' => 'Bad', 'scopes' => ['everything']], ['idem' => Uuid::v4()]);
    Smoke::status('unknown scope refused', $r, 422);

    echo "== Power Query calls (bearer key, no device proof)\n";
    $pq = new ApiClient($base);
    $from = date('Y-m-d', strtotime('-89 days'));
    $to = date('Y-m-d');
    foreach (['sales_summary', 'sales_by_branch', 'sales_by_product', 'sales_by_payment', 'hourly_heatmap', 'stock_on_hand', 'profit', 'pnl', 'tax', 'expenses'] as $rep) {
        $r = $pq->call('GET', "/v1/reports/$rep?from=$from&to=$to", null, ['token' => $key, 'proof' => false]);
        Smoke::check("report $rep readable", $r['status'] === 200 && is_array($r['body']['data']['rows'] ?? null) && is_array($r['body']['data']['columns'] ?? null), $r['raw']);
    }
    $r = $pq->call('GET', '/v1/reports/sales_summary', null, ['token' => $key, 'proof' => false]);
    $money = array_column(array_filter($r['body']['data']['columns'] ?? [], static fn ($c) => $c['type'] === 'money'), 'key');
    Smoke::check('columns carry types (money columns are pesewas)', in_array('takings', $money, true), $r['raw']);

    echo "== what the key cannot do\n";
    $r = $pq->call('GET', '/v1/settings', null, ['token' => $key, 'proof' => false]);
    Smoke::check('non-API route refused', in_array($r['status'], [401, 403], true), $r['raw']);
    $r = $pq->call('GET', '/v1/reports/sales_summary/export?format=csv', null, ['token' => $key, 'proof' => false]);
    Smoke::check('export route refused', in_array($r['status'], [401, 403], true), $r['raw']);
    $r = $pq->call('POST', '/v1/customers', ['name' => 'Injected'], ['token' => $key, 'proof' => false, 'idem' => Uuid::v4()]);
    Smoke::check('write refused', in_array($r['status'], [401, 403, 405], true), $r['raw']);
    $r = $pq->call('GET', '/v1/reports/sales_summary?location_id=1', null, ['token' => $key, 'proof' => false]);
    Smoke::check("another shop's location refused", in_array($r['status'], [403, 404, 422], true), $r['raw']);
    $r = $pq->call('GET', '/v1/reports/sales_by_branch', null, ['token' => $key, 'proof' => false]);
    $names = array_column($r['body']['data']['rows'] ?? [], 'location');
    $foreign = DB::column('SELECT name FROM locations WHERE shop_id <> :s', ['s' => $shopId]);
    Smoke::check('no other shop\'s branches in the feed', array_intersect($names, $foreign) === [] || $names === [], json_encode($names));

    echo "== revoke\n";
    $r = $o->call('DELETE', "/v1/api-keys/$keyId");
    Smoke::check('revoked', $r['status'] === 200, $r['raw']);
    $r = $pq->call('GET', '/v1/reports/sales_summary', null, ['token' => $key, 'proof' => false]);
    Smoke::status('revoked key refused', $r, 401);
} finally {
    if ($shopId) {
        DB::exec("UPDATE shops SET status = 'closed' WHERE id = :s", ['s' => $shopId]);
    }
}
Smoke::finish();
