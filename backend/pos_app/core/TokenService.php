<?php
/**
 * Opaque bearer tokens (Section 3A) — issue / parse / validate / rotate / revoke.
 *
 *   token = {prefix}_{selector:12}{verifier:32}{checksum:6}   (base62, random_bytes only)
 *   checksum = base62(CRC32(prefix + selector + verifier)), 6 chars → junk is rejected before any DB query
 *   DB keeps selector (UNIQUE, plain) + sha256(verifier); compared with hash_equals()
 *
 * The full token is never stored or logged; logs show "prefix_selector…" only.
 */

declare(strict_types=1);

final class TokenService
{
    public const PREFIXES = ['pos_at', 'pos_rt', 'pos_dv', 'pos_ak', 'pos_sa', 'pos_ot'];
    private const PATTERN = '/^(pos_(?:at|rt|dv|ak|sa|ot))_([0-9A-Za-z]{12})([0-9A-Za-z]{32})([0-9A-Za-z]{6})$/';

    // ----------------------------------------------------------------- format

    /** @return array{token:string, selector:string, verifier_hash:string, prefix:string} */
    public static function generate(string $prefix): array
    {
        if (!in_array($prefix, self::PREFIXES, true)) {
            throw new LogicException('Unknown token prefix');
        }
        $selector = Base62::random(12);
        $verifier = Base62::random(32);
        $checksum = Base62::encodeInt(crc32($prefix . $selector . $verifier), 6);
        return [
            'token'         => $prefix . '_' . $selector . $verifier . $checksum,
            'selector'      => $selector,
            'verifier_hash' => hash('sha256', $verifier),
            'prefix'        => $prefix,
        ];
    }

    /** Format + checksum check only (no DB). @return array{prefix:string, selector:string, verifier:string}|null */
    public static function parse(?string $token): ?array
    {
        if ($token === null || strlen($token) !== 57 || !preg_match(self::PATTERN, $token, $m)) {
            return null;
        }
        $expected = Base62::encodeInt(crc32($m[1] . $m[2] . $m[3]), 6);
        if (!hash_equals($expected, $m[4])) {
            return null;
        }
        return ['prefix' => $m[1], 'selector' => $m[2], 'verifier' => $m[3]];
    }

    public static function verifierMatches(array $parsed, string $storedHash): bool
    {
        return hash_equals($storedHash, hash('sha256', $parsed['verifier']));
    }

    public static function mask(?string $token): string
    {
        $p = $token === null ? null : self::parse($token);
        return $p === null ? '[invalid-token]' : $p['prefix'] . '_' . $p['selector'] . '…';
    }

    // ----------------------------------------------------------------- grants

    /**
     * Create a grant (one sign-in on one device).
     * $g: shop_id, user_id|platform_admin_id, device_id, device_key_id, client_type, scopes[], auth_level,
     *     location_id, impersonated_by, ip, user_agent, absolute_seconds
     */
    public static function createGrant(array $g): array
    {
        $row = [
            'shop_id'             => $g['shop_id'] ?? null,
            'user_id'             => $g['user_id'] ?? null,
            'platform_admin_id'   => $g['platform_admin_id'] ?? null,
            'device_id'           => $g['device_id'] ?? null,
            'device_key_id'       => $g['device_key_id'] ?? null,
            'client_type'         => $g['client_type'],
            'scopes'              => implode(',', $g['scopes']),
            'auth_level'          => $g['auth_level'],
            'location_id'         => $g['location_id'] ?? null,
            'elevated_until'      => $g['elevated_until'] ?? null,
            'impersonated_by'     => $g['impersonated_by'] ?? null,
            'ip'                  => $g['ip'] ?? null,
            'user_agent'          => isset($g['user_agent']) ? mb_substr((string) $g['user_agent'], 0, 255) : null,
            'created_at'          => Clock::now(),
            'last_used_at'        => Clock::now(),
            'absolute_expires_at' => Clock::plus((int) $g['absolute_seconds']),
        ];
        $row['id'] = DB::insert('auth_grants', $row);
        return $row;
    }

    public static function absoluteSecondsFor(string $clientType, bool $impersonation = false): int
    {
        if ($impersonation) {
            return 60 * (int) Config::get('auth.impersonation_minutes', 30);
        }
        return match ($clientType) {
            'pos'        => 86400 * (int) Config::get('auth.pos_refresh_absolute_days', 90),
            'superadmin' => 3600 * (int) Config::get('auth.superadmin_absolute_hours', 8),
            default      => 86400 * (int) Config::get('auth.refresh_absolute_days', 30),
        };
    }

    private static function slidingSecondsFor(string $clientType): int
    {
        return match ($clientType) {
            'pos'        => 86400 * (int) Config::get('auth.pos_refresh_sliding_days', 30),
            'superadmin' => 3600 * (int) Config::get('auth.superadmin_absolute_hours', 8),
            default      => 86400 * (int) Config::get('auth.refresh_sliding_days', 14),
        };
    }

    // ----------------------------------------------------------------- issue

    public static function issueAccess(array $grant): array
    {
        $prefix = $grant['client_type'] === 'superadmin' ? 'pos_sa' : 'pos_at';
        $ttl = $grant['client_type'] === 'superadmin'
            ? (int) Config::get('auth.superadmin_access_ttl', 600)
            : (int) Config::get('auth.access_ttl_seconds', 600);
        $absTs = Clock::toTs($grant['absolute_expires_at']) ?? (Clock::ts() + $ttl);
        $expTs = min(Clock::ts() + $ttl, $absTs);
        $t = self::generate($prefix);
        DB::insert('auth_tokens', [
            'shop_id'       => $grant['shop_id'] ?? null,
            'grant_id'      => (int) $grant['id'],
            'device_id'     => $grant['device_id'] ?? null,
            'type'          => 'access',
            'prefix'        => $prefix,
            'selector'      => $t['selector'],
            'verifier_hash' => $t['verifier_hash'],
            'device_key_id' => $grant['device_key_id'] ?? null,
            'expires_at'    => gmdate('Y-m-d H:i:s', $expTs),
            'absolute_expires_at' => $grant['absolute_expires_at'],
        ]);
        return ['token' => $t['token'], 'expires_at' => gmdate('Y-m-d H:i:s', $expTs), 'expires_in' => $expTs - Clock::ts()];
    }

    public static function issueRefresh(array $grant, string $familyId): array
    {
        $absTs = (int) Clock::toTs($grant['absolute_expires_at']);
        $expTs = min(Clock::ts() + self::slidingSecondsFor($grant['client_type']), $absTs);
        $t = self::generate('pos_rt');
        $id = DB::insert('auth_tokens', [
            'shop_id'       => $grant['shop_id'] ?? null,
            'grant_id'      => (int) $grant['id'],
            'device_id'     => $grant['device_id'] ?? null,
            'type'          => 'refresh',
            'prefix'        => 'pos_rt',
            'family_id'     => $familyId,
            'selector'      => $t['selector'],
            'verifier_hash' => $t['verifier_hash'],
            'device_key_id' => $grant['device_key_id'] ?? null,
            'expires_at'    => gmdate('Y-m-d H:i:s', $expTs),
            'absolute_expires_at' => $grant['absolute_expires_at'],
        ]);
        return ['id' => $id, 'token' => $t['token'], 'expires_at' => gmdate('Y-m-d H:i:s', $expTs)];
    }

    /** New access + refresh pair for a grant (refresh in a new or existing family). */
    public static function issuePair(array $grant, ?string $familyId = null): array
    {
        $access = self::issueAccess($grant);
        $refresh = self::issueRefresh($grant, $familyId ?? Uuid::v4());
        return [
            'token_type'         => 'Bearer',
            'access_token'       => $access['token'],
            'access_expires_at'  => Clock::iso($access['expires_at']),
            'expires_in'         => $access['expires_in'],
            'refresh_token'      => $refresh['token'],
            'refresh_expires_at' => Clock::iso($refresh['expires_at']),
            'grant_id'           => (int) $grant['id'],
            '_refresh_id'        => $refresh['id'],
        ];
    }

    public static function issueDeviceCredential(int $shopId, int $deviceId, int $deviceKeyId): string
    {
        $t = self::generate('pos_dv');
        DB::insert('auth_tokens', [
            'shop_id'       => $shopId,
            'grant_id'      => null,
            'device_id'     => $deviceId,
            'type'          => 'device',
            'prefix'        => 'pos_dv',
            'selector'      => $t['selector'],
            'verifier_hash' => $t['verifier_hash'],
            'device_key_id' => $deviceKeyId,
            'expires_at'    => null,
        ]);
        return $t['token'];
    }

    // ----------------------------------------------------------------- one-time (pos_ot)

    /**
     * $fields: shop_id, user_id, platform_admin_id, payload(array), action_hash, device_id,
     *          issued_by_user_id, approver_user_id
     * @return array{token:string, id:int, expires_at:string}
     */
    public static function issueOneTime(string $purpose, int $ttlSeconds, array $fields = []): array
    {
        $t = self::generate('pos_ot');
        $expires = Clock::plus($ttlSeconds);
        $id = DB::insert('one_time_tokens', [
            'shop_id'           => $fields['shop_id'] ?? null,
            'user_id'           => $fields['user_id'] ?? null,
            'platform_admin_id' => $fields['platform_admin_id'] ?? null,
            'purpose'           => $purpose,
            'selector'          => $t['selector'],
            'verifier_hash'     => $t['verifier_hash'],
            'payload'           => isset($fields['payload']) ? Json::encode($fields['payload']) : null,
            'action_hash'       => $fields['action_hash'] ?? null,
            'device_id'         => $fields['device_id'] ?? null,
            'issued_by_user_id' => $fields['issued_by_user_id'] ?? null,
            'approver_user_id'  => $fields['approver_user_id'] ?? null,
            'expires_at'        => $expires,
        ]);
        return ['token' => $t['token'], 'id' => $id, 'expires_at' => $expires];
    }

    /** Valid (unconsumed, unexpired, right purpose) one-time token row, or null. */
    public static function findOneTime(?string $token, string $purpose): ?array
    {
        $p = self::parse($token);
        if ($p === null || $p['prefix'] !== 'pos_ot') {
            return null;
        }
        $row = DB::one('SELECT * FROM one_time_tokens WHERE selector = :s AND purpose = :p', ['s' => $p['selector'], 'p' => $purpose]);
        if ($row === null || !self::verifierMatches($p, $row['verifier_hash'])) {
            return null;
        }
        if ($row['consumed_at'] !== null || Clock::isPast($row['expires_at'])) {
            return null;
        }
        $row['payload'] = Json::tryDecode($row['payload'], []);
        return $row;
    }

    /**
     * Single-use consumption with a guarded UPDATE (… WHERE consumed_at IS NULL).
     * Returns the row (payload decoded) or null if invalid / already used / expired.
     */
    public static function consumeOneTime(?string $token, string $purpose, ?int $grantId = null): ?array
    {
        $row = self::findOneTime($token, $purpose);
        if ($row === null) {
            return null;
        }
        $n = DB::exec('UPDATE one_time_tokens SET consumed_at = :now, consumed_by_grant_id = :g
                       WHERE id = :id AND consumed_at IS NULL AND expires_at > :now2',
            ['now' => Clock::now(), 'g' => $grantId, 'id' => (int) $row['id'], 'now2' => Clock::now()]);
        return $n === 1 ? $row : null;
    }

    // ----------------------------------------------------------------- revoke

    public static function revokeGrant(int $grantId, string $reason): int
    {
        $selectors = self::cacheSelectors('grant_id = :g', ['g' => $grantId]);
        $n = DB::exec('UPDATE auth_grants SET revoked_at = :now, revoke_reason = :r WHERE id = :g AND revoked_at IS NULL',
            ['now' => Clock::now(), 'r' => mb_substr($reason, 0, 64), 'g' => $grantId]);
        DB::exec('UPDATE auth_tokens SET revoked_at = :now WHERE grant_id = :g AND revoked_at IS NULL', ['now' => Clock::now(), 'g' => $grantId]);
        self::forgetCache($selectors);
        return $n;
    }

    public static function revokeUserGrants(int $shopId, int $userId, ?int $exceptGrantId, string $reason, ?string $clientType = null): int
    {
        $params = ['s' => $shopId, 'u' => $userId, 'x' => $exceptGrantId ?? 0];
        $extra = '';
        if ($clientType !== null) {
            $extra = ' AND client_type = :ct';
            $params['ct'] = $clientType;
        }
        $ids = DB::column("SELECT id FROM auth_grants WHERE shop_id = :s AND user_id = :u AND revoked_at IS NULL AND id <> :x$extra", $params);
        foreach ($ids as $id) {
            self::revokeGrant((int) $id, $reason);
        }
        return count($ids);
    }

    public static function revokeShopGrants(int $shopId, ?int $exceptGrantId, string $reason): int
    {
        $ids = DB::column('SELECT id FROM auth_grants WHERE shop_id = :s AND revoked_at IS NULL AND id <> :x', ['s' => $shopId, 'x' => $exceptGrantId ?? 0]);
        foreach ($ids as $id) {
            self::revokeGrant((int) $id, $reason);
        }
        return count($ids);
    }

    public static function revokeDevice(int $deviceId, string $reason): int
    {
        $ids = DB::column('SELECT id FROM auth_grants WHERE device_id = :d AND revoked_at IS NULL', ['d' => $deviceId]);
        foreach ($ids as $id) {
            self::revokeGrant((int) $id, $reason);
        }
        $selectors = self::cacheSelectors("device_id = :d AND type = 'device'", ['d' => $deviceId]);
        DB::exec("UPDATE auth_tokens SET revoked_at = :now WHERE device_id = :d AND type = 'device' AND revoked_at IS NULL", ['now' => Clock::now(), 'd' => $deviceId]);
        self::forgetCache($selectors);
        return count($ids);
    }

    /** Refresh-token reuse: revoke the whole family and its grant. */
    public static function revokeFamily(string $familyId, int $grantId, string $reason): void
    {
        DB::exec('UPDATE auth_tokens SET revoked_at = :now, grace_payload = NULL WHERE family_id = :f AND revoked_at IS NULL', ['now' => Clock::now(), 'f' => $familyId]);
        self::revokeGrant($grantId, $reason);
    }

    // ----------------------------------------------------------------- optional APCu cache (off by default)

    public static function cacheEnabled(): bool
    {
        return (bool) Config::get('auth.apcu_cache', false) && function_exists('apcu_fetch') && (bool) ini_get('apc.enabled');
    }

    private static function cacheSelectors(string $where, array $params): array
    {
        if (!self::cacheEnabled()) {
            return [];
        }
        return DB::column("SELECT selector FROM auth_tokens WHERE $where", $params);
    }

    private static function forgetCache(array $selectors): void
    {
        if (!$selectors) {
            return;
        }
        DB::afterCommit(static function () use ($selectors): void {
            foreach ($selectors as $s) {
                apcu_delete('pos_tok_' . $s);
            }
        });
    }
}
