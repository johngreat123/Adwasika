<?php
/**
 * Authentication flows (Section 3A): password login (+MFA), PIN sign-in on registered tills,
 * refresh rotation with grace window and reuse detection, step-up, manager override,
 * password forgot/reset/change, invite acceptance, PIN setup, MFA enrolment.
 *
 * No sessions, no cookies, no JWT: every result is a set of opaque tokens bound to a grant
 * and a device key.
 */

declare(strict_types=1);

final class AuthService
{
    /** bcrypt of a random string — dummy verify for unknown users (no user enumeration). */
    private const DUMMY_HASH = '$2y$12$FpiMwMw0TF4OA1pBvR7oNeEYCRmKmnjVXZdxOwiNFIHJt0qzyy1FS';
    private const GENERIC_LOGIN_ERROR = 'The details you entered are not correct.';

    // =========================================================== password login (tenant)

    public static function login(Request $req): array
    {
        $in = Validator::make($req->json(), [
            'shop'          => 'required|string|max:64',
            'identifier'    => 'required|string|max:190',
            'password'      => 'required|string|max:200|raw',
            'device'        => 'required|array',
            'captcha_token' => 'nullable|string|max:2048',
        ]);
        $slug = strtolower($in['shop']);
        $identifier = self::normaliseIdentifier($in['identifier']);
        $acct = $slug . '|' . $identifier;

        // Per-IP limit is applied once by the route (RateLimitMiddleware, rate => login_per_ip).
        RateLimiter::hit('login_per_account', $acct);
        RateLimiter::assertNotBlocked('login', $acct);
        Captcha::enforce(RateLimiter::failures('login', $acct), $in['captcha_token'], $req->ip);

        // Device key: the request must be signed by the key being registered (proof of possession).
        $pk = DeviceProof::validatePublicKey($in['device']['public_key'] ?? null);
        if ($pk === null) {
            throw ValidationException::field('device.public_key', 'Device key must be an ECDSA P-256 public key (SPKI, base64).');
        }
        DeviceProof::assert($req, $pk['spki'], null, null);

        $shop = DB::one('SELECT * FROM shops WHERE slug = :s', ['s' => $slug]);
        $user = null;
        if ($shop !== null) {
            $col = str_contains($identifier, '@') ? 'email' : 'phone';
            $user = DB::one("SELECT u.*, r.is_owner, r.name AS role_name, r.location_scope FROM users u JOIN roles r ON r.id = u.role_id
                              WHERE u.shop_id = :s AND u.$col = :i AND u.deleted_at IS NULL", ['s' => (int) $shop['id'], 'i' => $identifier]);
        }
        $hash = ($user !== null && $user['password_hash'] !== null) ? $user['password_hash'] : self::DUMMY_HASH;
        $ok = password_verify($in['password'], $hash) && $user !== null && $user['password_hash'] !== null;
        if (!$ok) {
            $fails = RateLimiter::failure('login', $acct);
            RateLimiter::failure('login_ip', $req->ip, 10);
            if ($user !== null && $fails >= 10 && $fails % 5 === 0) {
                SecurityEventService::record('login_bruteforce', 'warning', ['shop_id' => (int) $shop['id'], 'user_id' => (int) $user['id']], ['failures' => $fails]);
            }
            throw new UnauthorizedException(self::GENERIC_LOGIN_ERROR, 'INVALID_CREDENTIALS',
                ['captcha_required' => Captcha::requiredAfter($fails)]);
        }
        RateLimiter::clear('login', $acct);

        if ($user['status'] !== 'active') {
            throw new ForbiddenException('This account is not active. Contact your shop owner.', 'ACCOUNT_DISABLED');
        }
        if (in_array($shop['status'], ['suspended', 'closed'], true)) {
            throw new ForbiddenException('This shop account is suspended. Contact support.', 'SHOP_SUSPENDED');
        }
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            DB::exec('UPDATE users SET password_hash = :h WHERE id = :id', ['h' => password_hash($in['password'], PASSWORD_DEFAULT), 'id' => (int) $user['id']]);
        }

        $dev = DeviceService::resolveForSignIn((int) $shop['id'], $in['device'], $req);
        $mfaRequired = (int) $user['is_owner'] === 1 || (int) $user['mfa_enabled'] === 1;
        if ($mfaRequired) {
            return self::mfaChallenge('user', (int) $user['id'], (int) $shop['id'], $dev, 'backoffice', (string) ($user['email'] ?? $user['phone']));
        }
        return self::completeUserLogin($user, $shop, $dev, 'password', $req);
    }

    /** Issue the grant + tokens for a tenant user after all factors passed. */
    private static function completeUserLogin(array $user, array $shop, array $dev, string $authLevel, Request $req): array
    {
        $pair = DB::transaction(static function () use ($user, $shop, $dev, $authLevel, $req): array {
            $scopes = ['backoffice', 'reports'];
            if ((int) $user['is_owner'] === 1) {
                $scopes[] = 'admin';
            }
            $grant = TokenService::createGrant([
                'shop_id'          => (int) $shop['id'],
                'user_id'          => (int) $user['id'],
                'device_id'        => (int) $dev['device']['id'],
                'device_key_id'    => (int) $dev['key']['id'],
                'client_type'      => 'backoffice',
                'scopes'           => $scopes,
                'auth_level'       => $authLevel,
                'ip'               => $req->ip,
                'user_agent'       => $req->userAgent(),
                'absolute_seconds' => TokenService::absoluteSecondsFor('backoffice'),
            ]);
            DB::exec('UPDATE users SET last_login_at = :n, last_login_ip = :ip WHERE id = :id', ['n' => Clock::now(), 'ip' => $req->ip, 'id' => (int) $user['id']]);
            if ($dev['new_key']) {
                self::newDeviceAlert((int) $shop['id'], (int) $user['id'], $dev, $req);
            }
            return TokenService::issuePair($grant);
        });
        unset($pair['_refresh_id']);
        return ['status' => 'ok'] + $pair + [
            'device'               => ['id' => (int) $dev['device']['id'], 'uuid' => $dev['device']['device_uuid'], 'type' => $dev['device']['type'], 'name' => $dev['device']['name']],
            'must_change_password' => (bool) $user['must_change_password'],
        ];
    }

    private static function newDeviceAlert(int $shopId, int $userId, array $dev, Request $req): void
    {
        $prior = (int) DB::value('SELECT COUNT(*) FROM auth_grants WHERE shop_id = :s AND user_id = :u', ['s' => $shopId, 'u' => $userId]);
        if ($prior <= 1) {
            return; // first ever sign-in is not "new device"
        }
        SecurityEventService::record('new_device', 'info', ['shop_id' => $shopId, 'user_id' => $userId, 'device_id' => (int) $dev['device']['id']],
            ['user_agent' => $req->userAgent()]);
        NotificationService::toUsers($shopId, [$userId], 'security.new_device', 'New sign-in from a new device',
            'If this was not you, sign out all devices under Settings → Security and change your password.', 'device', (int) $dev['device']['id'], '/settings/security',
            'new_device:' . $dev['key']['id']);
        OutboxService::enqueue($shopId, 'email.new_device', 'new_device:' . $dev['key']['id'], [
            'shop_id' => $shopId, 'user_id' => $userId, 'device_id' => (int) $dev['device']['id'],
            'user_agent' => $req->userAgent(), 'ip' => $req->ip, 'at' => Clock::now(),
        ]);
    }

    // =========================================================== MFA challenge / enrolment

    /**
     * $kind 'user' | 'admin'. Creates a pos_ot (5 min) bound to the device key.
     * If the subject has no confirmed TOTP secret, the response asks them to ENROL first.
     */
    private static function mfaChallenge(string $kind, int $subjectId, ?int $shopId, array $dev, string $clientType, string $account): array
    {
        $col = $kind === 'admin' ? 'platform_admin_id' : 'user_id';
        $secretRow = DB::one("SELECT * FROM mfa_secrets WHERE $col = :id", ['id' => $subjectId]);
        $enroll = $secretRow === null || $secretRow['confirmed_at'] === null;
        $out = [];
        if ($enroll) {
            if ($secretRow === null) {
                $secret = Totp::generateSecret();
                DB::insert('mfa_secrets', ['shop_id' => $shopId, $col => $subjectId, 'secret_enc' => Crypto::encrypt($secret)]);
            } else {
                $secret = Crypto::decrypt($secretRow['secret_enc']);
            }
            $out['secret'] = $secret;
            $out['otpauth_uri'] = Totp::uri((string) Config::get('auth.totp_issuer', 'SaaS POS'), $account, $secret);
        }
        $ott = TokenService::issueOneTime('mfa_challenge', 60 * (int) Config::get('auth.mfa_challenge_minutes', 5), [
            'shop_id'           => $shopId,
            'user_id'           => $kind === 'user' ? $subjectId : null,
            'platform_admin_id' => $kind === 'admin' ? $subjectId : null,
            'device_id'         => (int) $dev['device']['id'],
            'payload'           => ['kind' => $kind, 'subject_id' => $subjectId, 'shop_id' => $shopId, 'device_id' => (int) $dev['device']['id'],
                                    'device_key_id' => (int) $dev['key']['id'], 'client_type' => $clientType, 'enroll' => $enroll, 'new_key' => $dev['new_key']],
        ]);
        return ['status' => $enroll ? 'mfa_enroll_required' : 'mfa_required', 'challenge_token' => $ott['token'],
                'challenge_expires_at' => Clock::iso($ott['expires_at'])] + $out;
    }

    /** POST /auth/mfa and /admin/auth/mfa */
    public static function mfa(Request $req, string $expectKind): array
    {
        $in = Validator::make($req->json(), [
            'challenge_token' => 'required|string|max:64',
            'code'            => 'nullable|string|max:10',
            'backup_code'     => 'nullable|string|max:20',
        ]);
        $ch = TokenService::findOneTime($in['challenge_token'], 'mfa_challenge');
        if ($ch === null || ($ch['payload']['kind'] ?? '') !== $expectKind) {
            throw new UnauthorizedException('This sign-in step has expired. Please sign in again.', 'MFA_CHALLENGE_INVALID');
        }
        $p = $ch['payload'];
        $kind = $p['kind'];
        $subjectId = (int) $p['subject_id'];
        RateLimiter::hit('otp_per_account', $kind . ':' . $subjectId);

        $key = DB::one('SELECT * FROM device_keys WHERE id = :id AND revoked_at IS NULL', ['id' => (int) $p['device_key_id']]);
        if ($key === null) {
            throw new UnauthorizedException('Device key not found. Please sign in again.', 'DEVICE_KEY_REVOKED');
        }
        DeviceProof::assert($req, $key['public_key_spki'], (int) $key['id'], null);

        $col = $kind === 'admin' ? 'platform_admin_id' : 'user_id';
        $secretRow = DB::one("SELECT * FROM mfa_secrets WHERE $col = :id", ['id' => $subjectId]);
        if ($secretRow === null) {
            throw new UnauthorizedException('MFA is not set up. Please sign in again.', 'MFA_CHALLENGE_INVALID');
        }
        $backupCodes = null;
        $verified = false;
        if (!empty($in['code'])) {
            $step = Totp::verify(Crypto::decrypt($secretRow['secret_enc']), $in['code'],
                $secretRow['last_used_step'] !== null ? (int) $secretRow['last_used_step'] : null);
            if ($step !== null) {
                DB::exec('UPDATE mfa_secrets SET last_used_step = :s, confirmed_at = COALESCE(confirmed_at, :now) WHERE id = :id',
                    ['s' => $step, 'now' => Clock::now(), 'id' => (int) $secretRow['id']]);
                $verified = true;
            }
        } elseif (!empty($in['backup_code']) && $secretRow['confirmed_at'] !== null) {
            $n = DB::exec("UPDATE mfa_backup_codes SET used_at = :now WHERE $col = :id AND code_hash = :h AND used_at IS NULL LIMIT 1",
                ['now' => Clock::now(), 'id' => $subjectId, 'h' => Totp::hashBackupCode($in['backup_code'])]);
            $verified = $n === 1;
        } else {
            throw ValidationException::field('code', 'Enter the 6-digit code from your authenticator app.');
        }
        if (!$verified) {
            $fails = RateLimiter::failure('mfa', $kind . ':' . $subjectId, 5);
            if ($fails >= 5) {
                DB::exec('UPDATE one_time_tokens SET consumed_at = :now WHERE id = :id AND consumed_at IS NULL', ['now' => Clock::now(), 'id' => (int) $ch['id']]);
            }
            throw new UnauthorizedException('That code is not correct.', 'MFA_CODE_INVALID');
        }
        RateLimiter::clear('mfa', $kind . ':' . $subjectId);
        if (TokenService::consumeOneTime($in['challenge_token'], 'mfa_challenge') === null) {
            throw new UnauthorizedException('This sign-in step was already used. Please sign in again.', 'MFA_CHALLENGE_INVALID');
        }
        if (!empty($p['enroll'])) {
            $backupCodes = self::regenerateBackupCodes($kind, $subjectId, $p['shop_id'] !== null ? (int) $p['shop_id'] : null);
            if ($kind === 'user') {
                DB::exec('UPDATE users SET mfa_enabled = 1 WHERE id = :id', ['id' => $subjectId]);
            }
        }

        $device = DB::one('SELECT * FROM devices WHERE id = :id', ['id' => (int) $p['device_id']]);
        $dev = ['device' => $device, 'key' => $key, 'new_key' => (bool) ($p['new_key'] ?? false)];
        if ($kind === 'admin') {
            $result = self::completeAdminLogin($subjectId, $dev, $req);
        } else {
            $user = DB::one('SELECT u.*, r.is_owner, r.location_scope FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = :id AND u.deleted_at IS NULL', ['id' => $subjectId]);
            $shop = DB::one('SELECT * FROM shops WHERE id = :id', ['id' => (int) $user['shop_id']]);
            if ($user['status'] !== 'active' || in_array($shop['status'], ['suspended', 'closed'], true)) {
                throw new ForbiddenException('This account is not active.', 'ACCOUNT_DISABLED');
            }
            $result = self::completeUserLogin($user, $shop, $dev, 'mfa', $req);
        }
        if ($backupCodes !== null) {
            $result['backup_codes'] = $backupCodes;
        }
        return $result;
    }

    public static function regenerateBackupCodes(string $kind, int $subjectId, ?int $shopId): array
    {
        $col = $kind === 'admin' ? 'platform_admin_id' : 'user_id';
        $codes = Totp::backupCodes();
        DB::transaction(static function () use ($col, $subjectId, $shopId, $codes): void {
            DB::exec("DELETE FROM mfa_backup_codes WHERE $col = :id", ['id' => $subjectId]);
            foreach ($codes as $c) {
                DB::insert('mfa_backup_codes', ['shop_id' => $shopId, $col => $subjectId, 'code_hash' => Totp::hashBackupCode($c)]);
            }
        });
        return $codes;
    }

    // =========================================================== super admin login

    public static function adminLogin(Request $req): array
    {
        $in = Validator::make($req->json(), [
            'email'         => 'required|email',
            'password'      => 'required|string|max:200|raw',
            'device'        => 'required|array',
            'captcha_token' => 'nullable|string|max:2048',
        ]);
        $acct = 'admin|' . $in['email'];
        // Per-IP limit is applied once by the route (RateLimitMiddleware, rate => login_per_ip).
        RateLimiter::hit('login_per_account', $acct);
        RateLimiter::assertNotBlocked('login', $acct);
        Captcha::enforce(RateLimiter::failures('login', $acct), $in['captcha_token'], $req->ip);
        $pk = DeviceProof::validatePublicKey($in['device']['public_key'] ?? null);
        if ($pk === null) {
            throw ValidationException::field('device.public_key', 'Device key must be an ECDSA P-256 public key (SPKI, base64).');
        }
        DeviceProof::assert($req, $pk['spki'], null, null);

        $admin = DB::one('SELECT * FROM platform_admins WHERE email = :e', ['e' => $in['email']]);
        $ok = password_verify($in['password'], $admin['password_hash'] ?? self::DUMMY_HASH) && $admin !== null;
        if (!$ok || $admin['status'] !== 'active') {
            RateLimiter::failure('login', $acct);
            throw new UnauthorizedException(self::GENERIC_LOGIN_ERROR, 'INVALID_CREDENTIALS');
        }
        RateLimiter::clear('login', $acct);
        if (password_needs_rehash($admin['password_hash'], PASSWORD_DEFAULT)) {
            DB::exec('UPDATE platform_admins SET password_hash = :h WHERE id = :id', ['h' => password_hash($in['password'], PASSWORD_DEFAULT), 'id' => (int) $admin['id']]);
        }
        $dev = DeviceService::resolveForSignIn(null, $in['device'], $req);
        // MFA is ALWAYS required for the Super Admin.
        return self::mfaChallenge('admin', (int) $admin['id'], null, $dev, 'superadmin', $admin['email']);
    }

    private static function completeAdminLogin(int $adminId, array $dev, Request $req): array
    {
        $pair = DB::transaction(static function () use ($adminId, $dev, $req): array {
            $grant = TokenService::createGrant([
                'platform_admin_id' => $adminId,
                'device_id'         => (int) $dev['device']['id'],
                'device_key_id'     => (int) $dev['key']['id'],
                'client_type'       => 'superadmin',
                'scopes'            => ['superadmin'],
                'auth_level'        => 'mfa',
                'ip'                => $req->ip,
                'user_agent'        => $req->userAgent(),
                'absolute_seconds'  => TokenService::absoluteSecondsFor('superadmin'),
            ]);
            DB::exec('UPDATE platform_admins SET last_login_at = :n, last_login_ip = :ip WHERE id = :id', ['n' => Clock::now(), 'ip' => $req->ip, 'id' => $adminId]);
            AuditService::logAs('platform_admin', $adminId, null, 'admin.sign_in', 'platform_admin', $adminId, null, ['device_id' => (int) $dev['device']['id']]);
            return TokenService::issuePair($grant);
        });
        unset($pair['_refresh_id']);
        return ['status' => 'ok'] + $pair;
    }

    // =========================================================== PIN sign-in on a registered till

    public static function pin(Request $req, AuthContext $dev): array
    {
        $in = Validator::make($req->json(), ['staff_no' => 'required|string|max:20', 'pin' => 'required|pin']);
        if ($dev->deviceType !== 'pos_till' || $dev->deviceLocationId === null) {
            throw new ForbiddenException('PIN sign-in works only on a registered till.', 'NOT_A_TILL');
        }
        RateLimiter::hit('pin_per_device', (string) $dev->deviceId);
        RateLimiter::assertNotBlocked('pin_device', (string) $dev->deviceId);

        $shopId = $dev->shopId();
        $user = DB::one('SELECT u.*, r.is_owner, r.location_scope FROM users u JOIN roles r ON r.id = u.role_id
                          WHERE u.shop_id = :s AND u.staff_no = :n AND u.deleted_at IS NULL', ['s' => $shopId, 'n' => strtoupper($in['staff_no'])]);
        if ($user !== null && (int) $user['pin_reset_required'] === 1) {
            throw new ForbiddenException('Your PIN is locked after too many wrong tries. Tap "Forgot PIN?" to ask a manager for a PIN reset.',
                'PIN_RESET_REQUIRED', ['staff_no' => $user['staff_no']]);
        }
        if ($user !== null && $user['pin_locked_until'] !== null && Clock::isFuture($user['pin_locked_until'])) {
            throw new RateLimitException((int) Clock::toTs($user['pin_locked_until']) - Clock::ts(), 'Too many wrong PINs. Please wait before trying again.', 'PIN_LOCKED');
        }
        $ok = password_verify($in['pin'], $user['pin_hash'] ?? self::DUMMY_HASH) && $user !== null && $user['pin_hash'] !== null;
        if (!$ok) {
            RateLimiter::failure('pin_device', (string) $dev->deviceId, 5);
            $left = $user !== null && $user['pin_hash'] !== null ? PinResetService::recordFailure($user, $dev) : null;
            if ($left === 0) {
                throw new ForbiddenException('Too many wrong PINs. Your PIN is now locked. Tap "Forgot PIN?" to ask a manager for a PIN reset.',
                    'PIN_RESET_REQUIRED', ['staff_no' => $user['staff_no']]);
            }
            throw new UnauthorizedException('Staff number or PIN is not correct.' . ($left !== null ? ' ' . $left . ($left === 1 ? ' try' : ' tries') . ' left before your PIN locks.' : ''),
                'INVALID_PIN', $left !== null ? ['attempts_left' => $left] : null);
        }
        if ($user['status'] !== 'active') {
            throw new ForbiddenException('This account is not active.', 'ACCOUNT_DISABLED');
        }
        $atBranch = $user['location_scope'] === 'all' || (int) DB::value(
            'SELECT COUNT(*) FROM user_locations WHERE shop_id = :s AND user_id = :u AND location_id = :l',
            ['s' => $shopId, 'u' => (int) $user['id'], 'l' => $dev->deviceLocationId]) > 0;
        if (!$atBranch) {
            throw new ForbiddenException('You are not assigned to this branch, so you cannot sign in on this till.', 'WRONG_BRANCH');
        }
        $perms = self::loadPermissions((int) $user['role_id'], (bool) $user['is_owner']);
        if (!in_array('pos.sell', $perms, true)) {
            throw new ForbiddenException('Your role cannot use the POS.', 'PERMISSION_DENIED');
        }
        DB::exec('UPDATE users SET pin_failed_count = 0, pin_locked_until = NULL, last_login_at = :n, last_login_ip = :ip WHERE id = :id',
            ['n' => Clock::now(), 'ip' => $req->ip, 'id' => (int) $user['id']]);
        RateLimiter::clear('pin_device', (string) $dev->deviceId);

        $pair = DB::transaction(static function () use ($user, $dev, $req, $shopId): array {
            $grant = TokenService::createGrant([
                'shop_id'          => $shopId,
                'user_id'          => (int) $user['id'],
                'device_id'        => $dev->deviceId,
                'device_key_id'    => $dev->deviceKeyId,
                'client_type'      => 'pos',
                'scopes'           => ['pos'],
                'auth_level'       => 'pin',
                'location_id'      => $dev->deviceLocationId,
                'ip'               => $req->ip,
                'user_agent'       => $req->userAgent(),
                'absolute_seconds' => TokenService::absoluteSecondsFor('pos'),
            ]);
            return TokenService::issuePair($grant);
        });
        unset($pair['_refresh_id']);
        return ['status' => 'ok'] + $pair + [
            'user'        => ['id' => (int) $user['id'], 'name' => $user['name'], 'staff_no' => $user['staff_no']],
            'location_id' => $dev->deviceLocationId,
            'permissions' => $perms,
        ];
    }

    /** 5 wrong → 5 min wait, doubling each further 5; alert the managers after 10. */
    private static function pinFailure(array $user, AuthContext $dev): void
    {
        $count = (int) $user['pin_failed_count'] + 1;
        $max = (int) Config::get('auth.pin_max_failures', 5);
        $lockedUntil = null;
        if ($count % $max === 0) {
            $minutes = 5 * (2 ** (intdiv($count, $max) - 1));
            $lockedUntil = Clock::plus(60 * min($minutes, 24 * 60));
        }
        DB::exec('UPDATE users SET pin_failed_count = :c, pin_locked_until = COALESCE(:l, pin_locked_until) WHERE id = :id',
            ['c' => $count, 'l' => $lockedUntil, 'id' => (int) $user['id']]);
        if ($count === (int) Config::get('auth.pin_alert_after', 10)) {
            SecurityEventService::record('pin_bruteforce', 'critical',
                ['shop_id' => (int) $user['shop_id'], 'user_id' => (int) $user['id'], 'device_id' => $dev->deviceId], ['failures' => $count]);
            NotificationService::toPermission((int) $user['shop_id'], 'pos.override_approve', $dev->deviceLocationId, 'security.pin_bruteforce',
                'Repeated wrong PINs for ' . $user['name'], 'There have been ' . $count . ' wrong PIN attempts on a till.', 'user', (int) $user['id'], '/users/' . $user['id'],
                'pin_bf:' . $user['id'] . ':' . gmdate('YmdH'));
        }
    }

    // =========================================================== refresh rotation

    public static function refresh(Request $req): array
    {
        $in = Validator::make($req->json(), ['refresh_token' => 'required|string|max:64']);
        $parsed = TokenService::parse($in['refresh_token']);
        if ($parsed === null || $parsed['prefix'] !== 'pos_rt') {
            throw new UnauthorizedException('Your sign-in has expired. Please sign in again.', 'INVALID_REFRESH_TOKEN');
        }
        $graceSeconds = (int) Config::get('auth.refresh_grace_seconds', 10);

        $outcome = DB::transaction(static function () use ($req, $parsed, $in, $graceSeconds): array {
            $tok = DB::one("SELECT * FROM auth_tokens WHERE selector = :s AND type = 'refresh' FOR UPDATE", ['s' => $parsed['selector']]);
            if ($tok === null || !TokenService::verifierMatches($parsed, $tok['verifier_hash'])) {
                return ['error' => ['INVALID_REFRESH_TOKEN', 'Your sign-in has expired. Please sign in again.']];
            }
            $grant = DB::one('SELECT * FROM auth_grants WHERE id = :g FOR UPDATE', ['g' => (int) $tok['grant_id']]);
            $key = DB::one('SELECT * FROM device_keys WHERE id = :k', ['k' => (int) $tok['device_key_id']]);
            if ($grant === null || $key === null) {
                return ['error' => ['INVALID_REFRESH_TOKEN', 'Your sign-in has expired. Please sign in again.']];
            }
            $who = ['shop_id' => $grant['shop_id'], 'user_id' => $grant['user_id'], 'platform_admin_id' => $grant['platform_admin_id'],
                    'device_id' => $grant['device_id'], 'grant_id' => (int) $grant['id']];

            $proof = DeviceProof::check($req, $key['public_key_spki'], (int) $key['id'], $in['refresh_token']);
            if ($proof === DeviceProof::BAD_SIGNATURE) {
                // A valid refresh token presented by a different device key → theft.
                TokenService::revokeFamily((string) $tok['family_id'], (int) $grant['id'], 'refresh_wrong_device');
                return ['reuse' => true, 'who' => $who, 'why' => 'wrong_device_key'];
            }
            if ($proof !== DeviceProof::OK) {
                return ['proof_error' => $proof];
            }
            if ($tok['revoked_at'] !== null || $grant['revoked_at'] !== null) {
                return ['error' => ['SESSION_REVOKED', 'You were signed out. Please sign in again.']];
            }
            if ($key['revoked_at'] !== null) {
                return ['error' => ['DEVICE_KEY_REVOKED', 'This device was revoked. Please sign in again.']];
            }
            if ($tok['used_at'] !== null) {
                if ($tok['grace_until'] !== null && Clock::isFuture($tok['grace_until']) && $tok['grace_payload'] !== null) {
                    // Idempotent retry (network drop / second tab) from the SAME device key → same new pair.
                    return ['pair' => Json::decode(Crypto::decrypt($tok['grace_payload'])), 'replayed' => true];
                }
                TokenService::revokeFamily((string) $tok['family_id'], (int) $grant['id'], 'refresh_reuse');
                return ['reuse' => true, 'who' => $who, 'why' => 'used_outside_grace'];
            }
            if (Clock::isPast($tok['expires_at']) || Clock::isPast($grant['absolute_expires_at'])) {
                return ['error' => ['REFRESH_EXPIRED', 'Your sign-in has expired. Please sign in again.']];
            }
            // Live checks on the subject.
            if ($grant['user_id'] !== null) {
                $u = DB::one('SELECT status, deleted_at FROM users WHERE id = :id', ['id' => (int) $grant['user_id']]);
                if ($u === null || $u['status'] !== 'active' || $u['deleted_at'] !== null) {
                    TokenService::revokeGrant((int) $grant['id'], 'user_inactive');
                    return ['error' => ['ACCOUNT_DISABLED', 'This account is not active.']];
                }
            } elseif ($grant['platform_admin_id'] !== null) {
                $a = DB::one('SELECT status FROM platform_admins WHERE id = :id', ['id' => (int) $grant['platform_admin_id']]);
                if ($a === null || $a['status'] !== 'active') {
                    TokenService::revokeGrant((int) $grant['id'], 'admin_inactive');
                    return ['error' => ['ACCOUNT_DISABLED', 'This account is not active.']];
                }
            }
            if ($grant['device_id'] !== null) {
                $d = DB::one('SELECT status FROM devices WHERE id = :id', ['id' => (int) $grant['device_id']]);
                if ($d === null || $d['status'] === 'revoked') {
                    return ['error' => ['DEVICE_REVOKED', 'This device was revoked.']];
                }
            }

            $pair = TokenService::issuePair($grant, (string) $tok['family_id']);
            $newRefreshId = $pair['_refresh_id'];
            unset($pair['_refresh_id']);
            DB::exec('UPDATE auth_tokens SET used_at = :now, replaced_by = :r, grace_payload = :gp, grace_until = :gu WHERE id = :id',
                ['now' => Clock::now(), 'r' => $newRefreshId, 'gp' => Crypto::encrypt(Json::encode($pair)), 'gu' => Clock::plus($graceSeconds), 'id' => (int) $tok['id']]);
            DB::exec('UPDATE auth_grants SET last_used_at = :now WHERE id = :g', ['now' => Clock::now(), 'g' => (int) $grant['id']]);
            return ['pair' => $pair, 'replayed' => false];
        });

        if (isset($outcome['reuse'])) {
            SecurityEventService::record('refresh_reuse', 'critical', $outcome['who'], ['reason' => $outcome['why']]);
            throw new UnauthorizedException('For your security you have been signed out. Please sign in again.', 'REFRESH_TOKEN_REUSED');
        }
        if (isset($outcome['proof_error'])) {
            throw DeviceProof::exception($outcome['proof_error']);
        }
        if (isset($outcome['error'])) {
            throw new UnauthorizedException($outcome['error'][1], $outcome['error'][0]);
        }
        return ['status' => 'ok'] + $outcome['pair'] + ['replayed' => $outcome['replayed']];
    }

    // =========================================================== sign out

    public static function signout(AuthContext $ctx): void
    {
        if ($ctx->grantId !== null) {
            TokenService::revokeGrant($ctx->grantId, 'signout');
        }
    }

    public static function signoutAll(AuthContext $ctx): int
    {
        if ($ctx->type === 'admin') {
            $ids = DB::column('SELECT id FROM auth_grants WHERE platform_admin_id = :a AND revoked_at IS NULL', ['a' => $ctx->adminId]);
            foreach ($ids as $id) {
                TokenService::revokeGrant((int) $id, 'signout_all');
            }
            return count($ids);
        }
        $n = TokenService::revokeUserGrants($ctx->shopId(), $ctx->userIdOrFail(), null, 'signout_all');
        AuditService::log($ctx, 'auth.signout_all', 'user', $ctx->userId, null, ['grants_revoked' => $n]);
        return $n;
    }

    // =========================================================== step-up

    public static function stepUp(Request $req, AuthContext $ctx): array
    {
        $in = Validator::make($req->json(), ['password' => 'nullable|string|max:200|raw', 'code' => 'nullable|string|max:10']);
        $subjectKey = $ctx->type . ':' . ($ctx->userId ?? $ctx->adminId);
        RateLimiter::assertNotBlocked('stepup', $subjectKey);
        $ok = false;
        $level = null;
        if ($ctx->type === 'admin' || !empty($in['code'])) {
            $col = $ctx->type === 'admin' ? 'platform_admin_id' : 'user_id';
            $sid = $ctx->type === 'admin' ? $ctx->adminId : $ctx->userId;
            $row = DB::one("SELECT * FROM mfa_secrets WHERE $col = :id AND confirmed_at IS NOT NULL", ['id' => $sid]);
            if ($row !== null && !empty($in['code'])) {
                $step = Totp::verify(Crypto::decrypt($row['secret_enc']), (string) $in['code'], $row['last_used_step'] !== null ? (int) $row['last_used_step'] : null);
                if ($step !== null) {
                    DB::exec('UPDATE mfa_secrets SET last_used_step = :s WHERE id = :id', ['s' => $step, 'id' => (int) $row['id']]);
                    $ok = true;
                    $level = 'mfa';
                }
            } elseif ($ctx->type === 'admin') {
                throw ValidationException::field('code', 'Enter your authenticator code.');
            }
        }
        if (!$ok && $ctx->type === 'user' && !empty($in['password'])) {
            $hash = (string) DB::value('SELECT password_hash FROM users WHERE id = :id', ['id' => $ctx->userId]);
            $ok = $hash !== '' && password_verify((string) $in['password'], $hash);
            $level = 'password';
        }
        if (!$ok && empty($in['password']) && empty($in['code'])) {
            throw ValidationException::field('password', 'Enter your password or authenticator code.');
        }
        if (!$ok) {
            RateLimiter::failure('stepup', $subjectKey, 3);
            SecurityEventService::record('step_up_failed', 'warning', ['shop_id' => $ctx->shopId, 'user_id' => $ctx->userId, 'platform_admin_id' => $ctx->adminId, 'grant_id' => $ctx->grantId]);
            throw new UnauthorizedException('That password or code is not correct.', 'STEP_UP_FAILED');
        }
        RateLimiter::clear('stepup', $subjectKey);
        $until = Clock::plus(60 * (int) Config::get('auth.step_up_minutes', 5));
        DB::exec('UPDATE auth_grants SET elevated_until = :u WHERE id = :g', ['u' => $until, 'g' => $ctx->grantId]);
        return ['elevated_until' => Clock::iso($until), 'method' => $level];
    }

    // =========================================================== manager override

    public static function override(Request $req, AuthContext $ctx): array
    {
        $in = Validator::make($req->json(), [
            'staff_no' => 'required|string|max:20',
            'pin'      => 'required|pin',
            'action'   => 'required|string|in:' . implode(',', array_keys(OverrideService::ACTIONS)),
            'params'   => 'required|array',
        ]);
        RateLimiter::hit('pin_per_device', 'ovr:' . ($ctx->deviceId ?? 0));
        RateLimiter::assertNotBlocked('pin_device', (string) ($ctx->deviceId ?? 0));
        $shopId = $ctx->shopId();
        $mgr = DB::one('SELECT u.*, r.is_owner, r.location_scope FROM users u JOIN roles r ON r.id = u.role_id
                         WHERE u.shop_id = :s AND u.staff_no = :n AND u.deleted_at IS NULL', ['s' => $shopId, 'n' => strtoupper($in['staff_no'])]);
        if ($mgr !== null && $mgr['pin_locked_until'] !== null && Clock::isFuture($mgr['pin_locked_until'])) {
            throw new RateLimitException((int) Clock::toTs($mgr['pin_locked_until']) - Clock::ts(), 'Too many wrong PINs. Please wait.', 'PIN_LOCKED');
        }
        $ok = password_verify($in['pin'], $mgr['pin_hash'] ?? self::DUMMY_HASH) && $mgr !== null && $mgr['pin_hash'] !== null;
        if (!$ok) {
            RateLimiter::failure('pin_device', (string) ($ctx->deviceId ?? 0), 5);
            if ($mgr !== null) {
                self::pinFailure($mgr, $ctx);
            }
            throw new UnauthorizedException('Manager staff number or PIN is not correct.', 'INVALID_PIN');
        }
        if ($mgr['status'] !== 'active') {
            throw new ForbiddenException('This manager account is not active.', 'ACCOUNT_DISABLED');
        }
        if ((int) $mgr['id'] === $ctx->userId) {
            throw new ForbiddenException('A different person must approve this (maker–checker).', 'SELF_APPROVAL');
        }
        $perms = self::loadPermissions((int) $mgr['role_id'], (bool) $mgr['is_owner']);
        $needed = OverrideService::ACTIONS[$in['action']];
        if (!in_array('pos.override_approve', $perms, true) || !in_array($needed, $perms, true)) {
            throw new ForbiddenException('This person cannot approve this action.', 'APPROVER_NOT_ALLOWED');
        }
        $loc = $ctx->pinnedLocationId ?? $ctx->deviceLocationId;
        if ($loc !== null && $mgr['location_scope'] !== 'all') {
            $at = (int) DB::value('SELECT COUNT(*) FROM user_locations WHERE shop_id = :s AND user_id = :u AND location_id = :l',
                ['s' => $shopId, 'u' => (int) $mgr['id'], 'l' => $loc]);
            if ($at === 0) {
                throw new ForbiddenException('This manager is not assigned to this branch.', 'WRONG_BRANCH');
            }
        }
        DB::exec('UPDATE users SET pin_failed_count = 0, pin_locked_until = NULL WHERE id = :id', ['id' => (int) $mgr['id']]);
        $ott = TokenService::issueOneTime('manager_override', (int) Config::get('auth.override_ttl_seconds', 60), [
            'shop_id'           => $shopId,
            'user_id'           => $ctx->userId,
            'action_hash'       => OverrideService::actionHash($in['action'], $in['params']),
            'device_id'         => $ctx->deviceId,
            'issued_by_user_id' => $ctx->userId,
            'approver_user_id'  => (int) $mgr['id'],
            'payload'           => ['action' => $in['action'], 'params' => $in['params']],
        ]);
        AuditService::log($ctx, 'override.approved', 'one_time_token', $ott['id'], null,
            ['action' => $in['action'], 'params' => $in['params'], 'approver_user_id' => (int) $mgr['id']]);
        return ['override_token' => $ott['token'], 'expires_at' => Clock::iso($ott['expires_at']), 'action' => $in['action'],
                'approver' => ['id' => (int) $mgr['id'], 'name' => $mgr['name']]];
    }

    // =========================================================== password forgot / reset / change

    public static function forgot(Request $req): void
    {
        $in = Validator::make($req->json(), ['shop' => 'required|string|max:64', 'identifier' => 'required|string|max:190']);
        $identifier = self::normaliseIdentifier($in['identifier']);
        // Per-IP limit is applied once by the route (RateLimitMiddleware, rate => password_forgot); this one is per account.
        RateLimiter::hit('password_forgot', strtolower($in['shop']) . '|' . $identifier);
        $shop = DB::one('SELECT id, name, slug FROM shops WHERE slug = :s AND status IN (\'active\',\'pending\')', ['s' => strtolower($in['shop'])]);
        if ($shop === null) {
            return;
        }
        $col = str_contains($identifier, '@') ? 'email' : 'phone';
        $user = DB::one("SELECT id, name, email, phone FROM users WHERE shop_id = :s AND $col = :i AND status = 'active' AND deleted_at IS NULL",
            ['s' => (int) $shop['id'], 'i' => $identifier]);
        if ($user === null) {
            return;
        }
        DB::transaction(static function () use ($shop, $user): void {
            $ott = TokenService::issueOneTime('password_reset', 60 * (int) Config::get('auth.ttl_password_reset_minutes', 30),
                ['shop_id' => (int) $shop['id'], 'user_id' => (int) $user['id'], 'payload' => ['user_id' => (int) $user['id']]]);
            $link = rtrim((string) Config::get('app.url'), '/') . '/reset-password?token=' . $ott['token'] . '&shop=' . rawurlencode($shop['slug']);
            OutboxService::enqueue((int) $shop['id'], $user['email'] ? 'email.password_reset' : 'sms.password_reset', 'pwreset:' . $ott['id'], [
                'shop_id' => (int) $shop['id'], 'user_id' => (int) $user['id'], 'to_email' => $user['email'], 'to_phone' => $user['phone'],
                'name' => $user['name'], 'shop_name' => $shop['name'], 'link_enc' => OutboxService::seal($link),
            ]);
        });
    }

    public static function reset(Request $req): void
    {
        $in = Validator::make($req->json(), ['token' => 'required|string|max:64', 'password' => 'required|string|max:200|raw']);
        $row = TokenService::findOneTime($in['token'], 'password_reset');
        if ($row === null) {
            throw new UnprocessableException('This reset link is invalid or has expired. Request a new one.', 'RESET_TOKEN_INVALID');
        }
        $user = DB::one('SELECT u.*, s.name AS shop_name FROM users u JOIN shops s ON s.id = u.shop_id WHERE u.id = :id', ['id' => (int) $row['user_id']]);
        if ($user === null || $user['status'] !== 'active') {
            throw new UnprocessableException('This reset link is invalid or has expired.', 'RESET_TOKEN_INVALID');
        }
        PasswordPolicy::assertPassword($in['password'], [$user['email'], $user['name'], $user['shop_name']]);
        DB::transaction(static function () use ($in, $user): void {
            if (TokenService::consumeOneTime($in['token'], 'password_reset') === null) {
                throw new UnprocessableException('This reset link was already used.', 'RESET_TOKEN_INVALID');
            }
            DB::exec('UPDATE users SET password_hash = :h, password_changed_at = :n, must_change_password = 0, row_version = row_version + 1 WHERE id = :id',
                ['h' => password_hash($in['password'], PASSWORD_DEFAULT), 'n' => Clock::now(), 'id' => (int) $user['id']]);
            $n = TokenService::revokeUserGrants((int) $user['shop_id'], (int) $user['id'], null, 'password_reset');
            AuditService::logAs('user', (int) $user['id'], (int) $user['shop_id'], 'user.password_reset', 'user', (int) $user['id'], null, ['grants_revoked' => $n]);
        });
        SecurityEventService::record('password_reset', 'info', ['shop_id' => (int) $user['shop_id'], 'user_id' => (int) $user['id']]);
    }

    public static function changePassword(Request $req, AuthContext $ctx): array
    {
        $in = Validator::make($req->json(), ['current_password' => 'required|string|max:200|raw', 'new_password' => 'required|string|max:200|raw']);
        $user = DB::one('SELECT u.*, s.name AS shop_name FROM users u JOIN shops s ON s.id = u.shop_id WHERE u.id = :id', ['id' => $ctx->userIdOrFail()]);
        RateLimiter::assertNotBlocked('stepup', 'user:' . $ctx->userId);
        if (!password_verify($in['current_password'], (string) $user['password_hash'])) {
            RateLimiter::failure('stepup', 'user:' . $ctx->userId, 3);
            throw ValidationException::field('current_password', 'Your current password is not correct.');
        }
        if (hash_equals((string) $in['current_password'], (string) $in['new_password'])) {
            throw ValidationException::field('new_password', 'Choose a password you have not used here before.');
        }
        PasswordPolicy::assertPassword($in['new_password'], [$user['email'], $user['name'], $user['shop_name']], 'new_password');
        return DB::transaction(static function () use ($in, $ctx): array {
            DB::exec('UPDATE users SET password_hash = :h, password_changed_at = :n, must_change_password = 0, row_version = row_version + 1 WHERE id = :id',
                ['h' => password_hash($in['new_password'], PASSWORD_DEFAULT), 'n' => Clock::now(), 'id' => $ctx->userId]);
            // Section 3A.8: revoke all grants except the current one.
            $n = TokenService::revokeUserGrants($ctx->shopId(), (int) $ctx->userId, $ctx->grantId, 'password_changed');
            AuditService::log($ctx, 'user.password_change', 'user', $ctx->userId, null, ['other_grants_revoked' => $n]);
            return ['other_sessions_signed_out' => $n];
        });
    }

    // =========================================================== PIN setup (online + offline verifier)

    public static function setPin(Request $req, AuthContext $ctx, ?int $targetUserId = null): array
    {
        $in = Validator::make($req->json(), ['pin' => 'required|pin']);
        PasswordPolicy::assertPin($in['pin']);
        $userId = $targetUserId ?? $ctx->userIdOrFail();
        $t = $ctx->tenant();
        $user = $t->findOrFail('users', $userId, 'User');
        $salt = random_bytes(16);
        $iter = (int) Config::get('auth.pin_kdf_iterations', 310000);
        $kdf = hash_pbkdf2('sha256', $in['pin'], $salt, $iter, 32, true);
        DB::transaction(static function () use ($t, $userId, $in, $salt, $kdf, $iter, $ctx, $targetUserId): void {
            $t->exec('UPDATE users SET pin_hash = :h, pin_kdf_salt = :s, pin_kdf_hash = :k, pin_kdf_iterations = :i, pin_set_at = :n,
                             pin_failed_count = 0, pin_locked_until = NULL, pin_reset_required = 0, row_version = row_version + 1
                       WHERE shop_id = :shop_id AND id = :id',
                ['h' => password_hash($in['pin'], PASSWORD_DEFAULT), 's' => base64_encode($salt), 'k' => base64_encode($kdf),
                 'i' => $iter, 'n' => Clock::now(), 'id' => $userId]);
            AuditService::log($ctx, $targetUserId !== null ? 'user.pin_reset' : 'user.pin_set', 'user', $userId, null, ['pin_set' => true]);
        });
        return ['pin_set_at' => Clock::iso(Clock::now()), 'user_id' => (int) $user['id']];
    }

    // =========================================================== MFA management (signed in)

    public static function mfaSetup(AuthContext $ctx): array
    {
        $uid = $ctx->userIdOrFail();
        $user = DB::one('SELECT email, phone FROM users WHERE id = :id', ['id' => $uid]);
        $secret = Totp::generateSecret();
        DB::transaction(static function () use ($ctx, $uid, $secret): void {
            $existing = DB::one('SELECT id, confirmed_at FROM mfa_secrets WHERE user_id = :u FOR UPDATE', ['u' => $uid]);
            if ($existing !== null && $existing['confirmed_at'] !== null) {
                throw new ConflictException('Two-step verification is already on. Turn it off first to change the app.', 'MFA_ALREADY_ENABLED');
            }
            if ($existing !== null) {
                DB::exec('UPDATE mfa_secrets SET secret_enc = :s, last_used_step = NULL WHERE id = :id', ['s' => Crypto::encrypt($secret), 'id' => (int) $existing['id']]);
            } else {
                DB::insert('mfa_secrets', ['shop_id' => $ctx->shopId, 'user_id' => $uid, 'secret_enc' => Crypto::encrypt($secret)]);
            }
        });
        return ['secret' => $secret, 'otpauth_uri' => Totp::uri((string) Config::get('auth.totp_issuer'), (string) ($user['email'] ?? $user['phone']), $secret)];
    }

    public static function mfaConfirm(Request $req, AuthContext $ctx): array
    {
        $in = Validator::make($req->json(), ['code' => 'required|string|max:10']);
        $uid = $ctx->userIdOrFail();
        $row = DB::one('SELECT * FROM mfa_secrets WHERE user_id = :u', ['u' => $uid]);
        if ($row === null) {
            throw new UnprocessableException('Start the set-up first.', 'MFA_NOT_STARTED');
        }
        RateLimiter::hit('otp_per_account', 'user:' . $uid);
        $step = Totp::verify(Crypto::decrypt($row['secret_enc']), $in['code']);
        if ($step === null) {
            throw ValidationException::field('code', 'That code is not correct. Check the time on your phone.');
        }
        DB::exec('UPDATE mfa_secrets SET confirmed_at = :n, last_used_step = :s WHERE id = :id', ['n' => Clock::now(), 's' => $step, 'id' => (int) $row['id']]);
        DB::exec('UPDATE users SET mfa_enabled = 1 WHERE id = :id', ['id' => $uid]);
        $codes = self::regenerateBackupCodes('user', $uid, $ctx->shopId);
        AuditService::log($ctx, 'user.mfa_enabled', 'user', $uid, null, ['mfa_enabled' => true]);
        return ['mfa_enabled' => true, 'backup_codes' => $codes];
    }

    public static function mfaDisable(AuthContext $ctx): array
    {
        if ($ctx->isOwner) {
            throw new ForbiddenException('Two-step verification is required for shop owners.', 'MFA_REQUIRED_FOR_ROLE');
        }
        $uid = $ctx->userIdOrFail();
        DB::transaction(static function () use ($uid, $ctx): void {
            DB::exec('DELETE FROM mfa_secrets WHERE user_id = :u', ['u' => $uid]);
            DB::exec('DELETE FROM mfa_backup_codes WHERE user_id = :u', ['u' => $uid]);
            DB::exec('UPDATE users SET mfa_enabled = 0 WHERE id = :id', ['id' => $uid]);
            AuditService::log($ctx, 'user.mfa_disabled', 'user', $uid, ['mfa_enabled' => true], ['mfa_enabled' => false]);
        });
        return ['mfa_enabled' => false];
    }

    // =========================================================== invitation acceptance

    public static function acceptInvite(Request $req): array
    {
        $in = Validator::make($req->json(), [
            'token'    => 'required|string|max:64',
            'name'     => 'nullable|string|min:2|max:120',
            'password' => 'required|string|max:200|raw',
            'pin'      => 'nullable|pin',
        ]);
        RateLimiter::hit('invite_per_shop', 'accept:' . $req->ip);
        $ott = TokenService::findOneTime($in['token'], 'invite');
        if ($ott === null) {
            throw new UnprocessableException('This invitation is invalid or has expired. Ask for a new one.', 'INVITE_INVALID');
        }
        $inv = DB::one('SELECT * FROM invitations WHERE one_time_token_id = :t', ['t' => (int) $ott['id']]);
        if ($inv === null || $inv['active_marker'] === null || $inv['accepted_at'] !== null || $inv['revoked_at'] !== null || Clock::isPast($inv['expires_at'])) {
            throw new UnprocessableException('This invitation is no longer valid.', 'INVITE_INVALID');
        }
        $shop = DB::one('SELECT * FROM shops WHERE id = :id', ['id' => (int) $inv['shop_id']]);
        $name = $in['name'] ?? $inv['name'];
        if ($name === null || $name === '') {
            throw ValidationException::field('name', 'Enter your full name.');
        }
        PasswordPolicy::assertPassword($in['password'], [$inv['email'], $name, $shop['name']]);
        if ($in['pin'] !== null) {
            PasswordPolicy::assertPin($in['pin']);
        }
        $shopId = (int) $shop['id'];
        return DB::transaction(static function () use ($in, $inv, $ott, $shopId, $name): array {
            if (TokenService::consumeOneTime($in['token'], 'invite') === null) {
                throw new UnprocessableException('This invitation was already used.', 'INVITE_INVALID');
            }
            $t = new TenantRepository($shopId);
            $staffNo = SequenceService::nextStaffNo($shopId);
            $pinData = [];
            if ($in['pin'] !== null) {
                $salt = random_bytes(16);
                $iter = (int) Config::get('auth.pin_kdf_iterations', 310000);
                $pinData = [
                    'pin_hash' => password_hash($in['pin'], PASSWORD_DEFAULT), 'pin_kdf_salt' => base64_encode($salt),
                    'pin_kdf_hash' => base64_encode(hash_pbkdf2('sha256', $in['pin'], $salt, $iter, 32, true)),
                    'pin_kdf_iterations' => $iter, 'pin_set_at' => Clock::now(),
                ];
            }
            try {
                $userId = $t->insert('users', [
                    'staff_no' => $staffNo, 'name' => $name, 'email' => $inv['email'], 'phone' => $inv['phone'],
                    'password_hash' => password_hash($in['password'], PASSWORD_DEFAULT), 'role_id' => (int) $inv['role_id'],
                    'status' => 'active', 'password_changed_at' => Clock::now(),
                ] + $pinData);
            } catch (PDOException $e) {
                if (DB::isDuplicateKey($e)) {
                    throw new ConflictException('A staff member with this e-mail or phone already exists in this shop.', 'USER_EXISTS');
                }
                throw $e;
            }
            $locIds = Json::tryDecode($inv['location_ids'], []) ?: [];
            $first = true;
            foreach ($locIds as $lid) {
                if ($t->find('locations', (int) $lid) !== null) {
                    $t->insert('user_locations', ['user_id' => $userId, 'location_id' => (int) $lid, 'is_primary' => $first ? 1 : 0], true);
                    $first = false;
                }
            }
            $t->exec('UPDATE invitations SET accepted_at = :n, accepted_user_id = :u, active_marker = NULL WHERE shop_id = :shop_id AND id = :id',
                ['n' => Clock::now(), 'u' => $userId, 'id' => (int) $inv['id']]);
            AuditService::logAs('user', $userId, $shopId, 'user.invite_accepted', 'user', $userId, null,
                ['staff_no' => $staffNo, 'role_id' => (int) $inv['role_id'], 'invited_by' => (int) $inv['invited_by']]);
            NotificationService::toUsers($shopId, [(int) $inv['invited_by']], 'user.joined', $name . ' accepted your invitation',
                'Staff number ' . $staffNo, 'user', $userId, '/users/' . $userId, 'invite_accepted:' . $inv['id']);
            $shop = DB::one('SELECT slug, name FROM shops WHERE id = :id', ['id' => $shopId]);
            return ['user_id' => $userId, 'staff_no' => $staffNo, 'shop' => ['slug' => $shop['slug'], 'name' => $shop['name']],
                    'login_identifier' => $inv['email'] ?? $inv['phone']];
        });
    }

    // =========================================================== helpers

    /** @return string[] permission keys (owners get every permission) */
    public static function loadPermissions(int $roleId, bool $isOwner): array
    {
        if ($isOwner) {
            return DB::column('SELECT perm_key FROM permissions ORDER BY perm_key');
        }
        return DB::column('SELECT p.perm_key FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = :r ORDER BY p.perm_key', ['r' => $roleId]);
    }

    private static function normaliseIdentifier(string $raw): string
    {
        $raw = trim($raw);
        if (str_contains($raw, '@')) {
            return strtolower($raw);
        }
        return Phone::normalize($raw) ?? strtolower($raw);
    }
}
