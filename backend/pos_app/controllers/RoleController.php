<?php
/** Roles and permissions. System roles can be re-permissioned but not renamed or deleted; the owner role is fixed. */

declare(strict_types=1);

final class RoleController extends Controller
{
    private function present(TenantRepository $t, array $r): array
    {
        $perms = $t->column('SELECT p.perm_key FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id
                              WHERE rp.shop_id = :shop_id AND rp.role_id = :r ORDER BY p.perm_key', ['r' => (int) $r['id']]);
        if ((int) $r['is_owner'] === 1) {
            $perms = DB::column('SELECT perm_key FROM permissions ORDER BY perm_key');
        }
        return [
            'id' => (int) $r['id'], 'name' => $r['name'], 'description' => $r['description'],
            'is_system' => (bool) $r['is_system'], 'is_owner' => (bool) $r['is_owner'], 'location_scope' => $r['location_scope'],
            'permissions' => $perms,
            'user_count' => (int) $t->value('SELECT COUNT(*) FROM users WHERE shop_id = :shop_id AND role_id = :r AND deleted_at IS NULL', ['r' => (int) $r['id']]),
            'row_version' => (int) $r['row_version'],
        ];
    }

    public function index(Request $req): Response
    {
        $t = $this->tenant($req);
        $rows = $t->all('SELECT * FROM roles WHERE shop_id = :shop_id AND deleted_at IS NULL ORDER BY is_owner DESC, is_system DESC, name');
        return $this->ok(array_map(fn (array $r): array => $this->present($t, $r), $rows));
    }

    public function show(Request $req): Response
    {
        $t = $this->tenant($req);
        return $this->ok($this->present($t, $t->findOrFail('roles', $req->paramInt('id'), 'Role')));
    }

    public function permissions(Request $req): Response
    {
        $rows = DB::all('SELECT perm_key, module, description FROM permissions ORDER BY module, perm_key');
        $grouped = [];
        foreach ($rows as $p) {
            $grouped[$p['module']][] = ['key' => $p['perm_key'], 'description' => $p['description']];
        }
        return $this->ok($grouped);
    }

    public function store(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $in = $this->validate($req, [
            'name' => 'required|string|min:2|max:64', 'description' => 'nullable|string|max:255',
            'location_scope' => 'required|string|in:all,assigned', 'permissions' => 'required|list|max:200',
        ]);
        $ids = $this->permissionIds($ctx, $in['permissions']);
        $id = DB::transaction(function () use ($ctx, $t, $in, $ids): int {
            try {
                $id = $t->insert('roles', ['name' => $in['name'], 'description' => $in['description'], 'location_scope' => $in['location_scope']]);
            } catch (PDOException $e) {
                if (DB::isDuplicateKey($e)) {
                    throw ValidationException::field('name', 'A role with this name already exists.');
                }
                throw $e;
            }
            foreach ($ids as $pid) {
                $t->insert('role_permissions', ['role_id' => $id, 'permission_id' => $pid]);
            }
            AuditService::log($ctx, 'role.created', 'role', $id, null, ['name' => $in['name'], 'permissions' => $in['permissions']]);
            return $id;
        });
        return $this->created($req, $this->present($t, $t->findOrFail('roles', $id)), 'role', $id, 'Role created');
    }

    public function update(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $id = $req->paramInt('id');
        $role = $t->findOrFail('roles', $id, 'Role');
        $in = $this->validate($req, [
            'name' => 'sometimes|string|min:2|max:64', 'description' => 'sometimes|nullable|string|max:255',
            'location_scope' => 'sometimes|string|in:all,assigned',
        ]);
        if ((int) $role['is_system'] === 1 && (isset($in['name']) || isset($in['location_scope']))) {
            throw new ConflictException('Built-in roles cannot be renamed or re-scoped. Create a new role instead.', 'SYSTEM_ROLE');
        }
        DB::transaction(function () use ($ctx, $t, $id, $in, $role, $req): void {
            try {
                $t->updateVersioned('roles', $id, $in, $req->ifMatchVersion());
            } catch (PDOException $e) {
                if (DB::isDuplicateKey($e)) {
                    throw ValidationException::field('name', 'A role with this name already exists.');
                }
                throw $e;
            }
            AuditService::log($ctx, 'role.updated', 'role', $id, $role, $t->findOrFail('roles', $id));
        });
        return $this->ok($this->present($t, $t->findOrFail('roles', $id)), 'Role saved');
    }

    public function destroy(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $id = $req->paramInt('id');
        $role = $t->findOrFail('roles', $id, 'Role');
        if ((int) $role['is_system'] === 1) {
            throw new ConflictException('Built-in roles cannot be deleted.', 'SYSTEM_ROLE');
        }
        $n = (int) $t->value('SELECT COUNT(*) FROM users WHERE shop_id = :shop_id AND role_id = :r AND deleted_at IS NULL', ['r' => $id]);
        if ($n > 0) {
            throw new ConflictException("Move the $n staff member(s) with this role to another role first.", 'ROLE_IN_USE');
        }
        DB::transaction(function () use ($ctx, $t, $id, $role): void {
            $t->exec('UPDATE roles SET deleted_at = :n, name = CONCAT(LEFT(name, 40), \' (deleted \', id, \')\') WHERE shop_id = :shop_id AND id = :id', ['n' => Clock::now(), 'id' => $id]);
            AuditService::log($ctx, 'role.deleted', 'role', $id, ['name' => $role['name']], null);
        });
        return $this->ok(null, 'Role deleted');
    }

    public function setPermissions(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $id = $req->paramInt('id');
        $role = $t->findOrFail('roles', $id, 'Role');
        if ((int) $role['is_owner'] === 1) {
            throw new ConflictException('The owner role always has every permission.', 'OWNER_ROLE');
        }
        if ($ctx->roleId === $id) {
            throw new ConflictException('You cannot change the permissions of your own role.', 'SELF_ACTION');
        }
        $in = $this->validate($req, ['permissions' => 'required|list|max:200']);
        $ids = $this->permissionIds($ctx, $in['permissions']);
        DB::transaction(function () use ($ctx, $t, $id, $ids, $in): void {
            $old = $t->column('SELECT p.perm_key FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.shop_id = :shop_id AND rp.role_id = :r', ['r' => $id]);
            $t->exec('DELETE FROM role_permissions WHERE shop_id = :shop_id AND role_id = :r', ['r' => $id]);
            foreach ($ids as $pid) {
                $t->insert('role_permissions', ['role_id' => $id, 'permission_id' => $pid]);
            }
            $t->exec('UPDATE roles SET row_version = row_version + 1 WHERE shop_id = :shop_id AND id = :id', ['id' => $id]);
            sort($old);
            $new = $in['permissions'];
            sort($new);
            AuditService::log($ctx, 'role.permissions_changed', 'role', $id,
                ['removed' => array_values(array_diff($old, $new))], ['added' => array_values(array_diff($new, $old))]);
        });
        return $this->ok($this->present($t, $t->findOrFail('roles', $id)), 'Permissions saved');
    }

    /** @return int[] */
    private function permissionIds(AuthContext $ctx, array $keys): array
    {
        $keys = array_values(array_unique(array_filter($keys, 'is_string')));
        if (!$keys) {
            return [];
        }
        [$in, $p] = DB::inList($keys, 'k');
        $rows = DB::all("SELECT id, perm_key FROM permissions WHERE perm_key IN $in", $p);
        $found = array_column($rows, 'perm_key');
        $unknown = array_diff($keys, $found);
        if ($unknown) {
            throw ValidationException::field('permissions', 'Unknown permission(s): ' . implode(', ', $unknown));
        }
        if (!$ctx->isOwner) {
            $extra = array_diff($found, $ctx->permissions());
            if ($extra) {
                throw new ForbiddenException('You cannot grant permissions you do not have yourself.', 'ROLE_ESCALATION', ['permissions' => array_values($extra)]);
            }
        }
        return array_map('intval', array_column($rows, 'id'));
    }
}
