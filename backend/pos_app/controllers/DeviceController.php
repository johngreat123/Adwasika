<?php
/**
 * Devices and POS tills (Section 3A.4, 3A.6, 3A.7, 11B-3).
 *  - back office: list, register (from the till itself), rename/move, revoke
 *  - till credential (pos_dv): current, heartbeat, offline PIN verifiers, verifier wipe report
 */

declare(strict_types=1);

final class DeviceController extends Controller
{
    public function index(Request $req): Response
    {
        $t = $this->tenant($req);
        $where = 'd.shop_id = :shop_id';
        $params = [];
        $type = $req->query('type');
        if (in_array($type, ['pos_till', 'browser', 'mobile'], true)) {
            $where .= ' AND d.type = :type';
            $params['type'] = $type;
        }
        $status = $req->query('status');
        if (in_array($status, ['pending_pairing', 'active', 'revoked'], true)) {
            $where .= ' AND d.status = :status';
            $params['status'] = $status;
        }
        $loc = $req->queryInt('location_id');
        if ($loc !== null) {
            $where .= ' AND d.location_id = :loc';
            $params['loc'] = $loc;
        }
        $rows = $t->all("SELECT d.*, l.name AS location_name, u.name AS registered_by_name,
                                (SELECT COUNT(*) FROM auth_grants g WHERE g.device_id = d.id AND g.revoked_at IS NULL AND g.absolute_expires_at > :now) AS active_grants
                           FROM devices d
                      LEFT JOIN locations l ON l.id = d.location_id
                      LEFT JOIN users u ON u.id = d.registered_by_user_id
                          WHERE $where
                       ORDER BY d.type = 'pos_till' DESC, d.status = 'active' DESC, d.name, d.id DESC
                          LIMIT 500", $params + ['now' => Clock::now()]);
        $out = [];
        foreach ($rows as $r) {
            $out[] = DeviceService::present($r) + [
                'location_name'      => $r['location_name'],
                'registered_by_name' => $r['registered_by_name'],
                'active_grants'      => (int) $r['active_grants'],
                'last_ip'            => $r['last_ip'],
                'user_agent'         => $r['user_agent'],
                'is_current'         => (int) $r['id'] === $this->ctx($req)->deviceId,
            ];
        }
        return $this->ok($out);
    }

    /** POST /devices/register — called FROM the till, signed in as owner/manager (step-up). */
    public function register(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $in = Validator::make($req->json(), [
            'name'              => 'required|string|min:2|max:80',
            'location_id'       => 'required|id',
            'pair_device_id'    => 'nullable|id',
            'offline_max_hours' => 'nullable|integer|min:1|max:168',
        ]);
        $r = DeviceService::registerTill($ctx, $in);
        return $this->created($req, $r, 'device', (int) $r['device']['id'], 'Till registered. Cashiers can now sign in with their PIN.');
    }

    public function update(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $id = $req->paramInt('id');
        $in = Validator::make($req->json(), [
            'name'              => 'sometimes|string|min:2|max:80',
            'location_id'       => 'sometimes|id',
            'offline_max_hours' => 'sometimes|nullable|integer|min:1|max:168',
        ]);
        return DB::transaction(function () use ($ctx, $t, $id, $in, $req): Response {
            $d = $t->one('SELECT * FROM devices WHERE shop_id = :shop_id AND id = :id FOR UPDATE', ['id' => $id]);
            if ($d === null) {
                throw new NotFoundException('Device not found');
            }
            if ($d['status'] === 'revoked') {
                throw new ConflictException('This device was revoked.', 'DEVICE_REVOKED');
            }
            $set = [];
            if (array_key_exists('name', $in)) {
                $set['name'] = $in['name'];
            }
            if (array_key_exists('offline_max_hours', $in)) {
                $set['offline_max_hours'] = $in['offline_max_hours'];
            }
            $moved = false;
            if (array_key_exists('location_id', $in) && (int) $in['location_id'] !== (int) $d['location_id']) {
                if ($d['type'] !== 'pos_till') {
                    throw ValidationException::field('location_id', 'Only tills belong to a branch.');
                }
                $loc = $t->findOrFail('locations', (int) $in['location_id'], 'Branch');
                if ($loc['type'] !== 'branch' || !(int) $loc['is_active']) {
                    throw ValidationException::field('location_id', 'A till must belong to an active branch.');
                }
                $ctx->requireLocation((int) $d['location_id']);
                $set['location_id'] = (int) $loc['id'];
                $moved = true;
            }
            if ($set === []) {
                return $this->ok(DeviceService::present($d), 'No changes');
            }
            $t->updateVersioned('devices', $id, $set, $req->ifMatchVersion());
            if ($moved) {
                // Cashier sign-ins on the till were pinned to the old branch.
                $n = 0;
                foreach (DB::column('SELECT id FROM auth_grants WHERE device_id = :d AND client_type = \'pos\' AND revoked_at IS NULL', ['d' => $id]) as $gid) {
                    $n += TokenService::revokeGrant((int) $gid, 'till_moved');
                }
                DB::exec('UPDATE pin_verifiers_issued SET wiped_at = COALESCE(wiped_at, :n) WHERE device_id = :d', ['n' => Clock::now(), 'd' => $id]);
            }
            $old = array_intersect_key($d, $set);
            AuditService::log($ctx, 'device.update', 'device', $id, $old, $set);
            $this->resource($req, 'device', $id);
            return $this->ok(DeviceService::present($t->find('devices', $id)), 'Device updated');
        });
    }

    public function revoke(Request $req): Response
    {
        $in = Validator::make($req->json(), ['reason' => 'required|string|min:3|max:255']);
        $id = $req->paramInt('id');
        $d = DeviceService::revoke($this->ctx($req), $id, $in['reason']);
        $this->resource($req, 'device', $id);
        return $this->ok($d, 'Device revoked. It is signed out everywhere.');
    }

    // ------------------------------------------------------------------ till credential endpoints

    /** GET /devices/current — the till checks its own registration (branch, name, limits). */
    public function current(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $d = DB::one('SELECT d.*, l.name AS location_name, l.code AS location_code, s.name AS shop_name, s.slug, s.logo_path, s.brand_color, s.catalog_version
                        FROM devices d LEFT JOIN locations l ON l.id = d.location_id JOIN shops s ON s.id = d.shop_id
                       WHERE d.id = :id', ['id' => $ctx->deviceId]);
        return $this->ok(DeviceService::present($d) + [
            'location'          => ['id' => (int) $d['location_id'], 'name' => $d['location_name'], 'code' => $d['location_code']],
            'shop'              => ['name' => $d['shop_name'], 'slug' => $d['slug'], 'logo_url' => $d['logo_path'], 'brand_color' => $d['brand_color'],
                                    'catalog_version' => (int) $d['catalog_version']],
            'effective_offline_max_hours' => DeviceService::offlineMaxHours($d),
            'auto_lock_minutes' => Settings::int((int) $d['shop_id'], 'auto_lock_minutes'),
            'server_time'       => Clock::iso(Clock::now()),
        ]);
    }

    /** POST /devices/heartbeat — every 60 s from an open till (online/offline status, queue size). */
    public function heartbeat(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $in = Validator::make($req->json(), [
            'app_version'   => 'nullable|string|max:32',
            'queue_pending' => 'nullable|integer|min:0|max:100000',
            'last_sync_at'  => 'nullable|datetime',
            'shift_open'    => 'nullable|boolean',
        ]);
        $now = Clock::now();
        $t = $ctx->tenant();
        $t->insert('device_heartbeats', [
            'device_id'     => $ctx->deviceId,
            'received_at'   => $now,
            'ip'            => $req->ip,
            'app_version'   => $in['app_version'],
            'queue_pending' => (int) ($in['queue_pending'] ?? 0),
            'last_sync_at'  => $in['last_sync_at'],
            'shift_open'    => $in['shift_open'] ? 1 : 0,
        ]);
        $t->exec('UPDATE devices SET last_heartbeat_at = :n, last_ip = :ip, queue_pending = :q,
                         app_version = COALESCE(:v, app_version), last_sync_at = COALESCE(:ls, last_sync_at)
                   WHERE shop_id = :shop_id AND id = :id',
            ['n' => $now, 'ip' => $req->ip, 'q' => (int) ($in['queue_pending'] ?? 0), 'v' => $in['app_version'], 'ls' => $in['last_sync_at'], 'id' => $ctx->deviceId]);
        $shop = DB::one('SELECT catalog_version FROM shops WHERE id = :id', ['id' => $ctx->shopId]);
        $d = DB::one('SELECT * FROM devices WHERE id = :id', ['id' => $ctx->deviceId]);
        $pinGen = $t->value('SELECT MAX(pin_set_at) FROM users WHERE shop_id = :shop_id AND deleted_at IS NULL');
        return $this->ok([
            'server_time'          => Clock::iso($now),
            'catalog_version'      => (int) $shop['catalog_version'],
            'offline_max_hours'    => DeviceService::offlineMaxHours($d),
            'pin_verifier_version' => $pinGen ? Clock::iso((string) $pinGen) : null,
            'subscription_state'   => SubscriptionState::effective($ctx->subscription === [] ? null : $ctx->subscription),
        ]);
    }

    /**
     * GET /devices/pin-verifiers — PBKDF2 PIN verifiers for this till's cashiers (Section 3A.7, ADR C9).
     * Only for registered, active tills; only users who may sell at THIS branch.
     */
    public function pinVerifiers(Request $req): Response
    {
        $ctx = $this->ctx($req);
        if ($ctx->deviceType !== 'pos_till' || $ctx->deviceLocationId === null) {
            throw new ForbiddenException('Only registered tills receive PIN verifiers.', 'NOT_A_TILL');
        }
        $t = $ctx->tenant();
        $loc = $ctx->deviceLocationId;
        $rows = $t->all("SELECT u.id, u.staff_no, u.name, u.role_id, u.pin_kdf_salt, u.pin_kdf_hash, u.pin_kdf_iterations, u.pin_set_at,
                                r.is_owner, r.location_scope, r.name AS role_name
                           FROM users u JOIN roles r ON r.id = u.role_id
                          WHERE u.shop_id = :shop_id AND u.status = 'active' AND u.deleted_at IS NULL AND u.pin_kdf_hash IS NOT NULL AND u.pin_reset_required = 0
                            AND (r.location_scope = 'all'
                                 OR EXISTS (SELECT 1 FROM user_locations ul WHERE ul.shop_id = u.shop_id AND ul.user_id = u.id AND ul.location_id = :loc))",
            ['loc' => $loc]);
        $out = [];
        DB::transaction(static function () use ($rows, $t, $ctx, &$out): void {
            foreach ($rows as $u) {
                $perms = AuthService::loadPermissions((int) $u['role_id'], (bool) $u['is_owner']);
                if (!in_array('pos.sell', $perms, true)) {
                    continue;
                }
                $t->insert('pin_verifiers_issued', ['device_id' => $ctx->deviceId, 'user_id' => (int) $u['id'], 'pin_set_at' => $u['pin_set_at']]);
                $out[] = [
                    'user_id'    => (int) $u['id'],
                    'staff_no'   => $u['staff_no'],
                    'name'       => $u['name'],
                    'role'       => $u['role_name'],
                    'kdf'        => 'PBKDF2-SHA256',
                    'salt'       => $u['pin_kdf_salt'],
                    'hash'       => $u['pin_kdf_hash'],
                    'iterations' => (int) $u['pin_kdf_iterations'],
                    'pin_set_at' => Clock::iso($u['pin_set_at']),
                    'can_override' => in_array('pos.override_approve', $perms, true),
                    'permissions' => array_values(array_filter($perms, static fn (string $p): bool => str_starts_with($p, 'pos.') || str_starts_with($p, 'shift.'))),
                ];
            }
        });
        return $this->ok([
            'location_id'   => $loc,
            'max_attempts'  => 10,
            'issued_at'     => Clock::iso(Clock::now()),
            'verifiers'     => $out,
        ]);
    }

    /** POST /devices/pin-verifiers/wiped — the till reports it wiped its verifiers after 10 bad offline PINs. */
    public function pinVerifiersWiped(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $in = Validator::make($req->json(), ['failed_attempts' => 'nullable|integer|min:0|max:1000', 'staff_no' => 'nullable|string|max:20']);
        $t = $ctx->tenant();
        $n = $t->exec('UPDATE pin_verifiers_issued SET wiped_at = :n WHERE shop_id = :shop_id AND device_id = :d AND wiped_at IS NULL',
            ['n' => Clock::now(), 'd' => $ctx->deviceId]);
        SecurityEventService::record('offline_pin_wipe', 'warning', ['shop_id' => $ctx->shopId, 'device_id' => $ctx->deviceId],
            ['failed_attempts' => $in['failed_attempts'], 'staff_no' => $in['staff_no']]);
        NotificationService::toPermission((int) $ctx->shopId, 'device.manage', $ctx->deviceLocationId, 'security.offline_pin_wipe',
            'A till wiped its offline PINs', 'Too many wrong PINs were entered while offline. The till must be online to sign in again.',
            'device', $ctx->deviceId, '/settings/devices', 'pin_wipe:' . $ctx->deviceId . ':' . Clock::today());
        AuditService::logAs('system', null, $ctx->shopId, 'device.pin_verifiers_wiped', 'device', $ctx->deviceId, null,
            ['rows' => $n, 'failed_attempts' => $in['failed_attempts']]);
        return $this->ok(['wiped' => $n], 'Recorded');
    }
}
