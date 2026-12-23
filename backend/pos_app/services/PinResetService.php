<?php
/**
 * Cashier PIN lock and manager-approved PIN reset.
 *
 * - After the shop's number of wrong PINs (settings.pin_policy.max_attempts, 3 or 4 by default 3)
 *   the cashier is locked (users.pin_reset_required = 1). Waiting does not unlock it.
 * - On the till the cashier taps "Forgot PIN?" (or is sent there when locked) and asks for a reset.
 *   The till gets a random reference and polls it.
 * - A manager (user.manage at that branch) or the owner approves or rejects it in the back office.
 *   Nobody can approve their own request.
 * - Once approved, the cashier chooses the new PIN on the same till within approval_minutes.
 *   That new PIN is the one they use from then on.
 *
 * An unknown staff number still gets a reference (kept pending, never approvable), so the till
 * cannot be used to find out which staff numbers exist.
 */

declare(strict_types=1);

final class PinResetService
{
    public static function policy(int $shopId): array
    {
        $p = Settings::get($shopId, 'pin_policy');
        $p = is_array($p) ? $p : [];
        return [
            'max_attempts'     => max(3, min(6, (int) ($p['max_attempts'] ?? 3))),
            'approval_minutes' => max(5, min(240, (int) ($p['approval_minutes'] ?? 30))),
        ];
    }

    /** Validates the pin_policy setting before it is saved. */
    public static function cleanPolicy(mixed $value): array
    {
        if (!is_array($value)) {
            throw new InvalidArgumentException('PIN policy must be an object.');
        }
        $max = (int) ($value['max_attempts'] ?? 3);
        if ($max < 3 || $max > 6) {
            throw new InvalidArgumentException('Wrong PINs before lock must be between 3 and 6.');
        }
        $mins = (int) ($value['approval_minutes'] ?? 30);
        if ($mins < 5 || $mins > 240) {
            throw new InvalidArgumentException('Time to set the new PIN must be between 5 and 240 minutes.');
        }
        return ['max_attempts' => $max, 'approval_minutes' => $mins];
    }

    /** Wrong PIN on a till: count it, lock after max_attempts. Returns attempts left (0 = now locked). */
    public static function recordFailure(array $user, AuthContext $dev): int
    {
        $shopId = (int) $user['shop_id'];
        $max = self::policy($shopId)['max_attempts'];
        $count = (int) $user['pin_failed_count'] + 1;
        $lock = $count >= $max;
        DB::exec('UPDATE users SET pin_failed_count = :c, pin_reset_required = IF(:l = 1, 1, pin_reset_required) WHERE id = :id',
            ['c' => $count, 'l' => $lock ? 1 : 0, 'id' => (int) $user['id']]);
        if ($lock && !(int) $user['pin_reset_required']) {
            // Tills must forget this person's offline PIN verifier too.
            DB::exec('UPDATE pin_verifiers_issued SET wiped_at = :n WHERE shop_id = :s AND user_id = :u AND wiped_at IS NULL',
                ['n' => Clock::now(), 's' => $shopId, 'u' => (int) $user['id']]);
            SecurityEventService::record('pin_locked', 'warning',
                ['shop_id' => $shopId, 'user_id' => (int) $user['id'], 'device_id' => $dev->deviceId], ['failures' => $count]);
            AuditService::logAs('system', null, $shopId, 'user.pin_locked', 'user', (int) $user['id'], null,
                ['failures' => $count, 'device_id' => $dev->deviceId, 'location_id' => $dev->deviceLocationId]);
            NotificationService::toPermission($shopId, 'user.manage', $dev->deviceLocationId, 'security.pin_locked',
                $user['name'] . ' is locked out of the till',
                $count . ' wrong PINs in a row. They must ask for a PIN reset, and you approve it under Staff → PIN resets.',
                'user', (int) $user['id'], '/users?tab=pin-resets', 'pin_locked:' . $user['id'] . ':' . gmdate('YmdH'));
        }
        if ($count === (int) Config::get('auth.pin_alert_after', 10)) {
            SecurityEventService::record('pin_bruteforce', 'critical',
                ['shop_id' => $shopId, 'user_id' => (int) $user['id'], 'device_id' => $dev->deviceId], ['failures' => $count]);
        }
        return max(0, $max - $count);
    }

    // ================================================================ till side (device credential)

    public static function request(Request $req, AuthContext $dev): array
    {
        self::assertTill($dev);
        $in = Validator::make($req->json(), ['staff_no' => 'required|string|max:20']);
        $staffNo = strtoupper(trim($in['staff_no']));
        RateLimiter::hit('pin_per_device', 'reset:' . $dev->deviceId);
        $shopId = $dev->shopId();
        self::expireStale($shopId);

        $user = DB::one("SELECT u.id, u.name, u.status, u.pin_reset_required FROM users u
                          WHERE u.shop_id = :s AND u.staff_no = :n AND u.deleted_at IS NULL", ['s' => $shopId, 'n' => $staffNo]);
        $userId = $user !== null && $user['status'] === 'active' ? (int) $user['id'] : null;

        $open = DB::one('SELECT * FROM pin_reset_requests WHERE shop_id = :s AND staff_no = :n AND active_marker = 1', ['s' => $shopId, 'n' => $staffNo]);
        if ($open !== null) {
            if ((int) $open['device_id'] === (int) $dev->deviceId) {
                return self::presentForTill($open);
            }
            // Asked again from another till: move the request here (the new PIN is set where the person stands).
            DB::exec("UPDATE pin_reset_requests SET device_id = :d, location_id = :l, status = 'pending', decided_by = NULL, decided_at = NULL,
                             approved_until = NULL WHERE id = :id",
                ['d' => $dev->deviceId, 'l' => $dev->deviceLocationId, 'id' => (int) $open['id']]);
            $open = DB::one('SELECT * FROM pin_reset_requests WHERE id = :id', ['id' => (int) $open['id']]);
            return self::presentForTill($open);
        }

        $ref = bin2hex(random_bytes(16));
        $reason = $user !== null && (int) $user['pin_reset_required'] ? 'locked' : 'forgot';
        $id = DB::transaction(static function () use ($shopId, $userId, $staffNo, $ref, $dev, $reason, $user): int {
            $id = DB::insert('pin_reset_requests', [
                'shop_id' => $shopId, 'user_id' => $userId, 'staff_no' => $staffNo, 'ref' => $ref,
                'device_id' => $dev->deviceId, 'location_id' => $dev->deviceLocationId, 'reason' => $reason, 'requested_at' => Clock::now(),
            ]);
            if ($userId !== null) {
                AuditService::logAs('system', null, $shopId, 'user.pin_reset_requested', 'pin_reset_request', $id, null,
                    ['user_id' => $userId, 'staff_no' => $staffNo, 'reason' => $reason, 'location_id' => $dev->deviceLocationId]);
                $till = (string) DB::value('SELECT name FROM devices WHERE id = :d', ['d' => $dev->deviceId]);
                NotificationService::toPermission($shopId, 'user.manage', $dev->deviceLocationId, 'user.pin_reset_requested',
                    $user['name'] . ' asks for a PIN reset',
                    ($reason === 'locked' ? 'Locked after wrong PINs. ' : 'Forgot their PIN. ') . 'Waiting at ' . ($till !== '' ? $till : 'a till') . '.',
                    'pin_reset_request', $id, '/users?tab=pin-resets', 'pin_reset_req:' . $id, [$userId]);
            }
            return $id;
        });
        return self::presentForTill(DB::one('SELECT * FROM pin_reset_requests WHERE id = :id', ['id' => $id]));
    }

    public static function status(Request $req, AuthContext $dev): array
    {
        self::assertTill($dev);
        self::expireStale($dev->shopId());
        return self::presentForTill(self::findForTill($dev, (string) $req->query('ref', '')));
    }

    public static function complete(Request $req, AuthContext $dev): array
    {
        self::assertTill($dev);
        $in = Validator::make($req->json(), ['ref' => 'required|string|max:32', 'pin' => 'required|pin', 'pin_confirm' => 'required|pin']);
        if (!hash_equals($in['pin'], $in['pin_confirm'])) {
            throw ValidationException::field('pin_confirm', 'The two PINs do not match.');
        }
        PasswordPolicy::assertPin($in['pin']);
        $shopId = $dev->shopId();
        self::expireStale($shopId);
        $row = self::findForTill($dev, $in['ref']);
        if ($row['status'] !== 'approved' || $row['user_id'] === null) {
            throw new ConflictException($row['status'] === 'expired' ? 'The approval has run out. Ask for a new PIN reset.' : 'A manager has not approved this PIN reset yet.',
                'PIN_RESET_NOT_APPROVED');
        }
        $user = DB::one('SELECT * FROM users WHERE shop_id = :s AND id = :id AND deleted_at IS NULL', ['s' => $shopId, 'id' => (int) $row['user_id']]);
        if ($user === null || $user['status'] !== 'active') {
            throw new ForbiddenException('This account is not active.', 'ACCOUNT_DISABLED');
        }
        if ($user['pin_hash'] !== null && password_verify($in['pin'], $user['pin_hash'])) {
            throw ValidationException::field('pin', 'Choose a new PIN, not the old one.');
        }
        $salt = random_bytes(16);
        $iter = (int) Config::get('auth.pin_kdf_iterations', 310000);
        DB::transaction(static function () use ($row, $user, $in, $salt, $iter, $shopId, $dev): void {
            $n = DB::exec("UPDATE pin_reset_requests SET status = 'completed', completed_at = :n, active_marker = NULL
                            WHERE id = :id AND status = 'approved'", ['n' => Clock::now(), 'id' => (int) $row['id']]);
            if ($n !== 1) {
                throw new ConflictException('This PIN reset was already used.', 'PIN_RESET_NOT_APPROVED');
            }
            DB::exec('UPDATE users SET pin_hash = :h, pin_kdf_salt = :s, pin_kdf_hash = :k, pin_kdf_iterations = :i, pin_set_at = :n,
                             pin_failed_count = 0, pin_locked_until = NULL, pin_reset_required = 0, row_version = row_version + 1
                       WHERE id = :id',
                ['h' => password_hash($in['pin'], PASSWORD_DEFAULT), 's' => base64_encode($salt),
                 'k' => base64_encode(hash_pbkdf2('sha256', $in['pin'], $salt, $iter, 32, true)), 'i' => $iter, 'n' => Clock::now(), 'id' => (int) $user['id']]);
            DB::exec('UPDATE pin_verifiers_issued SET wiped_at = :n WHERE shop_id = :s AND user_id = :u AND wiped_at IS NULL',
                ['n' => Clock::now(), 's' => $shopId, 'u' => (int) $user['id']]);
            AuditService::logAs('user', (int) $user['id'], $shopId, 'user.pin_reset_completed', 'pin_reset_request', (int) $row['id'], null,
                ['user_id' => (int) $user['id'], 'approved_by' => (int) $row['decided_by'], 'device_id' => $dev->deviceId]);
            if ($row['decided_by'] !== null) {
                NotificationService::toUsers($shopId, [(int) $row['decided_by']], 'user.pin_reset_completed', $user['name'] . ' set a new PIN',
                    'The PIN reset you approved is done.', 'user', (int) $user['id'], '/users/' . $user['id'], 'pin_reset_done:' . $row['id']);
            }
        });
        return ['status' => 'completed', 'staff_no' => $user['staff_no'], 'name' => $user['name']];
    }

    // ================================================================ back office (user.manage)

    public static function list(AuthContext $ctx, string $status): array
    {
        $t = $ctx->tenant();
        self::expireStale($t->shopId);
        $where = 'r.shop_id = :shop_id AND r.user_id IS NOT NULL';
        $p = [];
        if ($status === 'open') {
            $where .= " AND r.status IN ('pending','approved')";
        } elseif ($status !== 'all') {
            $where .= ' AND r.status = :st';
            $p['st'] = $status;
        }
        $ids = $ctx->locationIds();
        if ($ids !== null) {
            $where .= $ids === [] ? ' AND 1 = 0' : ' AND r.location_id IN (' . implode(',', array_map('intval', $ids)) . ')';
        }
        $rows = $t->all("SELECT r.*, u.name AS user_name, u.pin_reset_required, l.name AS location_name, d.name AS device_name, a.name AS decided_by_name
                           FROM pin_reset_requests r
                           LEFT JOIN users u ON u.id = r.user_id
                           LEFT JOIN locations l ON l.id = r.location_id
                           LEFT JOIN devices d ON d.id = r.device_id
                           LEFT JOIN users a ON a.id = r.decided_by
                          WHERE $where ORDER BY r.requested_at DESC LIMIT 100", $p);
        return array_map([self::class, 'present'], $rows);
    }

    public static function approve(AuthContext $ctx, int $id): array
    {
        return self::decide($ctx, $id, true, null);
    }

    public static function reject(AuthContext $ctx, int $id, ?string $note): array
    {
        return self::decide($ctx, $id, false, $note);
    }

    private static function decide(AuthContext $ctx, int $id, bool $approve, ?string $note): array
    {
        $t = $ctx->tenant();
        self::expireStale($t->shopId);
        $row = $t->one('SELECT * FROM pin_reset_requests WHERE shop_id = :shop_id AND id = :id AND user_id IS NOT NULL', ['id' => $id]);
        if ($row === null) {
            throw new NotFoundException('PIN reset request not found');
        }
        if ((int) $row['user_id'] === $ctx->userId) {
            throw new ForbiddenException('Someone else must approve your own PIN reset.', 'SELF_APPROVAL');
        }
        if (!$ctx->hasAllLocations() && !in_array((int) $row['location_id'], $ctx->locationIds() ?? [], true)) {
            throw new ForbiddenException('This till is outside your branches.', 'LOCATION_SCOPE_DENIED');
        }
        UserService::target($ctx, (int) $row['user_id']);
        if ($row['status'] !== 'pending' && !($row['status'] === 'approved' && !$approve)) {
            throw new ConflictException('This request was already ' . $row['status'] . '.', 'PIN_RESET_DECIDED');
        }
        $policy = self::policy($t->shopId);
        $until = $approve ? Clock::plus(60 * $policy['approval_minutes']) : null;
        DB::transaction(static function () use ($t, $ctx, $row, $approve, $note, $until): void {
            $n = $t->exec("UPDATE pin_reset_requests SET status = :st, decided_by = :u, decided_at = :n, decision_note = :note, approved_until = :until,
                                  active_marker = :m
                            WHERE shop_id = :shop_id AND id = :id AND status IN ('pending','approved')",
                ['st' => $approve ? 'approved' : 'rejected', 'u' => $ctx->userId, 'n' => Clock::now(), 'note' => $note,
                 'until' => $until, 'm' => $approve ? 1 : null, 'id' => (int) $row['id']]);
            if ($n !== 1) {
                throw new ConflictException('This request was decided by someone else just now.', 'PIN_RESET_DECIDED');
            }
            AuditService::log($ctx, $approve ? 'user.pin_reset_approved' : 'user.pin_reset_rejected', 'pin_reset_request', (int) $row['id'],
                ['status' => $row['status']], ['status' => $approve ? 'approved' : 'rejected', 'user_id' => (int) $row['user_id'], 'note' => $note]);
        });
        return self::present($t->one("SELECT r.*, u.name AS user_name, u.pin_reset_required, l.name AS location_name, d.name AS device_name, a.name AS decided_by_name
                                        FROM pin_reset_requests r LEFT JOIN users u ON u.id = r.user_id LEFT JOIN locations l ON l.id = r.location_id
                                        LEFT JOIN devices d ON d.id = r.device_id LEFT JOIN users a ON a.id = r.decided_by
                                       WHERE r.shop_id = :shop_id AND r.id = :id", ['id' => (int) $row['id']]));
    }

    public static function openCount(AuthContext $ctx): int
    {
        $ids = $ctx->locationIds();
        $loc = $ids === null ? '' : ($ids === [] ? ' AND 1 = 0' : ' AND location_id IN (' . implode(',', array_map('intval', $ids)) . ')');
        return (int) $ctx->tenant()->value("SELECT COUNT(*) FROM pin_reset_requests WHERE shop_id = :shop_id AND user_id IS NOT NULL AND status = 'pending'$loc");
    }

    // ================================================================ helpers

    private static function assertTill(AuthContext $dev): void
    {
        if ($dev->deviceType !== 'pos_till' || $dev->deviceLocationId === null) {
            throw new ForbiddenException('PIN resets are asked for on a registered till.', 'NOT_A_TILL');
        }
    }

    private static function findForTill(AuthContext $dev, string $ref): array
    {
        $row = preg_match('/^[a-f0-9]{32}$/', $ref) === 1
            ? DB::one('SELECT * FROM pin_reset_requests WHERE shop_id = :s AND ref = :r AND device_id = :d', ['s' => $dev->shopId(), 'r' => $ref, 'd' => $dev->deviceId])
            : null;
        if ($row === null) {
            throw new NotFoundException('PIN reset request not found. Ask again.', 'PIN_RESET_NOT_FOUND');
        }
        return $row;
    }

    /** Pending requests last 24 h; an approval lasts approval_minutes. */
    private static function expireStale(int $shopId): void
    {
        DB::exec("UPDATE pin_reset_requests SET status = 'expired', active_marker = NULL
                   WHERE shop_id = :s AND ((status = 'pending' AND requested_at < :p) OR (status = 'approved' AND approved_until < :n))",
            ['s' => $shopId, 'p' => Clock::plus(-86400), 'n' => Clock::now()]);
    }

    private static function presentForTill(array $r): array
    {
        // Unknown staff numbers look exactly like a request still waiting for a manager.
        $status = $r['user_id'] === null && in_array($r['status'], ['pending', 'approved'], true) ? 'pending' : $r['status'];
        return [
            'ref'            => $r['ref'],
            'staff_no'       => $r['staff_no'],
            'status'         => $status,
            'requested_at'   => Clock::iso($r['requested_at']),
            'approved_until' => $status === 'approved' && $r['approved_until'] !== null ? Clock::iso($r['approved_until']) : null,
            'note'           => $status === 'rejected' ? $r['decision_note'] : null,
        ];
    }

    public static function present(array $r): array
    {
        return [
            'id'              => (int) $r['id'],
            'user_id'         => (int) $r['user_id'],
            'user_name'       => $r['user_name'] ?? null,
            'staff_no'        => $r['staff_no'],
            'reason'          => $r['reason'],
            'status'          => $r['status'],
            'locked'          => (bool) ($r['pin_reset_required'] ?? false),
            'location_id'     => $r['location_id'] !== null ? (int) $r['location_id'] : null,
            'location_name'   => $r['location_name'] ?? null,
            'device_name'     => $r['device_name'] ?? null,
            'requested_at'    => Clock::iso($r['requested_at']),
            'decided_by_name' => $r['decided_by_name'] ?? null,
            'decided_at'      => $r['decided_at'] !== null ? Clock::iso($r['decided_at']) : null,
            'decision_note'   => $r['decision_note'],
            'approved_until'  => $r['approved_until'] !== null ? Clock::iso($r['approved_until']) : null,
            'completed_at'    => $r['completed_at'] !== null ? Clock::iso($r['completed_at']) : null,
        ];
    }
}
