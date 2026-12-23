<?php
/**
 * Devices and their bound public keys (Section 3A.4, 3A.6, 11B-3).
 *
 * Every client is a device: browsers are created silently at sign-in; POS tills are
 * REGISTERED by an owner/manager and receive a pos_dv device credential that allows
 * PIN-only cashier sign-in. A device's key is a WebCrypto ECDSA P-256 key that cannot
 * be exported; its SPKI lives in device_keys (thumbprint UNIQUE).
 */

declare(strict_types=1);

final class DeviceService
{
    public const INPUT_RULES = [
        'uuid'        => 'required|uuid',
        'public_key'  => 'required|string|max:400',
        'type'        => 'nullable|string|in:browser,mobile,pos_till',
        'name'        => 'nullable|string|max:80',
        'platform'    => 'nullable|string|max:64',
        'app_version' => 'nullable|string|max:32',
    ];

    /**
     * Find or create the device + key used for a sign-in.
     * @return array{device: array, key: array, new_key: bool, new_device: bool}
     */
    public static function resolveForSignIn(?int $shopId, array $input, Request $req): array
    {
        $in = Validator::make($input, self::INPUT_RULES, 'device.');
        $pk = DeviceProof::validatePublicKey($in['public_key']);
        if ($pk === null) {
            throw ValidationException::field('device.public_key', 'Device key must be an ECDSA P-256 public key (SPKI, base64).');
        }
        return DB::transaction(static function () use ($shopId, $in, $pk, $req): array {
            $device = DB::one('SELECT * FROM devices WHERE device_uuid = :u FOR UPDATE', ['u' => $in['uuid']]);
            $newDevice = false;
            if ($device === null) {
                $id = DB::insert('devices', [
                    'shop_id'     => $shopId,
                    'device_uuid' => $in['uuid'],
                    'type'        => ($in['type'] ?? 'browser') === 'mobile' ? 'mobile' : 'browser',
                    'name'        => $in['name'] ?? null,
                    'status'      => 'active',
                    'user_agent'  => $req->userAgent(),
                    'platform'    => $in['platform'] ?? null,
                    'app_version' => $in['app_version'] ?? null,
                    'last_ip'     => $req->ip,
                ]);
                $device = DB::one('SELECT * FROM devices WHERE id = :id', ['id' => $id]);
                $newDevice = true;
            } else {
                $sameOwner = ($device['shop_id'] === null && $shopId === null) || ((int) $device['shop_id'] === (int) $shopId && $shopId !== null);
                if (!$sameOwner) {
                    throw new ConflictException('This device identity belongs to another account. The app will create a new one — please retry.', 'DEVICE_BELONGS_TO_OTHER_ACCOUNT');
                }
                if ($device['status'] === 'revoked') {
                    throw new ForbiddenException('This device has been revoked by your administrator.', 'DEVICE_REVOKED');
                }
                DB::exec('UPDATE devices SET user_agent = :ua, last_ip = :ip, app_version = COALESCE(:v, app_version) WHERE id = :id',
                    ['ua' => $req->userAgent(), 'ip' => $req->ip, 'v' => $in['app_version'] ?? null, 'id' => (int) $device['id']]);
            }

            $key = DB::one('SELECT * FROM device_keys WHERE key_thumbprint = :t', ['t' => $pk['thumbprint']]);
            $newKey = false;
            if ($key !== null) {
                if ((int) $key['device_id'] !== (int) $device['id']) {
                    throw new ConflictException('This device key is registered to a different device.', 'DEVICE_KEY_MISMATCH');
                }
                if ($key['revoked_at'] !== null) {
                    throw new ForbiddenException('This device key has been revoked.', 'DEVICE_KEY_REVOKED');
                }
            } else {
                $kid = DB::insert('device_keys', [
                    'shop_id'         => $shopId,
                    'device_id'       => (int) $device['id'],
                    'public_key_spki' => $pk['spki'],
                    'key_thumbprint'  => $pk['thumbprint'],
                    'alg'             => 'ES256',
                ]);
                $key = DB::one('SELECT * FROM device_keys WHERE id = :id', ['id' => $kid]);
                $newKey = true;
            }
            return ['device' => $device, 'key' => $key, 'new_key' => $newKey, 'new_device' => $newDevice];
        });
    }

    /**
     * Register the current device as a POS till (or pair it with a pre-created
     * pending_pairing device row, e.g. the seeded "Accra Till 1").
     * Returns the device row and a NEW pos_dv credential (shown once).
     */
    public static function registerTill(AuthContext $ctx, array $data): array
    {
        if ($ctx->deviceId === null || $ctx->deviceKeyId === null) {
            throw new UnprocessableException('Register the till from the till itself (signed in on that device).', 'DEVICE_REQUIRED');
        }
        $t = $ctx->tenant();
        $loc = $t->findOrFail('locations', (int) $data['location_id'], 'Branch');
        if ($loc['type'] !== 'branch' || !(int) $loc['is_active']) {
            throw ValidationException::field('location_id', 'A till must belong to an active branch.');
        }
        return DB::transaction(static function () use ($ctx, $t, $data, $loc): array {
            $current = $t->one('SELECT * FROM devices WHERE shop_id = :shop_id AND id = :id FOR UPDATE', ['id' => $ctx->deviceId]);
            if ($current === null) {
                throw new NotFoundException('Device not found');
            }
            $targetId = (int) $current['id'];
            if (!empty($data['pair_device_id']) && (int) $data['pair_device_id'] !== $targetId) {
                $pending = $t->one("SELECT * FROM devices WHERE shop_id = :shop_id AND id = :id AND status = 'pending_pairing' FOR UPDATE", ['id' => (int) $data['pair_device_id']]);
                if ($pending === null) {
                    throw new ConflictException('That till is not waiting to be paired.', 'NOT_PENDING_PAIRING');
                }
                // Move the signed-in browser's key onto the pending till row; retire the browser row.
                DB::exec('UPDATE device_keys SET device_id = :to WHERE id = :k', ['to' => (int) $pending['id'], 'k' => $ctx->deviceKeyId]);
                DB::exec('UPDATE auth_grants SET device_id = :to WHERE device_id = :from AND revoked_at IS NULL', ['to' => (int) $pending['id'], 'from' => $targetId]);
                DB::exec('UPDATE auth_tokens SET device_id = :to WHERE device_id = :from', ['to' => (int) $pending['id'], 'from' => $targetId]);
                $t->exec("UPDATE devices SET status = 'revoked', revoked_at = :now, revoke_reason = 'merged_into_till' WHERE shop_id = :shop_id AND id = :id",
                    ['now' => Clock::now(), 'id' => $targetId]);
                // The browser keeps presenting its device_uuid at sign-in: hand that identity to the till row
                // and give the retired row a fresh random one, so later password sign-ins on this computer
                // resolve to the till instead of the revoked row.
                $t->exec('UPDATE devices SET device_uuid = :nu WHERE shop_id = :shop_id AND id = :id', ['nu' => Uuid::v4(), 'id' => $targetId]);
                $t->exec('UPDATE devices SET device_uuid = :u WHERE shop_id = :shop_id AND id = :id', ['u' => $current['device_uuid'], 'id' => (int) $pending['id']]);
                $targetId = (int) $pending['id'];
            }
            $t->exec("UPDATE devices SET type = 'pos_till', status = 'active', name = :n, location_id = :l, registered_by_user_id = :u,
                             registered_at = :now, offline_max_hours = :oh, row_version = row_version + 1
                       WHERE shop_id = :shop_id AND id = :id",
                ['n' => $data['name'], 'l' => (int) $loc['id'], 'u' => $ctx->userId, 'now' => Clock::now(),
                 'oh' => $data['offline_max_hours'] ?? null, 'id' => $targetId]);
            // Any older till credential for this device stops working.
            DB::exec("UPDATE auth_tokens SET revoked_at = :now WHERE device_id = :d AND type = 'device' AND revoked_at IS NULL", ['now' => Clock::now(), 'd' => $targetId]);
            $credential = TokenService::issueDeviceCredential($ctx->shopId(), $targetId, (int) $ctx->deviceKeyId);
            $device = $t->one('SELECT * FROM devices WHERE shop_id = :shop_id AND id = :id', ['id' => $targetId]);
            AuditService::log($ctx, 'device.register', 'device', $targetId, null,
                ['name' => $device['name'], 'location_id' => (int) $loc['id'], 'device_uuid' => $device['device_uuid']]);
            return ['device' => self::present($device), 'device_credential' => $credential];
        });
    }

    public static function revoke(AuthContext $ctx, int $deviceId, string $reason): array
    {
        $t = $ctx->tenant();
        return DB::transaction(static function () use ($ctx, $t, $deviceId, $reason): array {
            $d = $t->one('SELECT * FROM devices WHERE shop_id = :shop_id AND id = :id FOR UPDATE', ['id' => $deviceId]);
            if ($d === null) {
                throw new NotFoundException('Device not found');
            }
            if ($d['status'] === 'revoked') {
                return self::present($d);
            }
            $t->exec("UPDATE devices SET status = 'revoked', revoked_at = :now, revoked_by = :u, revoke_reason = :r, row_version = row_version + 1
                       WHERE shop_id = :shop_id AND id = :id", ['now' => Clock::now(), 'u' => $ctx->userId, 'r' => $reason, 'id' => $deviceId]);
            DB::exec('UPDATE device_keys SET revoked_at = :now WHERE device_id = :d AND revoked_at IS NULL', ['now' => Clock::now(), 'd' => $deviceId]);
            $n = TokenService::revokeDevice($deviceId, 'device_revoked');
            AuditService::log($ctx, 'device.revoke', 'device', $deviceId, ['status' => $d['status']], ['status' => 'revoked', 'grants_revoked' => $n], $reason);
            return self::present($t->one('SELECT * FROM devices WHERE shop_id = :shop_id AND id = :id', ['id' => $deviceId]));
        });
    }

    /** Effective offline limit in hours (device override → shop setting). */
    public static function offlineMaxHours(array $device): int
    {
        if ($device['offline_max_hours'] !== null) {
            return (int) $device['offline_max_hours'];
        }
        return $device['shop_id'] !== null ? Settings::int((int) $device['shop_id'], 'offline_max_hours') : 72;
    }

    public static function present(array $d): array
    {
        $online = $d['last_heartbeat_at'] !== null && Clock::toTs($d['last_heartbeat_at']) > Clock::ts() - 180;
        return [
            'id'                => (int) $d['id'],
            'device_uuid'       => $d['device_uuid'],
            'type'              => $d['type'],
            'name'              => $d['name'],
            'status'            => $d['status'],
            'location_id'       => $d['location_id'] !== null ? (int) $d['location_id'] : null,
            'platform'          => $d['platform'],
            'app_version'       => $d['app_version'],
            'offline_max_hours' => $d['offline_max_hours'] !== null ? (int) $d['offline_max_hours'] : null,
            'registered_at'     => Clock::iso($d['registered_at']),
            'last_heartbeat_at' => Clock::iso($d['last_heartbeat_at']),
            'last_sync_at'      => Clock::iso($d['last_sync_at']),
            'queue_pending'     => (int) $d['queue_pending'],
            'online'            => $online,
            'revoked_at'        => Clock::iso($d['revoked_at']),
            'revoke_reason'     => $d['revoke_reason'],
            'row_version'       => (int) $d['row_version'],
            'created_at'        => Clock::iso($d['created_at']),
        ];
    }
}
