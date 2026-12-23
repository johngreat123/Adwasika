<?php
/**
 * Cashier PIN lock + manager-approved reset, on a throwaway till.
 *
 *   php tests/smoke/pin_reset.php [api-base]
 *
 * The Tema manager (MEL-S006) registers a test till at Tema; the Tema cashier (MEL-S007) locks
 * their PIN with wrong tries, asks for a reset, the manager approves, the cashier sets a new PIN
 * and signs in with it. The cashier's original PIN and the test till are restored / revoked at the end.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap.php';
require __DIR__ . '/ApiClient.php';
require __DIR__ . '/Smoke.php';

$base = $argv[1] ?? 'http://localhost/pos/backend/public_html/api';
$shop = 'melcom-demo';
$shopId = (int) DB::value('SELECT id FROM shops WHERE slug = :s', ['s' => $shop]);
DB::exec("DELETE FROM rate_limits WHERE bucket LIKE 'login%' OR bucket LIKE 'pin%' OR bucket = 'fail:login' OR bucket LIKE 'fail:pin%'");

$cashier = DB::one("SELECT * FROM users WHERE shop_id = :s AND staff_no = 'MEL-S007'", ['s' => $shopId]);
$cashierId = (int) $cashier['id'];
$temaId = (int) DB::value('SELECT location_id FROM user_locations WHERE shop_id = :s AND user_id = :u AND is_primary = 1', ['s' => $shopId, 'u' => $cashierId]);
$origPin = DB::one('SELECT pin_hash, pin_kdf_salt, pin_kdf_hash, pin_kdf_iterations, pin_set_at, pin_failed_count, pin_locked_until, pin_reset_required FROM users WHERE id = :id', ['id' => $cashierId]);
// Known starting PIN for the test (restored at the end).
$startPin = '4826';
DB::exec('UPDATE users SET pin_hash = :h, pin_failed_count = 0, pin_locked_until = NULL, pin_reset_required = 0 WHERE id = :id',
    ['h' => password_hash($startPin, PASSWORD_DEFAULT), 'id' => $cashierId]);
DB::exec("UPDATE pin_reset_requests SET status = 'cancelled', active_marker = NULL WHERE shop_id = :s AND active_marker = 1 AND staff_no IN ('MEL-S007','MEL-S999')", ['s' => $shopId]);

$deviceId = null;
try {
    echo "== test till\n";
    $mgr = new ApiClient($base);
    $r = $mgr->call('POST', '/v1/auth/login', ['shop' => $shop, 'identifier' => 'tema.manager@melcomdemo.test', 'password' => 'Password@123', 'device' => $mgr->device()]);
    $mgr->token = $r['body']['data']['access_token'] ?? null;
    Smoke::check('manager signs in', $mgr->token !== null, $r['raw']);
    $r = $mgr->call('POST', '/v1/auth/step-up', ['password' => 'Password@123']);
    Smoke::status('manager step-up', $r, 200);
    $r = $mgr->call('POST', '/v1/devices/register', ['name' => 'PIN Reset Test Till', 'location_id' => $temaId], ['idem' => Uuid::v4()]);
    Smoke::check('register test till', $r['status'] === 201 && str_starts_with($r['body']['data']['device_credential'] ?? '', 'pos_dv_'), $r['raw']);
    $cred = $r['body']['data']['device_credential'] ?? '';
    $deviceId = (int) ($r['body']['data']['device']['id'] ?? 0);
    // The manager's browser became the till: a fresh client for the back office.
    $office = new ApiClient($base);
    $r = $office->call('POST', '/v1/auth/login', ['shop' => $shop, 'identifier' => 'tema.manager@melcomdemo.test', 'password' => 'Password@123', 'device' => $office->device()]);
    $office->token = $r['body']['data']['access_token'] ?? null;

    $pin = static fn (string $p) => $mgr->call('POST', '/v1/auth/pin', ['staff_no' => 'MEL-S007', 'pin' => $p], ['token' => $cred]);

    echo "== lock after 3 wrong PINs\n";
    $r = $pin('9157');
    Smoke::check('wrong PIN 1 → 2 tries left', $r['status'] === 401 && ($r['body']['data']['attempts_left'] ?? null) === 2, $r['raw']);
    $r = $pin('9157');
    Smoke::check('wrong PIN 2 → 1 try left', $r['status'] === 401 && ($r['body']['data']['attempts_left'] ?? null) === 1, $r['raw']);
    $r = $pin('9157');
    Smoke::status('wrong PIN 3 → locked', $r, 403, 'PIN_RESET_REQUIRED');
    $r = $pin($startPin);
    Smoke::status('right PIN no longer works', $r, 403, 'PIN_RESET_REQUIRED');
    $n = (int) DB::value("SELECT COUNT(*) FROM notifications WHERE shop_id = :s AND type = 'security.pin_locked' AND entity_id = :u", ['s' => $shopId, 'u' => $cashierId]);
    Smoke::check('managers notified of the lock', $n >= 1, $n);
    $r = $mgr->call('GET', '/v1/devices/pin-verifiers', null, ['token' => $cred]);
    Smoke::check('locked cashier left out of offline PIN check', !in_array('MEL-S007', array_column($r['body']['data']['verifiers'] ?? [], 'staff_no'), true), $r['raw']);

    echo "== ask for a reset\n";
    $r = $mgr->call('POST', '/v1/auth/pin/reset-request', ['staff_no' => 'mel-s007'], ['token' => $cred]);
    $ref = $r['body']['data']['ref'] ?? '';
    Smoke::check('request → pending ref', $r['status'] === 200 && strlen($ref) === 32 && ($r['body']['data']['status'] ?? '') === 'pending', $r['raw']);
    $r2 = $mgr->call('POST', '/v1/auth/pin/reset-request', ['staff_no' => 'MEL-S007'], ['token' => $cred]);
    Smoke::check('asking again returns the same request', ($r2['body']['data']['ref'] ?? '') === $ref, $r2['raw']);
    $r = $mgr->call('POST', '/v1/auth/pin/reset-request', ['staff_no' => 'MEL-S999'], ['token' => $cred]);
    Smoke::check('unknown staff number looks the same (pending)', $r['status'] === 200 && ($r['body']['data']['status'] ?? '') === 'pending', $r['raw']);
    $r = $mgr->call('POST', '/v1/auth/pin/reset-complete', ['ref' => $ref, 'pin' => '7391', 'pin_confirm' => '7391'], ['token' => $cred]);
    Smoke::status('cannot set a PIN before approval', $r, 409, 'PIN_RESET_NOT_APPROVED');

    echo "== manager approves\n";
    $r = $office->call('GET', '/v1/pin-resets');
    $row = array_values(array_filter($r['body']['data'] ?? [], static fn ($x) => $x['staff_no'] === 'MEL-S007' && $x['status'] === 'pending'))[0] ?? null;
    Smoke::check('request listed for the manager (locked)', $row !== null && $row['reason'] === 'locked' && ($r['body']['meta']['pending'] ?? 0) >= 1, $r['raw']);
    Smoke::check('unknown staff number not listed', !in_array('MEL-S999', array_column($r['body']['data'] ?? [], 'staff_no'), true));
    $cashierApi = new ApiClient($base);
    $r = $cashierApi->call('POST', '/v1/auth/login', ['shop' => $shop, 'identifier' => 'tema.cashier@melcomdemo.test', 'password' => 'Password@123', 'device' => $cashierApi->device()]);
    $cashierApi->token = $r['body']['data']['access_token'] ?? null;
    if ($cashierApi->token !== null) {
        $r = $cashierApi->call('POST', '/v1/pin-resets/' . (int) $row['id'] . '/approve', []);
        Smoke::status('cashier cannot approve', $r, 403);
    }
    $r = $office->call('POST', '/v1/pin-resets/' . (int) ($row['id'] ?? 0) . '/approve', []);
    Smoke::check('manager approves', $r['status'] === 200 && ($r['body']['data']['status'] ?? '') === 'approved', $r['raw']);
    $r = $office->call('POST', '/v1/pin-resets/' . (int) ($row['id'] ?? 0) . '/approve', []);
    Smoke::status('approve twice', $r, 409, 'PIN_RESET_DECIDED');

    echo "== cashier sets the new PIN\n";
    $r = $mgr->call('GET', '/v1/auth/pin/reset-status?ref=' . $ref, null, ['token' => $cred]);
    Smoke::check('till sees approved', ($r['body']['data']['status'] ?? '') === 'approved' && !empty($r['body']['data']['approved_until']), $r['raw']);
    $r = $mgr->call('POST', '/v1/auth/pin/reset-complete', ['ref' => $ref, 'pin' => '7391', 'pin_confirm' => '7392'], ['token' => $cred]);
    Smoke::status('PINs must match', $r, 422);
    $r = $mgr->call('POST', '/v1/auth/pin/reset-complete', ['ref' => $ref, 'pin' => '1234', 'pin_confirm' => '1234'], ['token' => $cred]);
    Smoke::status('simple PIN refused', $r, 422);
    $r = $mgr->call('POST', '/v1/auth/pin/reset-complete', ['ref' => $ref, 'pin' => $startPin, 'pin_confirm' => $startPin], ['token' => $cred]);
    Smoke::status('old PIN refused', $r, 422);
    $r = $mgr->call('POST', '/v1/auth/pin/reset-complete', ['ref' => $ref, 'pin' => '7391', 'pin_confirm' => '7391'], ['token' => $cred]);
    Smoke::check('new PIN saved', $r['status'] === 200 && ($r['body']['data']['status'] ?? '') === 'completed', $r['raw']);
    $r = $mgr->call('POST', '/v1/auth/pin/reset-complete', ['ref' => $ref, 'pin' => '7391', 'pin_confirm' => '7391'], ['token' => $cred]);
    Smoke::status('reset cannot be reused', $r, 409, 'PIN_RESET_NOT_APPROVED');
    $r = $pin($startPin);
    Smoke::status('old PIN no longer works', $r, 401, 'INVALID_PIN');
    $r = $pin('7391');
    Smoke::check('cashier signs in with the new PIN', $r['status'] === 200 && str_starts_with($r['body']['data']['access_token'] ?? '', 'pos_at_'), $r['raw']);

    echo "== refuse\n";
    $r = $mgr->call('POST', '/v1/auth/pin/reset-request', ['staff_no' => 'MEL-S007'], ['token' => $cred]);
    $ref2 = $r['body']['data']['ref'] ?? '';
    Smoke::check('new request (forgot)', $ref2 !== '' && $ref2 !== $ref, $r['raw']);
    $id2 = (int) DB::value('SELECT id FROM pin_reset_requests WHERE ref = :r', ['r' => $ref2]);
    $r = $office->call('POST', '/v1/pin-resets/' . $id2 . '/reject', ['note' => 'See me first']);
    Smoke::check('manager refuses', $r['status'] === 200 && ($r['body']['data']['status'] ?? '') === 'rejected', $r['raw']);
    $r = $mgr->call('GET', '/v1/auth/pin/reset-status?ref=' . $ref2, null, ['token' => $cred]);
    Smoke::check('till sees refused with the reason', ($r['body']['data']['status'] ?? '') === 'rejected' && ($r['body']['data']['note'] ?? '') === 'See me first', $r['raw']);

    echo "== settings\n";
    $r = $office->call('GET', '/v1/settings');
    Smoke::check('pin_policy default 3 tries', (int) ($r['body']['data']['settings']['pin_policy']['max_attempts'] ?? 0) === 3, $r['raw']);
    try {
        PinResetService::cleanPolicy(['max_attempts' => 2]);
        Smoke::check('2 tries refused', false);
    } catch (InvalidArgumentException) {
        Smoke::check('2 tries refused', true);
    }
    Smoke::check('4 tries accepted', PinResetService::cleanPolicy(['max_attempts' => 4, 'approval_minutes' => 30])['max_attempts'] === 4);

    echo "== audit\n";
    $acts = DB::column("SELECT action FROM audit_logs WHERE shop_id = :s AND action LIKE 'user.pin_%' AND created_at >= :t", ['s' => $shopId, 't' => Clock::plus(-600)]);
    foreach (['user.pin_locked', 'user.pin_reset_requested', 'user.pin_reset_approved', 'user.pin_reset_completed', 'user.pin_reset_rejected'] as $a) {
        Smoke::check("audit $a", in_array($a, $acts, true));
    }
    $v = AuditService::verify('shop:' . $shopId);
    Smoke::check('audit chain intact', $v['ok'] === true, $v);
} finally {
    DB::exec('UPDATE users SET pin_hash = :h, pin_kdf_salt = :s, pin_kdf_hash = :k, pin_kdf_iterations = :i, pin_set_at = :a,
                     pin_failed_count = 0, pin_locked_until = NULL, pin_reset_required = 0 WHERE id = :id',
        ['h' => $origPin['pin_hash'], 's' => $origPin['pin_kdf_salt'], 'k' => $origPin['pin_kdf_hash'], 'i' => $origPin['pin_kdf_iterations'],
         'a' => $origPin['pin_set_at'], 'id' => $cashierId]);
    DB::exec("UPDATE pin_reset_requests SET status = 'cancelled', active_marker = NULL WHERE shop_id = :s AND active_marker = 1 AND staff_no IN ('MEL-S007','MEL-S999')", ['s' => $shopId]);
    if ($deviceId) {
        TokenService::revokeDevice($deviceId, 'smoke_test_done');
        DB::exec("UPDATE devices SET status = 'revoked', revoked_at = :n, revoke_reason = 'smoke_test_done' WHERE id = :d", ['n' => Clock::now(), 'd' => $deviceId]);
    }
    DB::exec("DELETE FROM rate_limits WHERE bucket LIKE 'pin%' OR bucket LIKE 'fail:pin%'");
}
Smoke::finish();
