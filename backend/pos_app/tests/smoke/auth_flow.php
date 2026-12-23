<?php
/**
 * Phase 2 smoke test: the full auth surface against a running server with the SEED database.
 *
 *   php tests/smoke/auth_flow.php [base_url]
 *   default base_url: http://localhost/pos/backend/public_html/api
 *
 * Re-import database/database.sql first: this script enrols the owner's MFA and pairs Till 1.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap.php';
require __DIR__ . '/ApiClient.php';
require __DIR__ . '/Smoke.php';

$base = $argv[1] ?? 'http://localhost/pos/backend/public_html/api';
$c = new ApiClient($base);
$shop = 'melcom-demo';

echo "== password login (owner, MFA enrolment forced)\n";
$r = $c->call('POST', '/v1/auth/login', ['shop' => $shop, 'identifier' => 'owner@melcomdemo.test', 'password' => 'wrong-password-1', 'device' => $c->device()]);
Smoke::status('wrong password', $r, 401, 'INVALID_CREDENTIALS');

$r = $c->call('POST', '/v1/auth/login', ['shop' => $shop, 'identifier' => 'owner@melcomdemo.test', 'password' => 'Password@123', 'device' => $c->device()], ['proof' => false]);
Smoke::status('login without device proof', $r, 401, 'DEVICE_PROOF_REQUIRED');

$r = $c->call('POST', '/v1/auth/login', ['shop' => $shop, 'identifier' => 'owner@melcomdemo.test', 'password' => 'Password@123', 'device' => $c->device()]);
Smoke::check('login → mfa_enroll_required', $r['status'] === 200 && ($r['body']['data']['status'] ?? '') === 'mfa_enroll_required', $r['raw']);
$secret = $r['body']['data']['secret'] ?? '';
$challenge = $r['body']['data']['challenge_token'] ?? '';

$r = $c->call('POST', '/v1/auth/mfa', ['challenge_token' => $challenge, 'code' => '000000']);
Smoke::status('wrong TOTP code', $r, 401, 'MFA_CODE_INVALID');

$r = $c->call('POST', '/v1/auth/mfa', ['challenge_token' => $challenge, 'code' => Totp::code($secret, Totp::currentStep())]);
Smoke::check('MFA enrolment → tokens + backup codes', $r['status'] === 200 && str_starts_with($r['body']['data']['access_token'] ?? '', 'pos_at_')
    && count($r['body']['data']['backup_codes'] ?? []) >= 8, $r['raw']);
$c->token = $r['body']['data']['access_token'] ?? null;
$refresh = $r['body']['data']['refresh_token'] ?? '';

$r = $c->call('POST', '/v1/auth/mfa', ['challenge_token' => $challenge, 'code' => Totp::code($secret, Totp::currentStep())], ['token' => null]);
Smoke::status('challenge cannot be reused', $r, 401);

echo "== me / capabilities\n";
$r = $c->call('GET', '/v1/auth/me');
Smoke::check('GET /auth/me', $r['status'] === 200 && ($r['body']['data']['user']['role']['is_owner'] ?? false) === true
    && in_array('cost.view', $r['body']['data']['permissions'] ?? [], true) && count($r['body']['data']['locations'] ?? []) === 5, $r['raw']);
$r = $c->call('GET', '/v1/me/capabilities', null, ['proof' => false]);
Smoke::check('GET /me/capabilities (no proof needed for reads)', $r['status'] === 200 && isset($r['body']['data']['features']['transfers']), $r['raw']);
$r = $c->call('GET', '/v1/auth/me', null, ['token' => 'pos_at_' . str_repeat('A', 50)]);
Smoke::status('garbage token', $r, 401);

echo "== refresh rotation, grace window, reuse detection\n";
$r1 = $c->call('POST', '/v1/auth/refresh', ['refresh_token' => $refresh], ['token' => null, 'ath' => $refresh]);
Smoke::check('refresh → new pair', $r1['status'] === 200 && ($r1['body']['data']['refresh_token'] ?? $refresh) !== $refresh, $r1['raw']);
$r2 = $c->call('POST', '/v1/auth/refresh', ['refresh_token' => $refresh], ['token' => null, 'ath' => $refresh]);
Smoke::check('retry within grace → SAME pair', $r2['status'] === 200 && ($r2['body']['data']['refresh_token'] ?? '') === ($r1['body']['data']['refresh_token'] ?? 'x')
    && ($r2['body']['data']['replayed'] ?? false) === true, $r2['raw']);
$thief = new ApiClient($base);
$r = $thief->call('POST', '/v1/auth/refresh', ['refresh_token' => $r1['body']['data']['refresh_token']], ['token' => null, 'ath' => $r1['body']['data']['refresh_token']]);
Smoke::status('refresh token from another device key', $r, 401, 'REFRESH_TOKEN_REUSED');
$r = $c->call('GET', '/v1/auth/me', null, ['token' => $r1['body']['data']['access_token']]);
Smoke::status('whole family + grant revoked after theft', $r, 401);

echo "== fresh login (MFA now confirmed) and reuse-after-grace\n";
$r = $c->call('POST', '/v1/auth/login', ['shop' => $shop, 'identifier' => 'owner@melcomdemo.test', 'password' => 'Password@123', 'device' => $c->device()], ['token' => null]);
Smoke::check('login → mfa_required', ($r['body']['data']['status'] ?? '') === 'mfa_required', $r['raw']);
$challenge = $r['body']['data']['challenge_token'] ?? '';
// Same 30-second step was used above → wait for the next step (TOTP replay protection).
$step = Totp::currentStep();
while (Totp::currentStep() === $step) {
    sleep(1);
}
$r = $c->call('POST', '/v1/auth/mfa', ['challenge_token' => $challenge, 'code' => Totp::code($secret, Totp::currentStep())], ['token' => null]);
Smoke::check('MFA → signed in', $r['status'] === 200 && isset($r['body']['data']['access_token']), $r['raw']);
$c->token = $r['body']['data']['access_token'] ?? null;
$refresh = $r['body']['data']['refresh_token'] ?? '';
$ownerGrant = $r['body']['data']['grant_id'] ?? 0;

$rr = $c->call('POST', '/v1/auth/refresh', ['refresh_token' => $refresh], ['token' => null, 'ath' => $refresh]);
Smoke::check('refresh', $rr['status'] === 200, $rr['raw']);
$c->token = $rr['body']['data']['access_token'] ?? null;
$refresh2 = $rr['body']['data']['refresh_token'] ?? '';
// Push the old token's grace window into the past instead of sleeping 10 s.
DB::exec("UPDATE auth_tokens SET grace_until = :p WHERE replaced_by IS NOT NULL AND grant_id = :g", ['p' => Clock::plus(-5), 'g' => $ownerGrant]);
$r = $c->call('POST', '/v1/auth/refresh', ['refresh_token' => $refresh], ['token' => null, 'ath' => $refresh]);
Smoke::status('reuse outside grace', $r, 401, 'REFRESH_TOKEN_REUSED');
$ev = DB::value("SELECT COUNT(*) FROM security_events WHERE event_type = 'refresh_reuse' AND severity = 'critical'");
Smoke::check('security event refresh_reuse recorded', (int) $ev >= 2, $ev);

echo "== proof checks\n";
$r = $c->call('POST', '/v1/auth/login', ['shop' => $shop, 'identifier' => 'owner@melcomdemo.test', 'password' => 'Password@123', 'device' => $c->device()], ['token' => null]);
$challenge = $r['body']['data']['challenge_token'] ?? '';
while (Totp::currentStep() === $step + 1) {
    sleep(1);
}
$r = $c->call('POST', '/v1/auth/mfa', ['challenge_token' => $challenge, 'code' => Totp::code($secret, Totp::currentStep())], ['token' => null]);
$c->token = $r['body']['data']['access_token'] ?? null;
$jti = 'fixed-jti-' . bin2hex(random_bytes(4));
$proof = $c->proof('POST', '/v1/auth/step-up', json_encode(['password' => 'Password@123']), $c->token, $jti);
$r = $c->call('POST', '/v1/auth/step-up', ['password' => 'Password@123'], ['raw_proof' => $proof]);
Smoke::check('step-up with password', $r['status'] === 200 && isset($r['body']['data']['elevated_until']), $r['raw']);
$r = $c->call('POST', '/v1/auth/step-up', ['password' => 'Password@123'], ['raw_proof' => $proof]);
Smoke::status('replayed proof (same jti)', $r, 401, 'DEVICE_PROOF_REPLAYED');
$r = $c->call('POST', '/v1/auth/step-up', ['password' => 'Password@123'], ['raw_proof' => $c->proof('POST', '/v1/auth/signout', json_encode(['password' => 'Password@123']), $c->token)]);
Smoke::status('proof for another URL', $r, 401, 'DEVICE_PROOF_MISMATCH');
$r = $c->call('POST', '/v1/auth/step-up', ['password' => 'Password@123'], ['raw_proof' => $thief->proof('POST', '/v1/auth/step-up', json_encode(['password' => 'Password@123']), $c->token)]);
Smoke::status('proof signed by another key', $r, 401, 'DEVICE_PROOF_INVALID');

echo "== till registration (pairs seeded 'Accra Till 1') and PIN sign-in\n";
$r = $c->call('POST', '/v1/devices/register', ['name' => 'Accra Till 1', 'location_id' => 2, 'pair_device_id' => 1], ['idem' => Uuid::v4()]);
Smoke::check('register till', $r['status'] === 201 && str_starts_with($r['body']['data']['device_credential'] ?? '', 'pos_dv_'), $r['raw']);
$deviceCred = $r['body']['data']['device_credential'] ?? '';

$r = $c->call('GET', '/v1/devices/current', null, ['token' => $deviceCred]);
Smoke::check('till credential: GET /devices/current', $r['status'] === 200 && ($r['body']['data']['location']['id'] ?? 0) === 2, $r['raw']);
$r = $c->call('GET', '/v1/auth/me', null, ['token' => $deviceCred]);
Smoke::status('till credential cannot call business endpoints', $r, 401, 'WRONG_TOKEN_TYPE');
$r = $c->call('POST', '/v1/devices/heartbeat', ['app_version' => '1.0.0', 'queue_pending' => 0, 'shift_open' => false], ['token' => $deviceCred]);
Smoke::check('heartbeat', $r['status'] === 200 && isset($r['body']['data']['catalog_version']), $r['raw']);
$r = $c->call('GET', '/v1/devices/pin-verifiers', null, ['token' => $deviceCred]);
$staff = array_column($r['body']['data']['verifiers'] ?? [], 'staff_no');
Smoke::check('PIN verifiers only for this branch\'s sellers', $r['status'] === 200 && in_array('MEL-S004', $staff, true) && !in_array('MEL-S003', $staff, true), $r['raw']);

$r = $c->call('POST', '/v1/auth/pin', ['staff_no' => 'MEL-S004', 'pin' => '1111'], ['token' => $deviceCred]);
Smoke::status('wrong PIN', $r, 401, 'INVALID_PIN');
$r = $c->call('POST', '/v1/auth/pin', ['staff_no' => 'MEL-S004', 'pin' => '2580'], ['token' => $deviceCred]);
Smoke::check('cashier PIN sign-in', $r['status'] === 200 && str_starts_with($r['body']['data']['access_token'] ?? '', 'pos_at_'), $r['raw']);
$cashierToken = $r['body']['data']['access_token'] ?? '';

$r = $c->call('GET', '/v1/auth/me', null, ['token' => $cashierToken]);
Smoke::check('cashier me: pos scope, pinned to branch 2, no cost.view', $r['status'] === 200 && ($r['body']['data']['grant']['client_type'] ?? '') === 'pos'
    && ($r['body']['data']['grant']['pinned_location_id'] ?? 0) === 2 && !in_array('cost.view', $r['body']['data']['permissions'] ?? [], true), $r['raw']);
$r = $c->call('GET', '/v1/auth/me', null, ['token' => $cashierToken, 'proof' => false]);
Smoke::status('POS grant without proof', $r, 401, 'DEVICE_PROOF_REQUIRED');
$r = $c->call('GET', '/v1/devices', null, ['token' => $cashierToken]);
Smoke::status('POS grant on back-office route', $r, 403, 'POS_SCOPE_ONLY');

echo "== manager override (maker-checker)\n";
$params = ['sale_id' => 3, 'amount' => 1500];
$r = $c->call('POST', '/v1/auth/override', ['staff_no' => 'MEL-S004', 'pin' => '2580', 'action' => 'sale.refund', 'params' => $params], ['token' => $cashierToken]);
Smoke::check('cashier cannot self-approve', $r['status'] === 403 && in_array($r['body']['code'] ?? '', ['SELF_APPROVAL', 'APPROVER_NOT_ALLOWED'], true), $r['raw']);
$r = $c->call('POST', '/v1/auth/override', ['staff_no' => 'MEL-S002', 'pin' => '1470', 'action' => 'sale.refund', 'params' => $params], ['token' => $cashierToken]);
Smoke::check('manager approves → pos_ot token', $r['status'] === 200 && str_starts_with($r['body']['data']['override_token'] ?? '', 'pos_ot_'), $r['raw']);

echo "== idempotency\n";
$key = Uuid::v4();
$a = $c->call('PATCH', '/v1/devices/1', ['name' => 'Accra Till One'], ['idem' => $key]);
$b = $c->call('PATCH', '/v1/devices/1', ['name' => 'Accra Till One'], ['idem' => $key]);
Smoke::check('first call', $a['status'] === 200, $a['raw']);
Smoke::check('same key → replayed response', $b['status'] === 200 && ($b['headers']['idempotent-replayed'] ?? '') === 'true' && $b['body']['data'] == $a['body']['data'], $b['raw']);
$x = $c->call('PATCH', '/v1/devices/1', ['name' => 'Something Else'], ['idem' => $key]);
Smoke::status('same key, different body', $x, 422, 'IDEMPOTENCY_KEY_REUSED');

echo "== grants, revocation takes effect on the very next request\n";
$r = $c->call('GET', '/v1/users/4/grants');
Smoke::check('owner lists cashier grants', $r['status'] === 200 && count($r['body']['data'] ?? []) >= 1, $r['raw']);
$r = $c->call('DELETE', '/v1/users/4/grants', ['reason' => 'smoke test']);
Smoke::check('owner revokes cashier grants', $r['status'] === 200 && ($r['body']['data']['grants_revoked'] ?? 0) >= 1, $r['raw']);
$r = $c->call('GET', '/v1/auth/me', null, ['token' => $cashierToken]);
Smoke::status('revoked cashier token rejected', $r, 401);
$r = $c->call('GET', '/v1/auth/grants');
Smoke::check('my grants list marks current', $r['status'] === 200 && count(array_filter($r['body']['data'] ?? [], static fn ($g) => $g['current'])) === 1, $r['raw']);

echo "== notifications, devices, password forgot, client errors\n";
$r = $c->call('GET', '/v1/notifications');
Smoke::check('notifications list', $r['status'] === 200 && isset($r['body']['meta']['unread']), $r['raw']);
$r = $c->call('GET', '/v1/devices');
Smoke::check('device list', $r['status'] === 200 && count($r['body']['data'] ?? []) >= 1, $r['raw']);
$r = $c->call('POST', '/v1/auth/password/forgot', ['shop' => $shop, 'identifier' => 'nobody@example.com'], ['token' => null, 'proof' => false]);
Smoke::status('forgot (unknown account, same answer)', $r, 200);
$r = $c->call('POST', '/v1/client-errors', ['message' => 'TypeError: x is undefined', 'url' => '/pos?token=secret'], ['token' => null, 'proof' => false]);
Smoke::status('client error report', $r, 202);
$r = $c->call('POST', '/v1/api-keys', ['name' => 'ERP', 'scopes' => ['catalog']]);
Smoke::status('API keys need Enterprise plan', $r, 403, 'FEATURE_NOT_IN_PLAN');

echo "== sign out\n";
$r = $c->call('POST', '/v1/auth/signout');
Smoke::status('signout', $r, 200);
$r = $c->call('GET', '/v1/auth/me');
Smoke::status('token dead after signout', $r, 401);

echo "== audit chain\n";
$v = AuditService::verify('shop:1');
Smoke::check('audit hash chain intact', $v['ok'] === true && $v['checked'] > 0, $v);

Smoke::finish();
