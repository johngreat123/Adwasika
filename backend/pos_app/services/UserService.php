<?php
/**
 * Staff management (spec 6): create, invite, role change, suspend/activate, location assignment,
 * one-click worker transfer, PIN / MFA reset. Scope is read live on each request, so every change
 * here applies on the user's very next request.
 */

declare(strict_types=1);

final class UserService
{
    public static function present(TenantRepository $t, array $u, bool $detail = false): array
    {
        $role = $t->one('SELECT id, name, is_owner, location_scope FROM roles WHERE (shop_id = :shop_id OR shop_id IS NULL) AND id = :id', ['id' => (int) $u['role_id']]);
        $locs = $t->all('SELECT l.id, l.name, l.code, l.type, ul.is_primary FROM user_locations ul JOIN locations l ON l.id = ul.location_id
                          WHERE ul.shop_id = :shop_id AND ul.user_id = :u ORDER BY ul.is_primary DESC, l.name', ['u' => (int) $u['id']]);
        $ownerId = (int) DB::value('SELECT owner_user_id FROM shops WHERE id = :s', ['s' => $t->shopId]);
        $out = [
            'id'           => (int) $u['id'],
            'staff_no'     => $u['staff_no'],
            'name'         => $u['name'],
            'email'        => $u['email'],
            'phone'        => $u['phone'],
            'status'       => $u['status'],
            'role'         => $role ? ['id' => (int) $role['id'], 'name' => $role['name'], 'is_owner' => (bool) $role['is_owner'], 'location_scope' => $role['location_scope']] : null,
            'is_shop_owner'=> (int) $u['id'] === $ownerId,
            'locations'    => array_map(static fn (array $l): array => [
                'id' => (int) $l['id'], 'name' => $l['name'], 'code' => $l['code'], 'type' => $l['type'], 'is_primary' => (bool) $l['is_primary'],
            ], $locs),
            'mfa_enabled'  => (bool) $u['mfa_enabled'],
            'has_pin'      => $u['pin_hash'] !== null,
            'shift_template' => $u['shift_template'] ?? null,
            'pin_locked'   => $u['pin_locked_until'] !== null && Clock::isFuture($u['pin_locked_until']),
            'last_login_at'=> Clock::iso($u['last_login_at']),
            'created_at'   => Clock::iso($u['created_at']),
            'row_version'  => (int) $u['row_version'],
        ];
        if ($detail) {
            $out['must_change_password'] = (bool) $u['must_change_password'];
            $out['active_sign_ins'] = (int) $t->value('SELECT COUNT(*) FROM auth_grants WHERE shop_id = :shop_id AND user_id = :u AND revoked_at IS NULL AND absolute_expires_at > :n',
                ['u' => (int) $u['id'], 'n' => Clock::now()]);
        }
        return $out;
    }

    public static function role(TenantRepository $t, int $roleId): array
    {
        $r = $t->one('SELECT * FROM roles WHERE shop_id = :shop_id AND id = :id AND deleted_at IS NULL', ['id' => $roleId]);
        if ($r === null) {
            throw ValidationException::field('role_id', 'Pick a role from this shop.');
        }
        return $r;
    }

    /** Only owners may hand out the owner role; nobody else may create someone more powerful than themselves. */
    public static function assertCanAssignRole(AuthContext $ctx, array $role): void
    {
        if ((int) $role['is_owner'] === 1) {
            // A shop has exactly one owner (shops.owner_user_id); ownership is not handed out as a role.
            throw new ForbiddenException('The owner role belongs to the shop owner only. Give staff a manager or custom role instead.', 'OWNER_ROLE_RESTRICTED');
        }
        if ($role['location_scope'] === 'all' && !$ctx->hasAllLocations()) {
            throw new ForbiddenException('You can only assign roles limited to your own locations.', 'ROLE_SCOPE_RESTRICTED');
        }
        if (!$ctx->isOwner) {
            $rolePerms = DB::column('SELECT p.perm_key FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = :r', ['r' => (int) $role['id']]);
            $extra = array_diff($rolePerms, $ctx->permissions());
            if ($extra) {
                throw new ForbiddenException('That role has permissions you do not have yourself.', 'ROLE_ESCALATION', ['permissions' => array_values($extra)]);
            }
        }
    }

    /** @return int[] validated location ids (caller must be able to act on each) */
    public static function checkLocations(AuthContext $ctx, array $role, ?array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids ?? [])));
        $t = $ctx->tenant();
        foreach ($ids as $id) {
            if ($t->value('SELECT id FROM locations WHERE shop_id = :shop_id AND id = :id AND deleted_at IS NULL AND is_active = 1', ['id' => $id]) === null) {
                throw ValidationException::field('location_ids', "Location $id does not exist or is inactive.");
            }
            $ctx->requireLocation($id);
        }
        if ($role['location_scope'] === 'assigned' && !$ids) {
            throw ValidationException::field('location_ids', 'Pick at least one branch or warehouse for this role.');
        }
        return $ids;
    }

    public static function target(AuthContext $ctx, int $userId, bool $forChange = true): array
    {
        $t = $ctx->tenant();
        $u = $t->findOrFail('users', $userId, 'Staff member');
        if ($forChange) {
            $ownerId = (int) DB::value('SELECT owner_user_id FROM shops WHERE id = :s', ['s' => $t->shopId]);
            if ($userId === $ownerId && $ctx->userId !== $ownerId) {
                throw new ForbiddenException('The shop owner account can only be changed by the owner.', 'OWNER_PROTECTED');
            }
            if (!$ctx->hasAllLocations()) {
                $theirs = array_map('intval', $t->column('SELECT location_id FROM user_locations WHERE shop_id = :shop_id AND user_id = :u', ['u' => $userId]));
                $role = $t->one('SELECT location_scope FROM roles WHERE id = :id AND (shop_id = :shop_id OR shop_id IS NULL)', ['id' => (int) $u['role_id']]);
                if (($role['location_scope'] ?? 'assigned') === 'all' || array_diff($theirs, $ctx->locationIds() ?? []) !== []) {
                    throw new ForbiddenException('This staff member works at locations outside your scope.', 'LOCATION_SCOPE_DENIED');
                }
            }
        }
        return $u;
    }

    private static function setLocationRows(TenantRepository $t, int $userId, array $ids, ?int $primary = null): void
    {
        $t->exec('DELETE FROM user_locations WHERE shop_id = :shop_id AND user_id = :u', ['u' => $userId]);
        $primary ??= $ids[0] ?? null;
        foreach ($ids as $lid) {
            $t->insert('user_locations', ['user_id' => $userId, 'location_id' => $lid, 'is_primary' => $lid === $primary ? 1 : 0]);
        }
    }

    private static function pinColumns(string $pin): array
    {
        PasswordPolicy::assertPin($pin);
        $salt = random_bytes(16);
        $iter = (int) Config::get('auth.pin_kdf_iterations', 310000);
        return [
            'pin_hash' => password_hash($pin, PASSWORD_DEFAULT), 'pin_kdf_salt' => base64_encode($salt),
            'pin_kdf_hash' => base64_encode(hash_pbkdf2('sha256', $pin, $salt, $iter, 32, true)),
            'pin_kdf_iterations' => $iter, 'pin_set_at' => Clock::now(), 'pin_failed_count' => 0, 'pin_locked_until' => null, 'pin_reset_required' => 0,
        ];
    }

    /** Direct create: the manager sets a temporary password (changed at first sign-in) and an optional PIN. */
    public static function create(AuthContext $ctx, array $in): array
    {
        $t = $ctx->tenant();
        $role = self::role($t, (int) $in['role_id']);
        self::assertCanAssignRole($ctx, $role);
        $locIds = self::checkLocations($ctx, $role, $in['location_ids']);
        if ($in['email'] === null && $in['phone'] === null) {
            throw ValidationException::field('email', 'Give an e-mail or a phone number so they can sign in.');
        }
        $shopName = (string) ($ctx->shop['name'] ?? '');
        PasswordPolicy::assertPassword($in['password'], [$in['email'], $in['name'], $shopName]);
        $pinCols = $in['pin'] !== null ? self::pinColumns($in['pin']) : [];
        return DB::transaction(static function () use ($ctx, $t, $in, $role, $locIds, $pinCols): array {
            $staffNo = SequenceService::nextStaffNo($ctx->shopId);
            try {
                $id = $t->insert('users', [
                    'staff_no' => $staffNo, 'name' => $in['name'], 'email' => $in['email'], 'phone' => $in['phone'],
                    'password_hash' => password_hash($in['password'], PASSWORD_DEFAULT), 'role_id' => (int) $role['id'],
                    'status' => 'active', 'must_change_password' => 1, 'password_changed_at' => Clock::now(),
                ] + $pinCols);
            } catch (PDOException $e) {
                if (DB::isDuplicateKey($e)) {
                    throw new ConflictException('A staff member with this e-mail or phone already exists.', 'USER_EXISTS');
                }
                throw $e;
            }
            self::setLocationRows($t, $id, $locIds);
            AuditService::log($ctx, 'user.created', 'user', $id, null,
                ['staff_no' => $staffNo, 'name' => $in['name'], 'role' => $role['name'], 'location_ids' => $locIds, 'pin_set' => $pinCols !== []]);
            return self::present($t, $t->findOrFail('users', $id), true);
        });
    }

    public static function invite(AuthContext $ctx, array $in): array
    {
        $t = $ctx->tenant();
        $role = self::role($t, (int) $in['role_id']);
        self::assertCanAssignRole($ctx, $role);
        $locIds = self::checkLocations($ctx, $role, $in['location_ids']);
        if ($in['email'] === null && $in['phone'] === null) {
            throw ValidationException::field('email', 'Give an e-mail or a phone number.');
        }
        $contact = $in['email'] ?? $in['phone'];
        $col = $in['email'] !== null ? 'email' : 'phone';
        if ($t->value("SELECT id FROM users WHERE shop_id = :shop_id AND $col = :c AND deleted_at IS NULL", ['c' => $contact]) !== null) {
            throw new ConflictException('A staff member with this ' . $col . ' already exists.', 'USER_EXISTS');
        }
        return DB::transaction(static function () use ($ctx, $t, $in, $role, $locIds, $contact): array {
            // Expire stale pending invites for this contact so the active-marker key frees up.
            $t->exec('UPDATE invitations SET active_marker = NULL WHERE shop_id = :shop_id AND contact_key = :c AND active_marker = 1 AND expires_at <= :n',
                ['c' => $contact, 'n' => Clock::now()]);
            $ttl = 60 * (int) Config::get('auth.ttl_invite_minutes', 10080);
            $ott = TokenService::issueOneTime('invite', $ttl, ['shop_id' => $ctx->shopId, 'issued_by_user_id' => $ctx->userId]);
            try {
                $id = $t->insert('invitations', [
                    'name' => $in['name'], 'email' => $in['email'], 'phone' => $in['phone'], 'contact_key' => $contact,
                    'role_id' => (int) $role['id'], 'location_ids' => Json::encode($locIds), 'one_time_token_id' => $ott['id'],
                    'expires_at' => $ott['expires_at'], 'invited_by' => $ctx->userIdOrFail(),
                ]);
            } catch (PDOException $e) {
                if (DB::isDuplicateKey($e, 'uq_invitations_active')) {
                    throw new ConflictException('There is already a pending invitation for ' . $contact . '. Resend or revoke it.', 'INVITE_EXISTS');
                }
                throw $e;
            }
            $link = self::sendInvite($ctx, $id, $ott['token'], $in['email'], $in['phone'], $in['name']);
            AuditService::log($ctx, 'user.invited', 'invitation', $id, null, ['contact' => $contact, 'role' => $role['name'], 'location_ids' => $locIds]);
            return ['invitation' => self::presentInvite($t, $t->findOrFail('invitations', $id)), 'invite_link' => $link];
        });
    }

    private static function sendInvite(AuthContext $ctx, int $invId, string $token, ?string $email, ?string $phone, ?string $name): string
    {
        $slug = (string) ($ctx->shop['slug'] ?? '');
        $link = rtrim((string) Config::get('app.url'), '/') . '/accept-invite?token=' . $token . '&shop=' . rawurlencode($slug);
        OutboxService::enqueue($ctx->shopId, $email !== null ? 'email.invite' : 'sms.invite', 'invite:' . $invId . ':' . substr(hash('sha256', $token), 0, 12), [
            'shop_id' => $ctx->shopId, 'to_email' => $email, 'to_phone' => $phone, 'name' => $name,
            'shop_name' => $ctx->shop['name'] ?? '', 'invited_by' => $ctx->userName, 'link_enc' => OutboxService::seal($link),
        ]);
        return $link;
    }

    public static function presentInvite(TenantRepository $t, array $i): array
    {
        $role = $t->one('SELECT name FROM roles WHERE id = :id AND (shop_id = :shop_id OR shop_id IS NULL)', ['id' => (int) $i['role_id']]);
        $by = $t->one('SELECT name FROM users WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $i['invited_by']]);
        $status = $i['accepted_at'] !== null ? 'accepted' : ($i['revoked_at'] !== null ? 'revoked' : (Clock::isPast($i['expires_at']) ? 'expired' : 'pending'));
        return [
            'id' => (int) $i['id'], 'name' => $i['name'], 'email' => $i['email'], 'phone' => $i['phone'],
            'role' => $role['name'] ?? null, 'role_id' => (int) $i['role_id'], 'location_ids' => Json::tryDecode($i['location_ids'], []) ?: [],
            'status' => $status, 'expires_at' => Clock::iso($i['expires_at']), 'invited_by' => $by['name'] ?? null,
            'created_at' => Clock::iso($i['created_at']),
        ];
    }

    public static function resendInvite(AuthContext $ctx, int $invId): array
    {
        $t = $ctx->tenant();
        return DB::transaction(static function () use ($ctx, $t, $invId): array {
            $inv = $t->findOrFail('invitations', $invId, 'Invitation');
            if ($inv['accepted_at'] !== null || $inv['revoked_at'] !== null) {
                throw new ConflictException('This invitation was already accepted or revoked.', 'INVITE_CLOSED');
            }
            if ($inv['one_time_token_id'] !== null) {
                DB::exec('UPDATE one_time_tokens SET consumed_at = :n WHERE id = :id AND consumed_at IS NULL', ['n' => Clock::now(), 'id' => (int) $inv['one_time_token_id']]);
            }
            $ttl = 60 * (int) Config::get('auth.ttl_invite_minutes', 10080);
            $ott = TokenService::issueOneTime('invite', $ttl, ['shop_id' => $ctx->shopId, 'issued_by_user_id' => $ctx->userId]);
            $t->exec('UPDATE invitations SET one_time_token_id = :o, expires_at = :e, active_marker = 1 WHERE shop_id = :shop_id AND id = :id',
                ['o' => $ott['id'], 'e' => $ott['expires_at'], 'id' => $invId]);
            $link = self::sendInvite($ctx, $invId, $ott['token'], $inv['email'], $inv['phone'], $inv['name']);
            AuditService::log($ctx, 'user.invite_resent', 'invitation', $invId);
            return ['invitation' => self::presentInvite($t, $t->findOrFail('invitations', $invId)), 'invite_link' => $link];
        });
    }

    public static function revokeInvite(AuthContext $ctx, int $invId): void
    {
        $t = $ctx->tenant();
        DB::transaction(static function () use ($ctx, $t, $invId): void {
            $inv = $t->findOrFail('invitations', $invId, 'Invitation');
            $n = $t->exec('UPDATE invitations SET revoked_at = :n, active_marker = NULL WHERE shop_id = :shop_id AND id = :id AND accepted_at IS NULL AND revoked_at IS NULL',
                ['n' => Clock::now(), 'id' => $invId]);
            if ($n === 0) {
                throw new ConflictException('This invitation was already accepted or revoked.', 'INVITE_CLOSED');
            }
            if ($inv['one_time_token_id'] !== null) {
                DB::exec('UPDATE one_time_tokens SET consumed_at = :n WHERE id = :id AND consumed_at IS NULL', ['n' => Clock::now(), 'id' => (int) $inv['one_time_token_id']]);
            }
            AuditService::log($ctx, 'user.invite_revoked', 'invitation', $invId);
        });
    }

    public static function update(AuthContext $ctx, int $userId, array $in, ?int $version): array
    {
        $t = $ctx->tenant();
        $u = self::target($ctx, $userId);
        return DB::transaction(static function () use ($ctx, $t, $userId, $in, $version, $u): array {
            $data = array_filter(array_intersect_key($in, array_flip(['name', 'email', 'phone', 'locale'])), static fn ($v, $k) => !($k === 'name' && $v === null), ARRAY_FILTER_USE_BOTH);
            if (array_key_exists('shift_template', $in)) {
                $key = $in['shift_template'] !== null && $in['shift_template'] !== '' ? (string) $in['shift_template'] : null;
                if ($key !== null && ShiftSchedule::template($ctx->shopId(), $key) === null) {
                    throw ValidationException::field('shift_template', 'Choose one of the shop\'s shift times.');
                }
                $data['shift_template'] = $key;
            }
            try {
                $t->updateVersioned('users', $userId, $data, $version);
            } catch (PDOException $e) {
                if (DB::isDuplicateKey($e)) {
                    throw new ConflictException('Another staff member already uses this e-mail or phone.', 'USER_EXISTS');
                }
                throw $e;
            }
            $new = $t->findOrFail('users', $userId);
            AuditService::log($ctx, 'user.updated', 'user', $userId, $u, $new);
            return self::present($t, $new, true);
        });
    }

    public static function setStatus(AuthContext $ctx, int $userId, string $status, ?string $reason): array
    {
        $t = $ctx->tenant();
        $u = self::target($ctx, $userId);
        if ($userId === $ctx->userId) {
            throw new ConflictException('You cannot suspend or reactivate yourself.', 'SELF_ACTION');
        }
        return DB::transaction(static function () use ($ctx, $t, $userId, $status, $reason, $u): array {
            $from = $status === 'suspended' ? ['active', 'invited'] : ['suspended', 'disabled'];
            [$in, $p] = DB::inList($from, 'st');
            $n = $t->exec("UPDATE users SET status = :s, row_version = row_version + 1 WHERE shop_id = :shop_id AND id = :id AND status IN $in",
                ['s' => $status, 'id' => $userId] + $p);
            if ($n === 0) {
                throw new ConflictException('This staff member is already ' . $u['status'] . '.', 'STATE_CONFLICT');
            }
            $revoked = 0;
            if ($status === 'suspended') {
                $revoked = TokenService::revokeUserGrants($ctx->shopId, $userId, null, 'user_suspended');
            }
            AuditService::log($ctx, $status === 'suspended' ? 'user.suspended' : 'user.activated', 'user', $userId,
                ['status' => $u['status']], ['status' => $status, 'grants_revoked' => $revoked], $reason);
            return self::present($t, $t->findOrFail('users', $userId), true);
        });
    }

    public static function changeRole(AuthContext $ctx, int $userId, int $roleId, ?array $locationIds): array
    {
        $t = $ctx->tenant();
        $u = self::target($ctx, $userId);
        if ($userId === $ctx->userId) {
            throw new ConflictException('You cannot change your own role.', 'SELF_ACTION');
        }
        $role = self::role($t, $roleId);
        self::assertCanAssignRole($ctx, $role);
        $currentLocs = array_map('intval', $t->column('SELECT location_id FROM user_locations WHERE shop_id = :shop_id AND user_id = :u ORDER BY is_primary DESC', ['u' => $userId]));
        $locIds = $locationIds !== null ? self::checkLocations($ctx, $role, $locationIds)
            : ($role['location_scope'] === 'assigned' ? self::checkLocations($ctx, $role, $currentLocs) : $currentLocs);
        return DB::transaction(static function () use ($ctx, $t, $userId, $role, $u, $locIds, $locationIds): array {
            $oldRole = $t->one('SELECT name FROM roles WHERE id = :id AND (shop_id = :shop_id OR shop_id IS NULL)', ['id' => (int) $u['role_id']]);
            $t->updateVersioned('users', $userId, ['role_id' => (int) $role['id']], null);
            if ($locationIds !== null) {
                self::setLocationRows($t, $userId, $locIds);
            }
            // POS grants are bound to old permissions at the till; sign them out so they re-authenticate.
            $revoked = TokenService::revokeUserGrants($ctx->shopId, $userId, null, 'role_changed', 'pos');
            AuditService::log($ctx, 'user.role_changed', 'user', $userId, ['role' => $oldRole['name'] ?? null], ['role' => $role['name'], 'pos_grants_revoked' => $revoked]);
            return self::present($t, $t->findOrFail('users', $userId), true);
        });
    }

    public static function setLocations(AuthContext $ctx, int $userId, array $ids, ?int $primary): array
    {
        $t = $ctx->tenant();
        $u = self::target($ctx, $userId);
        $role = $t->one('SELECT * FROM roles WHERE id = :id AND (shop_id = :shop_id OR shop_id IS NULL)', ['id' => (int) $u['role_id']]);
        $ids = self::checkLocations($ctx, $role, $ids);
        if ($primary !== null && !in_array($primary, $ids, true)) {
            throw ValidationException::field('primary_location_id', 'The primary location must be one of the selected locations.');
        }
        return DB::transaction(static function () use ($ctx, $t, $userId, $ids, $primary): array {
            $old = array_map('intval', $t->column('SELECT location_id FROM user_locations WHERE shop_id = :shop_id AND user_id = :u', ['u' => $userId]));
            self::setLocationRows($t, $userId, $ids, $primary);
            $removed = array_diff($old, $ids);
            $revoked = 0;
            if ($removed) {
                $revoked = self::revokePosGrantsAt($t, $ctx->shopId, $userId, $removed);
            }
            AuditService::log($ctx, 'user.locations_changed', 'user', $userId, ['location_ids' => $old], ['location_ids' => $ids, 'pos_grants_revoked' => $revoked]);
            return self::present($t, $t->findOrFail('users', $userId), true);
        });
    }

    /** POS grants issued on tills located at any of $locationIds. */
    private static function revokePosGrantsAt(TenantRepository $t, int $shopId, int $userId, array $locationIds): int
    {
        [$in, $p] = DB::inList(array_values($locationIds), 'lc');
        $ids = $t->column("SELECT g.id FROM auth_grants g JOIN devices d ON d.id = g.device_id
                            WHERE g.shop_id = :shop_id AND g.user_id = :u AND g.client_type = 'pos' AND g.revoked_at IS NULL AND d.location_id IN $in",
            ['u' => $userId] + $p);
        foreach ($ids as $gid) {
            TokenService::revokeGrant((int) $gid, 'worker_transfer');
        }
        return count($ids);
    }

    /**
     * One-click worker transfer (spec 6): from their primary location (or from_location_id) to another.
     * If they also had the old branch's warehouse they get the new branch's warehouse.
     */
    public static function transfer(AuthContext $ctx, int $userId, int $toLocationId, ?int $fromLocationId, ?string $reason): array
    {
        $t = $ctx->tenant();
        $u = self::target($ctx, $userId);
        $to = $t->one('SELECT * FROM locations WHERE shop_id = :shop_id AND id = :id AND deleted_at IS NULL AND is_active = 1', ['id' => $toLocationId]);
        if ($to === null) {
            throw ValidationException::field('to_location_id', 'Pick an active branch or warehouse.');
        }
        return DB::transaction(static function () use ($ctx, $t, $userId, $to, $fromLocationId, $reason, $u): array {
            $rows = $t->all('SELECT location_id, is_primary FROM user_locations WHERE shop_id = :shop_id AND user_id = :u ORDER BY is_primary DESC', ['u' => $userId]);
            $current = array_map(static fn (array $r): int => (int) $r['location_id'], $rows);
            $from = $fromLocationId ?? ($current[0] ?? null);
            if ($from !== null && !in_array($from, $current, true)) {
                throw ValidationException::field('from_location_id', 'This staff member is not assigned there.');
            }
            if ($from === (int) $to['id']) {
                throw ValidationException::field('to_location_id', 'They already work there.');
            }
            if ($from !== null) {
                $ctx->requireLocation($from);
            }
            $remove = $from !== null ? [$from] : [];
            $add = [(int) $to['id']];
            if ($from !== null) {
                // Carry the branch warehouse along with the branch.
                $fromBranch = $t->value("SELECT b.id FROM branches b WHERE b.shop_id = :shop_id AND b.location_id = :l", ['l' => $from]);
                $toBranch = $to['type'] === 'branch' ? $t->value('SELECT id FROM branches WHERE shop_id = :shop_id AND location_id = :l', ['l' => (int) $to['id']]) : null;
                if ($fromBranch !== null) {
                    $fromWh = $t->value("SELECT id FROM locations WHERE shop_id = :shop_id AND type = 'branch_warehouse' AND branch_id = :b AND deleted_at IS NULL", ['b' => (int) $fromBranch]);
                    if ($fromWh !== null && in_array((int) $fromWh, $current, true)) {
                        $remove[] = (int) $fromWh;
                        if ($toBranch !== null) {
                            $toWh = $t->value("SELECT id FROM locations WHERE shop_id = :shop_id AND type = 'branch_warehouse' AND branch_id = :b AND deleted_at IS NULL AND is_active = 1", ['b' => (int) $toBranch]);
                            if ($toWh !== null) {
                                $add[] = (int) $toWh;
                            }
                        }
                    }
                }
            }
            $newSet = array_values(array_unique(array_merge(array_diff($current, $remove), $add)));
            foreach ($add as $lid) {
                $ctx->requireLocation($lid);
            }
            $wasPrimary = $from === null || (isset($rows[0]) && (int) $rows[0]['location_id'] === $from && (int) $rows[0]['is_primary'] === 1);
            $primary = $wasPrimary ? (int) $to['id'] : (int) ($rows[0]['location_id'] ?? $to['id']);
            self::setLocationRows($t, $userId, $newSet, $primary);
            $revoked = $remove ? self::revokePosGrantsAt($t, $ctx->shopId, $userId, $remove) : 0;
            $histId = $t->insert('user_transfer_history', [
                'user_id' => $userId, 'from_location_id' => $from, 'to_location_id' => (int) $to['id'],
                'transferred_by' => $ctx->userIdOrFail(), 'reason' => $reason, 'grants_revoked' => $revoked,
            ]);
            AuditService::log($ctx, 'user.transferred', 'user', $userId, ['location_ids' => $current],
                ['location_ids' => $newSet, 'to' => $to['name'], 'pos_grants_revoked' => $revoked], $reason);
            NotificationService::toUsers($ctx->shopId, [$userId], 'user.transferred', 'You have been moved to ' . $to['name'],
                $reason, 'user', $userId, '/dashboard', 'user_transfer:' . $histId);
            return self::present($t, $t->findOrFail('users', $userId), true) + ['grants_revoked' => $revoked];
        });
    }

    public static function resetPin(AuthContext $ctx, int $userId, ?string $pin): array
    {
        $t = $ctx->tenant();
        self::target($ctx, $userId);
        $cols = $pin !== null ? self::pinColumns($pin) : [
            'pin_hash' => null, 'pin_kdf_salt' => null, 'pin_kdf_hash' => null, 'pin_kdf_iterations' => null,
            'pin_set_at' => null, 'pin_failed_count' => 0, 'pin_locked_until' => null, 'pin_reset_required' => 0,
        ];
        return DB::transaction(static function () use ($ctx, $t, $userId, $cols, $pin): array {
            $t->updateVersioned('users', $userId, $cols, null);
            // Tills holding the old offline verifier must refresh it.
            $t->exec('UPDATE pin_verifiers_issued SET wiped_at = :n WHERE shop_id = :shop_id AND user_id = :u AND wiped_at IS NULL', ['n' => Clock::now(), 'u' => $userId]);
            AuditService::log($ctx, 'user.pin_reset', 'user', $userId, null, ['pin_set' => $pin !== null]);
            return self::present($t, $t->findOrFail('users', $userId), true);
        });
    }

    public static function resetMfa(AuthContext $ctx, int $userId): array
    {
        $t = $ctx->tenant();
        self::target($ctx, $userId);
        if ($userId === $ctx->userId) {
            throw new ConflictException('Use Security settings to change your own authenticator.', 'SELF_ACTION');
        }
        return DB::transaction(static function () use ($ctx, $t, $userId): array {
            DB::exec('DELETE FROM mfa_secrets WHERE user_id = :u', ['u' => $userId]);
            DB::exec('DELETE FROM mfa_backup_codes WHERE user_id = :u', ['u' => $userId]);
            $t->updateVersioned('users', $userId, ['mfa_enabled' => 0], null);
            $revoked = TokenService::revokeUserGrants($ctx->shopId, $userId, null, 'mfa_reset');
            AuditService::log($ctx, 'user.mfa_reset', 'user', $userId, null, ['grants_revoked' => $revoked]);
            return self::present($t, $t->findOrFail('users', $userId), true);
        });
    }
}
