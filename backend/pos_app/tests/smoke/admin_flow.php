<?php
/** Phase 2 smoke: Super Admin sign-in (MFA always), pos_sa scope isolation. Seed DB required. */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap.php';
require __DIR__ . '/ApiClient.php';
require __DIR__ . '/Smoke.php';

$base = $argv[1] ?? 'http://localhost/pos/backend/public_html/api';
$email = $argv[2] ?? (string) DB::value('SELECT email FROM platform_admins ORDER BY id LIMIT 1');
$c = new ApiClient($base);

$r = $c->call('POST', '/v1/admin/auth/login', ['email' => $email, 'password' => 'Password@123', 'device' => $c->device()]);
Smoke::check('admin login → MFA (always)', $r['status'] === 200 && in_array($r['body']['data']['status'] ?? '', ['mfa_required', 'mfa_enroll_required'], true), $r['raw']);
$secret = $r['body']['data']['secret'] ?? null;
if ($secret === null) {
    echo "  (admin already enrolled; pass the TOTP secret via ADMIN_TOTP_SECRET to continue)\n";
    $secret = getenv('ADMIN_TOTP_SECRET') ?: '';
}
$r = $c->call('POST', '/v1/admin/auth/mfa', ['challenge_token' => $r['body']['data']['challenge_token'] ?? '', 'code' => Totp::code($secret, Totp::currentStep())]);
Smoke::check('admin MFA → pos_sa token', $r['status'] === 200 && str_starts_with($r['body']['data']['access_token'] ?? '', 'pos_sa_'), $r['raw']);
$c->token = $r['body']['data']['access_token'] ?? null;

$r = $c->call('GET', '/v1/admin/auth/me');
Smoke::check('GET /admin/auth/me', $r['status'] === 200 && ($r['body']['data']['type'] ?? '') === 'admin', $r['raw']);
$r = $c->call('GET', '/v1/auth/me');
Smoke::check('pos_sa rejected on tenant routes', $r['status'] === 401, $r['raw']);

$r = $c->call('POST', '/v1/admin/auth/signout');
Smoke::status('admin signout', $r, 200);
Smoke::finish();
