<?php
/**
 * Phase 2 smoke test that can run on ANY database state (not only a fresh import).
 * Covers the 3A.9 auth surface with its own throwaway staff member and test till:
 *
 *   invite → accept (password + PIN) → password login (errors, no-proof) → MFA set-up / confirm
 *   → MFA login (wrong code, right code, backup code, challenge reuse) → refresh rotation, grace
 *   replay, theft from another key, reuse outside grace → device-proof checks (replay, wrong URL,
 *   wrong key) → till registration, device credential limits, PIN sign-in, POS scope, manager
 *   override (self-approval refused) → idempotency → grants list / revoke one / signout-all
 *   → password forgot / reset (other sign-ins revoked) → signout → audit chain.
 *
 *   php tests/smoke/auth_core.php [api-base]
 *
 * Uses the Tema branch manager (MEL-S006, PIN 1470) as the inviter/approver. Everything the test
 * creates (staff member, till, sign-ins) is disabled / revoked at the end.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap.php';
require __DIR__ . '/ApiClient.php';
require __DIR__ . '/Smoke.php';

$base = $argv[1] ?? 'http://localhost/pos/backend/public_html/api';
$shop = 'melcom-demo';
$shopId = (int) DB::value('SELECT id FROM shops WHERE slug = :s', ['s' => $shop]);
if ($shopId === 0) {
    fwrite(STDERR, "Demo shop $shop not found.\n");
    exit(2);
}
DB::exec("DELETE FROM rate_limits WHERE bucket LIKE 'login%' OR bucket LIKE 'pin%' OR bucket LIKE 'otp%' OR bucket LIKE 'fail:%' OR bucket LIKE 'invite%' OR bucket LIKE 'password%' OR bucket LIKE 'stepup%'");

$tema = (int) DB::value("SELECT ul.location_id FROM user_locations ul JOIN users u ON u.id = ul.user_id WHERE u.shop_id = :s AND u.staff_no = 'MEL-S006' AND ul.is_primary = 1", ['s' => $shopId]);
$cashierRole = (int) DB::value("SELECT id FROM roles WHERE (shop_id = :s OR shop_id IS NULL) AND name = 'Cashier' ORDER BY shop_id DESC LIMIT 1", ['s' => $shopId]);
$email = 'p2test.' . bin2hex(random_bytes(3)) . '@melcomdemo.test';
$pw1 = 'Kente-Loom-4821!';
$pw2 = 'Volta-River-7356!';
$userId = null;
$tillId = null;

/** Wait for the next 30-second TOTP step (codes are single-use per step). */
/** All test traffic comes from one IP: clear sign-in throttles between sections (the throttling itself is tested). */
function resetLimits(): void
{
    DB::exec("DELETE FROM rate_limits WHERE bucket NOT IN ('api_default_shop', 'api_default_user')");
}

function nextStep(int $after): void
{
    while (Totp::currentStep() <= $after) {
        sleep(1);
    }
}

try {
    // ----------------------------------------------------------------- manager
    echo "== manager sign-in\n";
    $mgr = new ApiClient($base);
    $r = $mgr->call('POST', '/v1/auth/login', ['shop' => $shop, 'identifier' => 'tema.manager@melcomdemo.test', 'password' => 'wrong-password-1', 'device' => $mgr->device()]);
    Smoke::status('wrong password', $r, 401, 'INVALID_CREDENTIALS');
    $r = $mgr->call('POST', '/v1/auth/login', ['shop' => $shop, 'identifier' => 'nobody.here@melcomdemo.test', 'password' => 'wrong-password-1', 'device' => $mgr->device()]);
    Smoke::status('unknown user gets the same answer', $r, 401, 'INVALID_CREDENTIALS');
    $r = $mgr->call('POST', '/v1/auth/login', ['shop' => $shop, 'identifier' => 'tema.manager@melcomdemo.test', 'password' => 'Password@123', 'device' => $mgr->device()], ['proof' => false]);
    Smoke::status('login without device proof', $r, 401, 'DEVICE_PROOF_REQUIRED');
    $r = $mgr->call('POST', '/v1/auth/login', ['shop' => $shop, 'identifier' => 'tema.manager@melcomdemo.test', 'password' => 'Password@123', 'device' => $mgr->device()]);
    $mgr->token = $r['body']['data']['access_token'] ?? null;
    Smoke::check('manager signed in (pos_at_ token)', str_starts_with((string) $mgr->token, 'pos_at_'), $r['raw']);

    // ----------------------------------------------------------------- invite
    echo "== invite + accept\n";
    $r = $mgr->call('POST', '/v1/users/invite', ['name' => 'Phase Two Tester', 'email' => $email, 'role_id' => $cashierRole, 'location_ids' => [$tema]], ['idem' => Uuid::v4()]);
    $link = (string) ($r['body']['data']['invite_link'] ?? '');
    parse_str((string) parse_url($link, PHP_URL_QUERY), $q);
    $inviteToken = $q['token'] ?? '';
    Smoke::check('manager invites a cashier', $r['status'] === 201 && str_starts_with($inviteToken, 'pos_ot_'), $r['raw']);
    $anon = new ApiClient($base);
    $r = $anon->call('POST', '/v1/auth/invite/accept', ['token' => $inviteToken, 'password' => 'password', 'pin' => '5937'], ['proof' => false]);
    Smoke::status('weak password refused', $r, 422);
    $r = $anon->call('POST', '/v1/auth/invite/accept', ['token' => $inviteToken, 'password' => $pw1, 'pin' => '5937'], ['proof' => false]);
    $userId = (int) ($r['body']['data']['user_id'] ?? 0);
    $staffNo = (string) ($r['body']['data']['staff_no'] ?? '');
    Smoke::check('invite accepted → staff number', in_array($r['status'], [200, 201], true) && $userId > 0 && $staffNo !== '', $r['raw']);
    $r = $anon->call('POST', '/v1/auth/invite/accept', ['token' => $inviteToken, 'password' => $pw1], ['proof' => false]);
    Smoke::status('invite cannot be used twice', $r, 422, 'INVITE_INVALID');

    // ----------------------------------------------------------------- password login + MFA set-up
    echo "== password login, MFA set-up\n";
    $u = new ApiClient($base);
    $login = static fn (ApiClient $c, string $pw) => $c->call('POST', '/v1/auth/login', ['shop' => $shop, 'identifier' => $email, 'password' => $pw, 'device' => $c->device()], ['token' => null]);
    $r = $login($u, $pw1);
    $u->token = $r['body']['data']['access_token'] ?? null;
    Smoke::check('new staff member signs in (no MFA yet)', ($r['body']['data']['status'] ?? '') === 'ok' && $u->token !== null, $r['raw']);
    $r = $u->call('POST', '/v1/auth/mfa/setup', []);
    Smoke::status('MFA set-up needs step-up', $r, 403);
    $r = $u->call('POST', '/v1/auth/step-up', ['password' => 'not-my-password']);
    Smoke::status('step-up with wrong password', $r, 401, 'STEP_UP_FAILED');
    $r = $u->call('POST', '/v1/auth/step-up', ['password' => $pw1]);
    Smoke::check('step-up with password', $r['status'] === 200 && isset($r['body']['data']['elevated_until']), $r['raw']);
    $r = $u->call('POST', '/v1/auth/mfa/setup', []);
    $secret = (string) ($r['body']['data']['secret'] ?? '');
    Smoke::check('MFA set-up → secret + otpauth URI', $secret !== '' && str_starts_with($r['body']['data']['otpauth_uri'] ?? '', 'otpauth://'), $r['raw']);
    $step = Totp::currentStep();
    $r = $u->call('POST', '/v1/auth/mfa/confirm', ['code' => Totp::code($secret, $step)]);
    $backup = $r['body']['data']['backup_codes'] ?? [];
    Smoke::check('MFA confirmed → backup codes', $r['status'] === 200 && count($backup) >= 8, $r['raw']);

    echo "== MFA login\n";
    $u = new ApiClient($base);
    $r = $login($u, $pw1);
    $challenge = $r['body']['data']['challenge_token'] ?? '';
    Smoke::check('login → mfa_required + pos_ot challenge', ($r['body']['data']['status'] ?? '') === 'mfa_required' && str_starts_with($challenge, 'pos_ot_'), $r['raw']);
    $r = $u->call('POST', '/v1/auth/mfa', ['challenge_token' => $challenge, 'code' => '000000'], ['token' => null]);
    Smoke::status('wrong TOTP code', $r, 401, 'MFA_CODE_INVALID');
    nextStep($step);
    $step = Totp::currentStep();
    $r = $u->call('POST', '/v1/auth/mfa', ['challenge_token' => $challenge, 'code' => Totp::code($secret, $step)], ['token' => null]);
    Smoke::check('right TOTP code → tokens', $r['status'] === 200 && str_starts_with($r['body']['data']['access_token'] ?? '', 'pos_at_')
        && str_starts_with($r['body']['data']['refresh_token'] ?? '', 'pos_rt_'), $r['raw']);
    $u->token = $r['body']['data']['access_token'] ?? null;
    $refresh = (string) ($r['body']['data']['refresh_token'] ?? '');
    $grantId = (int) ($r['body']['data']['grant_id'] ?? 0);
    $r = $u->call('POST', '/v1/auth/mfa', ['challenge_token' => $challenge, 'code' => Totp::code($secret, $step)], ['token' => null]);
    Smoke::status('challenge cannot be reused', $r, 401);

    resetLimits();
    $b = new ApiClient($base);
    $r = $login($b, $pw1);
    $r = $b->call('POST', '/v1/auth/mfa', ['challenge_token' => $r['body']['data']['challenge_token'] ?? '', 'backup_code' => $backup[0] ?? ''], ['token' => null]);
    Smoke::check('backup code signs in', $r['status'] === 200 && isset($r['body']['data']['access_token']), $r['raw']);
    $b->token = $r['body']['data']['access_token'] ?? null;
    $r = $login(new ApiClient($base), $pw1);
    $r2 = $b->call('POST', '/v1/auth/mfa', ['challenge_token' => $r['body']['data']['challenge_token'] ?? '', 'backup_code' => $backup[0] ?? ''], ['token' => null]);
    Smoke::status('backup code works once', $r2, 401);

    echo "== me\n";
    $r = $u->call('GET', '/v1/auth/me');
    Smoke::check('GET /auth/me (user, permissions, locations)', $r['status'] === 200 && ($r['body']['data']['user']['id'] ?? 0) === $userId
        && in_array('pos.sell', $r['body']['data']['permissions'] ?? [], true) && !in_array('cost.view', $r['body']['data']['permissions'] ?? [], true), $r['raw']);
    $r = $u->call('GET', '/v1/me/capabilities', null, ['proof' => false]);
    Smoke::check('GET /me/capabilities without proof (back-office read)', $r['status'] === 200, $r['raw']);
    $r = $u->call('GET', '/v1/auth/me', null, ['token' => 'pos_at_' . str_repeat('A', 50)]);
    Smoke::status('bad checksum token', $r, 401);

    // ----------------------------------------------------------------- refresh
    resetLimits();
    echo "== refresh rotation, grace window, reuse detection\n";
    $r1 = $u->call('POST', '/v1/auth/refresh', ['refresh_token' => $refresh], ['token' => null, 'ath' => $refresh]);
    $new = (string) ($r1['body']['data']['refresh_token'] ?? '');
    Smoke::check('refresh → new pair', $r1['status'] === 200 && $new !== '' && $new !== $refresh, $r1['raw']);
    $r2 = $u->call('POST', '/v1/auth/refresh', ['refresh_token' => $refresh], ['token' => null, 'ath' => $refresh]);
    Smoke::check('retry within grace → SAME pair (replayed)', ($r2['body']['data']['refresh_token'] ?? '') === $new && ($r2['body']['data']['replayed'] ?? false) === true, $r2['raw']);
    $thief = new ApiClient($base);
    $r = $thief->call('POST', '/v1/auth/refresh', ['refresh_token' => $new], ['token' => null, 'ath' => $new]);
    Smoke::status('refresh token from another device key', $r, 401, 'REFRESH_TOKEN_REUSED');
    $r = $u->call('GET', '/v1/auth/me', null, ['token' => $r1['body']['data']['access_token'] ?? '']);
    Smoke::status('whole family + grant revoked after theft', $r, 401);

    $u = new ApiClient($base);
    $r = $login($u, $pw1);
    $ch = $r['body']['data']['challenge_token'] ?? '';
    nextStep($step);
    $step = Totp::currentStep();
    $r = $u->call('POST', '/v1/auth/mfa', ['challenge_token' => $ch, 'code' => Totp::code($secret, $step)], ['token' => null]);
    $u->token = $r['body']['data']['access_token'] ?? null;
    $refresh = (string) ($r['body']['data']['refresh_token'] ?? '');
    $grantId = (int) ($r['body']['data']['grant_id'] ?? 0);
    Smoke::check('signed in again', $u->token !== null, $r['raw']);
    $rr = $u->call('POST', '/v1/auth/refresh', ['refresh_token' => $refresh], ['token' => null, 'ath' => $refresh]);
    $u->token = $rr['body']['data']['access_token'] ?? null;
    DB::exec('UPDATE auth_tokens SET grace_until = :p WHERE replaced_by IS NOT NULL AND grant_id = :g', ['p' => Clock::plus(-5), 'g' => $grantId]);
    $r = $u->call('POST', '/v1/auth/refresh', ['refresh_token' => $refresh], ['token' => null, 'ath' => $refresh]);
    Smoke::status('old refresh token outside grace', $r, 401, 'REFRESH_TOKEN_REUSED');
    $ev = (int) DB::value("SELECT COUNT(*) FROM security_events WHERE event_type = 'refresh_reuse' AND user_id = :u", ['u' => $userId]);
    Smoke::check('security events recorded for both reuses', $ev >= 2, $ev);

    $u = new ApiClient($base);
    $r = $login($u, $pw1);
    $ch = $r['body']['data']['challenge_token'] ?? '';
    nextStep($step);
    $step = Totp::currentStep();
    $r = $u->call('POST', '/v1/auth/mfa', ['challenge_token' => $ch, 'code' => Totp::code($secret, $step)], ['token' => null]);
    $u->token = $r['body']['data']['access_token'] ?? null;
    $grantId = (int) ($r['body']['data']['grant_id'] ?? 0);

    // ----------------------------------------------------------------- proofs
    echo "== device proof checks\n";
    $body = json_encode(['password' => $pw1]);
    $jti = 'fixed-jti-' . bin2hex(random_bytes(4));
    $proof = $u->proof('POST', '/v1/auth/step-up', $body, $u->token, $jti);
    $r = $u->call('POST', '/v1/auth/step-up', ['password' => $pw1], ['raw_proof' => $proof]);
    Smoke::status('step-up with a valid proof', $r, 200);
    $r = $u->call('POST', '/v1/auth/step-up', ['password' => $pw1], ['raw_proof' => $proof]);
    Smoke::status('replayed proof (same jti)', $r, 401, 'DEVICE_PROOF_REPLAYED');
    $r = $u->call('POST', '/v1/auth/step-up', ['password' => $pw1], ['raw_proof' => $u->proof('POST', '/v1/auth/signout', $body, $u->token)]);
    Smoke::status('proof for another URL', $r, 401, 'DEVICE_PROOF_MISMATCH');
    $r = $u->call('POST', '/v1/auth/step-up', ['password' => $pw1], ['raw_proof' => $thief->proof('POST', '/v1/auth/step-up', $body, $u->token)]);
    Smoke::status('proof signed by another key', $r, 401, 'DEVICE_PROOF_INVALID');
    $r = $u->call('POST', '/v1/auth/step-up', ['password' => $pw1], ['raw_proof' => $u->proof('POST', '/v1/auth/step-up', json_encode(['password' => 'x']), $u->token)]);
    Smoke::status('proof for another body', $r, 401, 'DEVICE_PROOF_MISMATCH');

    // ----------------------------------------------------------------- till + PIN + override
    resetLimits();
    echo "== till registration, PIN sign-in, manager override\n";
    $tillMgr = new ApiClient($base);
    $r = $tillMgr->call('POST', '/v1/auth/login', ['shop' => $shop, 'identifier' => 'tema.manager@melcomdemo.test', 'password' => 'Password@123', 'device' => $tillMgr->device()]);
    $tillMgr->token = $r['body']['data']['access_token'] ?? null;
    $r = $tillMgr->call('POST', '/v1/devices/register', ['name' => 'Phase 2 Test Till', 'location_id' => $tema], ['idem' => Uuid::v4()]);
    Smoke::status('registering a till needs step-up', $r, 403);
    $tillMgr->call('POST', '/v1/auth/step-up', ['password' => 'Password@123']);
    $r = $tillMgr->call('POST', '/v1/devices/register', ['name' => 'Phase 2 Test Till', 'location_id' => $tema], ['idem' => Uuid::v4()]);
    $cred = (string) ($r['body']['data']['device_credential'] ?? '');
    $tillId = (int) ($r['body']['data']['device']['id'] ?? 0);
    Smoke::check('register till → pos_dv_ credential', $r['status'] === 201 && str_starts_with($cred, 'pos_dv_'), $r['raw']);
    $r = $tillMgr->call('GET', '/v1/auth/me', null, ['token' => $cred]);
    Smoke::status('till credential cannot call business endpoints', $r, 401, 'WRONG_TOKEN_TYPE');
    $r = $tillMgr->call('GET', '/v1/devices/pin-verifiers', null, ['token' => $cred]);
    Smoke::check('offline PIN verifiers include the new cashier', in_array($staffNo, array_column($r['body']['data']['verifiers'] ?? [], 'staff_no'), true), $r['raw']);
    $r = $u->call('POST', '/v1/auth/pin', ['staff_no' => $staffNo, 'pin' => '5937'], ['token' => $cred]);
    Smoke::status('PIN sign-in with a wrong-type token', $r, 401);
    $r = $tillMgr->call('POST', '/v1/auth/pin', ['staff_no' => $staffNo, 'pin' => '5937'], ['token' => $cred]);
    $pos = (string) ($r['body']['data']['access_token'] ?? '');
    Smoke::check('cashier PIN sign-in on the till', $r['status'] === 200 && str_starts_with($pos, 'pos_at_'), $r['raw']);
    $r = $tillMgr->call('GET', '/v1/auth/me', null, ['token' => $pos]);
    Smoke::check('POS grant: pos scope, pinned to Tema', ($r['body']['data']['grant']['client_type'] ?? '') === 'pos' && ($r['body']['data']['grant']['pinned_location_id'] ?? 0) === $tema, $r['raw']);
    $r = $tillMgr->call('GET', '/v1/auth/me', null, ['token' => $pos, 'proof' => false]);
    Smoke::status('POS grant needs a proof on every call', $r, 401, 'DEVICE_PROOF_REQUIRED');
    $r = $tillMgr->call('GET', '/v1/devices', null, ['token' => $pos]);
    Smoke::status('POS grant on a back-office route', $r, 403, 'POS_SCOPE_ONLY');
    $params = ['sale_id' => 999999, 'amount' => 1500];
    $r = $tillMgr->call('POST', '/v1/auth/override', ['staff_no' => $staffNo, 'pin' => '5937', 'action' => 'sale.refund', 'params' => $params], ['token' => $pos]);
    Smoke::check('cashier cannot approve their own override', $r['status'] === 403, $r['raw']);
    $r = $tillMgr->call('POST', '/v1/auth/override', ['staff_no' => 'MEL-S006', 'pin' => '1470', 'action' => 'sale.refund', 'params' => $params], ['token' => $pos]);
    Smoke::check('manager PIN → action-bound pos_ot override token', $r['status'] === 200 && str_starts_with($r['body']['data']['override_token'] ?? '', 'pos_ot_'), $r['raw']);

    // ----------------------------------------------------------------- idempotency
    echo "== idempotency\n";
    $key = Uuid::v4();
    $a = $mgr->call('PATCH', '/v1/devices/' . $tillId, ['name' => 'Phase 2 Till A'], ['idem' => $key]);
    $b2 = $mgr->call('PATCH', '/v1/devices/' . $tillId, ['name' => 'Phase 2 Till A'], ['idem' => $key]);
    Smoke::check('first call', $a['status'] === 200, $a['raw']);
    Smoke::check('same key → replayed response', $b2['status'] === 200 && ($b2['headers']['idempotent-replayed'] ?? '') === 'true', $b2['raw']);
    $x = $mgr->call('PATCH', '/v1/devices/' . $tillId, ['name' => 'Something Else'], ['idem' => $key]);
    Smoke::status('same key, different body', $x, 422, 'IDEMPOTENCY_KEY_REUSED');

    // ----------------------------------------------------------------- grants
    echo "== grants\n";
    $r = $u->call('GET', '/v1/auth/grants');
    $mine = $r['body']['data'] ?? [];
    Smoke::check('my sign-ins list marks the current one', $r['status'] === 200 && count(array_filter($mine, static fn ($g) => $g['current'])) === 1 && count($mine) >= 2, $r['raw']);
    $r = $u->call('DELETE', '/v1/auth/grants/' . (int) DB::value("SELECT id FROM auth_grants WHERE user_id = :u AND client_type = 'pos' AND revoked_at IS NULL ORDER BY id DESC LIMIT 1", ['u' => $userId]));
    Smoke::status('end the till sign-in from the back office', $r, 200);
    $r = $tillMgr->call('GET', '/v1/auth/me', null, ['token' => $pos]);
    Smoke::status('revoked till token rejected on the very next call', $r, 401);
    $r = $u->call('DELETE', '/v1/auth/grants/1');
    Smoke::status("cannot end someone else's sign-in", $r, 404);

    // ----------------------------------------------------------------- password forgot / reset
    resetLimits();
    echo "== password forgot / reset\n";
    $r = $anon->call('POST', '/v1/auth/password/forgot', ['shop' => $shop, 'identifier' => 'nobody.here@melcomdemo.test'], ['proof' => false]);
    Smoke::status('forgot: unknown account, same answer', $r, 200);
    $r = $anon->call('POST', '/v1/auth/password/forgot', ['shop' => $shop, 'identifier' => $email], ['proof' => false]);
    Smoke::status('forgot: real account', $r, 200);
    $payload = (string) DB::value("SELECT payload FROM outbox WHERE shop_id = :s AND topic = 'email.password_reset' ORDER BY id DESC LIMIT 1", ['s' => $shopId]);
    $msg = OutboxService::unseal(Json::decode($payload));
    parse_str((string) parse_url((string) ($msg['link'] ?? ''), PHP_URL_QUERY), $q);
    $resetToken = $q['token'] ?? '';
    Smoke::check('reset link e-mailed (sealed in the outbox)', (int) ($msg['user_id'] ?? 0) === $userId && str_starts_with($resetToken, 'pos_ot_'), $msg);
    $r = $anon->call('POST', '/v1/auth/password/reset', ['token' => $resetToken, 'password' => $pw2], ['proof' => false]);
    Smoke::status('password reset', $r, 200);
    $r = $anon->call('POST', '/v1/auth/password/reset', ['token' => $resetToken, 'password' => $pw2 . 'x'], ['proof' => false]);
    Smoke::status('reset link works once', $r, 422, 'RESET_TOKEN_INVALID');
    $r = $u->call('GET', '/v1/auth/me');
    Smoke::status('existing sign-ins ended by the reset', $r, 401);
    $r = $login(new ApiClient($base), $pw1);
    Smoke::status('old password refused', $r, 401, 'INVALID_CREDENTIALS');
    $u = new ApiClient($base);
    $r = $login($u, $pw2);
    $ch = $r['body']['data']['challenge_token'] ?? '';
    nextStep($step);
    $step = Totp::currentStep();
    $r = $u->call('POST', '/v1/auth/mfa', ['challenge_token' => $ch, 'code' => Totp::code($secret, $step)], ['token' => null]);
    $u->token = $r['body']['data']['access_token'] ?? null;
    Smoke::check('new password + MFA signs in', $u->token !== null, $r['raw']);

    // ----------------------------------------------------------------- signout
    resetLimits();
    echo "== signout / signout-all\n";
    $u2 = new ApiClient($base);
    $r = $login($u2, $pw2);
    $ch = $r['body']['data']['challenge_token'] ?? '';
    nextStep($step);
    $step = Totp::currentStep();
    $r = $u2->call('POST', '/v1/auth/mfa', ['challenge_token' => $ch, 'code' => Totp::code($secret, $step)], ['token' => null]);
    $u2->token = $r['body']['data']['access_token'] ?? null;
    $r = $u2->call('POST', '/v1/auth/signout');
    Smoke::status('signout', $r, 200);
    $r = $u2->call('GET', '/v1/auth/me');
    Smoke::status('token dead after signout', $r, 401);
    $r = $u->call('POST', '/v1/auth/signout-all');
    Smoke::check('signout-all', $r['status'] === 200, $r['raw']);
    $r = $u->call('GET', '/v1/auth/me');
    Smoke::status('token dead after signout-all', $r, 401);

    echo "== audit chain\n";
    $v = AuditService::verify('shop:' . $shopId);
    Smoke::check('audit hash chain intact', $v['ok'] === true && $v['checked'] > 0, $v);
} finally {
    if ($userId) {
        TokenService::revokeUserGrants($shopId, $userId, null, 'smoke_test_done');
        DB::exec('DELETE FROM mfa_secrets WHERE user_id = :u', ['u' => $userId]);
        DB::exec('DELETE FROM mfa_backup_codes WHERE user_id = :u', ['u' => $userId]);
        DB::exec("UPDATE users SET status = 'disabled', mfa_enabled = 0, deleted_at = :n WHERE id = :u", ['n' => Clock::now(), 'u' => $userId]);
    }
    if ($tillId) {
        TokenService::revokeDevice($tillId, 'smoke_test_done');
        DB::exec("UPDATE devices SET status = 'revoked', revoked_at = :n, revoke_reason = 'smoke_test_done' WHERE id = :d", ['n' => Clock::now(), 'd' => $tillId]);
    }
    DB::exec("DELETE FROM rate_limits WHERE bucket LIKE 'login%' OR bucket LIKE 'pin%' OR bucket LIKE 'fail:%'");
}
Smoke::finish();
