<?php
/**
 * Branches and warehouses on the unified `locations` model (ADR §1).
 * A branch = locations(type=branch) + branches row (1-to-1).
 * A branch warehouse = locations(type=branch_warehouse, branch_id = branches.id).
 * Exactly one main warehouse per shop (created at registration; never deactivated).
 */

declare(strict_types=1);

final class LocationService
{
    public static function present(TenantRepository $t, array $loc): array
    {
        $id = (int) $loc['id'];
        $stock = $t->one('SELECT COALESCE(SUM(qty),0) units, COUNT(CASE WHEN qty > 0 THEN 1 END) products,
                                 COUNT(CASE WHEN qty <= reorder_level AND reorder_level > 0 THEN 1 END) low
                            FROM product_stock WHERE shop_id = :shop_id AND location_id = :l', ['l' => $id]);
        $manager = null;
        if ($loc['manager_user_id'] !== null) {
            $m = $t->one('SELECT id, name, staff_no FROM users WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $loc['manager_user_id']]);
            $manager = $m ? ['id' => (int) $m['id'], 'name' => $m['name'], 'staff_no' => $m['staff_no']] : null;
        }
        $out = [
            'id'          => $id,
            'type'        => $loc['type'],
            'name'        => $loc['name'],
            'code'        => $loc['code'],
            'branch_id'   => $loc['branch_id'] !== null ? (int) $loc['branch_id'] : null,
            'phone'       => $loc['phone'],
            'address'     => $loc['address'],
            'city'        => $loc['city'],
            'manager'     => $manager,
            'is_active'   => (bool) $loc['is_active'],
            'row_version' => (int) $loc['row_version'],
            'created_at'  => Clock::iso($loc['created_at']),
            'stock'       => [
                'units'     => Money::milliToQty(Money::qtyToMilli((string) $stock['units'])),
                'products'  => (int) $stock['products'],
                'low_stock' => (int) $stock['low'],
            ],
            'staff_count' => (int) $t->value("SELECT COUNT(DISTINCT ul.user_id) FROM user_locations ul JOIN users u ON u.id = ul.user_id
                                               WHERE ul.shop_id = :shop_id AND ul.location_id = :l AND u.status = 'active' AND u.deleted_at IS NULL", ['l' => $id]),
        ];
        if ($loc['type'] === 'branch') {
            $b = $t->one('SELECT * FROM branches WHERE shop_id = :shop_id AND location_id = :l', ['l' => $id]);
            if ($b) {
                $out['branch'] = [
                    'id'             => (int) $b['id'],
                    'region'         => $b['region'],
                    'email'          => $b['email'],
                    'receipt_header' => $b['receipt_header'],
                    'receipt_footer' => $b['receipt_footer'],
                    'opening_time'   => $b['opening_time'] !== null ? substr($b['opening_time'], 0, 5) : null,
                    'closing_time'   => $b['closing_time'] !== null ? substr($b['closing_time'], 0, 5) : null,
                    'row_version'    => (int) $b['row_version'],
                ];
                $wh = $t->one("SELECT id, name, code FROM locations WHERE shop_id = :shop_id AND type = 'branch_warehouse' AND branch_id = :b AND deleted_at IS NULL",
                    ['b' => (int) $b['id']]);
                $out['warehouse'] = $wh ? ['id' => (int) $wh['id'], 'name' => $wh['name'], 'code' => $wh['code']] : null;
                $out['devices'] = (int) $t->value("SELECT COUNT(*) FROM devices WHERE shop_id = :shop_id AND location_id = :l AND status = 'active'", ['l' => $id]);
            }
        }
        if ($loc['type'] === 'branch_warehouse' && $loc['branch_id'] !== null) {
            $bl = $t->one('SELECT b.location_id, b.name FROM branches b WHERE b.shop_id = :shop_id AND b.id = :b', ['b' => (int) $loc['branch_id']]);
            $out['parent_branch'] = $bl ? ['location_id' => (int) $bl['location_id'], 'name' => $bl['name']] : null;
        }
        return $out;
    }

    /** "BR-ACC-002" style code, unique in the shop. */
    public static function generateCode(TenantRepository $t, string $prefix, string $basis): string
    {
        $letters = strtoupper(preg_replace('/[^A-Za-z]/', '', $basis) ?? '');
        $abbr = str_pad(substr($letters, 0, 3), 3, 'X');
        for ($n = 1; $n < 1000; $n++) {
            $code = $prefix . '-' . $abbr . '-' . str_pad((string) $n, 3, '0', STR_PAD_LEFT);
            if ($t->value('SELECT id FROM locations WHERE shop_id = :shop_id AND code = :c', ['c' => $code]) === null) {
                return $code;
            }
        }
        return $prefix . '-' . $abbr . '-' . strtoupper(bin2hex(random_bytes(3)));
    }

    public static function assertCodeFree(TenantRepository $t, string $code, ?int $exceptId = null): void
    {
        $id = $t->value('SELECT id FROM locations WHERE shop_id = :shop_id AND code = :c', ['c' => $code]);
        if ($id !== null && (int) $id !== $exceptId) {
            throw ValidationException::field('code', 'This code is already used by another location.');
        }
    }

    public static function assertManager(TenantRepository $t, ?int $userId): void
    {
        if ($userId === null) {
            return;
        }
        if ($t->value("SELECT id FROM users WHERE shop_id = :shop_id AND id = :id AND deleted_at IS NULL AND status IN ('active','invited')", ['id' => $userId]) === null) {
            throw ValidationException::field('manager_user_id', 'Pick an active staff member.');
        }
    }

    /** Give the manager access to the location (live scope). */
    public static function attachManager(TenantRepository $t, ?int $userId, int $locationId): void
    {
        if ($userId !== null) {
            $t->insert('user_locations', ['user_id' => $userId, 'location_id' => $locationId, 'is_primary' => 0], true);
        }
    }

    public static function createBranch(AuthContext $ctx, array $in): array
    {
        $t = $ctx->tenant();
        if (!empty($in['create_warehouse'])) {
            if (!$ctx->hasFeature('multi_warehouse')) {
                throw new ForbiddenException('Your plan does not include branch warehouses. Untick "also create a warehouse" or upgrade.', 'FEATURE_NOT_IN_PLAN', ['feature' => 'multi_warehouse']);
            }
            $usage = PlanLimitMiddleware::usage($ctx->shopId, (int) ($ctx->subscription['plan_id'] ?? 0));
            if ($usage['warehouses']['max'] !== null && $usage['warehouses']['used'] >= $usage['warehouses']['max']) {
                throw new ForbiddenException("Your plan allows {$usage['warehouses']['max']} warehouses. Untick \"also create a warehouse\" or upgrade.", 'PLAN_LIMIT_REACHED',
                    ['limit' => 'warehouses'] + $usage['warehouses']);
            }
        }
        return DB::transaction(static function () use ($ctx, $t, $in): array {
            $code = $in['code'] ?? self::generateCode($t, 'BR', $in['city'] ?? $in['name']);
            self::assertCodeFree($t, $code);
            self::assertManager($t, $in['manager_user_id']);
            $locId = $t->insert('locations', [
                'type' => 'branch', 'name' => $in['name'], 'code' => $code, 'phone' => $in['phone'],
                'address' => $in['address'], 'city' => $in['city'], 'manager_user_id' => $in['manager_user_id'],
            ]);
            $branchId = $t->insert('branches', [
                'location_id' => $locId, 'name' => $in['name'], 'city' => $in['city'], 'region' => $in['region'],
                'phone' => $in['phone'], 'email' => $in['email'], 'manager_user_id' => $in['manager_user_id'],
                'receipt_header' => $in['receipt_header'], 'receipt_footer' => $in['receipt_footer'],
                'opening_time' => $in['opening_time'], 'closing_time' => $in['closing_time'],
            ]);
            self::attachManager($t, $in['manager_user_id'], $locId);
            $whLocId = null;
            if (!empty($in['create_warehouse'])) {
                $whLocId = $t->insert('locations', [
                    'type' => 'branch_warehouse', 'name' => $in['name'] . ' Warehouse',
                    'code' => self::generateCode($t, 'WH', $in['city'] ?? $in['name']), 'branch_id' => $branchId,
                    'phone' => $in['phone'], 'address' => $in['address'], 'city' => $in['city'], 'manager_user_id' => $in['manager_user_id'],
                ]);
                self::attachManager($t, $in['manager_user_id'], $whLocId);
            }
            AuditService::log($ctx, 'branch.created', 'location', $locId, null,
                ['name' => $in['name'], 'code' => $code, 'branch_id' => $branchId, 'warehouse_location_id' => $whLocId]);
            return self::present($t, $t->findOrFail('locations', $locId));
        });
    }

    public static function createWarehouse(AuthContext $ctx, array $in): array
    {
        $t = $ctx->tenant();
        return DB::transaction(static function () use ($ctx, $t, $in): array {
            $branchRow = $t->one('SELECT b.id, b.location_id, b.name FROM branches b JOIN locations l ON l.id = b.location_id
                                   WHERE b.shop_id = :shop_id AND b.location_id = :l AND b.deleted_at IS NULL AND l.is_active = 1',
                ['l' => (int) $in['branch_location_id']]);
            if ($branchRow === null) {
                throw ValidationException::field('branch_location_id', 'Pick an active branch.');
            }
            $ctx->requireLocation((int) $branchRow['location_id']);
            if ($t->value("SELECT id FROM locations WHERE shop_id = :shop_id AND type = 'branch_warehouse' AND branch_id = :b AND deleted_at IS NULL AND is_active = 1",
                    ['b' => (int) $branchRow['id']]) !== null) {
                throw new ConflictException($branchRow['name'] . ' already has a warehouse.', 'BRANCH_HAS_WAREHOUSE');
            }
            $code = $in['code'] ?? self::generateCode($t, 'WH', $in['city'] ?? $in['name']);
            self::assertCodeFree($t, $code);
            self::assertManager($t, $in['manager_user_id']);
            $id = $t->insert('locations', [
                'type' => 'branch_warehouse', 'name' => $in['name'], 'code' => $code, 'branch_id' => (int) $branchRow['id'],
                'phone' => $in['phone'], 'address' => $in['address'], 'city' => $in['city'], 'manager_user_id' => $in['manager_user_id'],
            ]);
            self::attachManager($t, $in['manager_user_id'], $id);
            AuditService::log($ctx, 'warehouse.created', 'location', $id, null, ['name' => $in['name'], 'code' => $code, 'branch_id' => (int) $branchRow['id']]);
            return self::present($t, $t->findOrFail('locations', $id));
        });
    }

    /** Shared location fields update (+ branch fields for branches). */
    public static function update(AuthContext $ctx, int $locationId, array $in, ?int $expectedVersion): array
    {
        $t = $ctx->tenant();
        return DB::transaction(static function () use ($ctx, $t, $locationId, $in, $expectedVersion): array {
            $loc = $t->findOrFail('locations', $locationId, 'Location');
            $ctx->requireLocation($locationId);
            if (array_key_exists('code', $in) && $in['code'] !== null) {
                self::assertCodeFree($t, $in['code'], $locationId);
            }
            if (array_key_exists('manager_user_id', $in)) {
                self::assertManager($t, $in['manager_user_id']);
            }
            $locData = array_intersect_key($in, array_flip(['name', 'code', 'phone', 'address', 'city', 'manager_user_id']));
            if (isset($locData['code']) && $locData['code'] === null) {
                unset($locData['code']);
            }
            if (isset($locData['name']) && $locData['name'] === null) {
                unset($locData['name']);
            }
            $t->updateVersioned('locations', $locationId, $locData, $expectedVersion);
            if (array_key_exists('manager_user_id', $in)) {
                self::attachManager($t, $in['manager_user_id'], $locationId);
            }
            if ($loc['type'] === 'branch') {
                $b = $t->one('SELECT id FROM branches WHERE shop_id = :shop_id AND location_id = :l', ['l' => $locationId]);
                $bData = array_intersect_key($in, array_flip(['name', 'city', 'region', 'phone', 'email', 'manager_user_id',
                    'receipt_header', 'receipt_footer', 'opening_time', 'closing_time']));
                if (isset($bData['name']) && $bData['name'] === null) {
                    unset($bData['name']);
                }
                if ($b && $bData) {
                    $t->updateVersioned('branches', (int) $b['id'], $bData, null);
                }
            }
            $new = $t->findOrFail('locations', $locationId);
            AuditService::log($ctx, 'location.updated', 'location', $locationId, $loc, $new);
            return self::present($t, $new);
        });
    }

    public static function setActive(AuthContext $ctx, int $locationId, bool $active, ?string $reason): array
    {
        $t = $ctx->tenant();
        return DB::transaction(static function () use ($ctx, $t, $locationId, $active, $reason): array {
            $loc = $t->findOrFail('locations', $locationId, 'Location');
            if (!$active) {
                if ($loc['type'] === 'main_warehouse') {
                    throw new ConflictException('The main warehouse cannot be deactivated.', 'MAIN_WAREHOUSE');
                }
                $units = (string) $t->value('SELECT COALESCE(SUM(qty),0) FROM product_stock WHERE shop_id = :shop_id AND location_id = :l AND qty <> 0', ['l' => $locationId]);
                if (Money::qtyToMilli($units) !== 0) {
                    throw new ConflictException('Move or adjust the stock at this location to zero first (' . Money::milliToQty(Money::qtyToMilli($units)) . ' units left).', 'LOCATION_HAS_STOCK');
                }
                $open = (int) $t->value("SELECT COUNT(*) FROM stock_transfers WHERE shop_id = :shop_id AND status IN ('draft','pending','approved','partially_approved','in_transit')
                                          AND (from_location_id = :l OR to_location_id = :l2)", ['l' => $locationId, 'l2' => $locationId]);
                if ($open > 0) {
                    throw new ConflictException("Finish or cancel the $open open transfer(s) for this location first.", 'LOCATION_HAS_TRANSFERS');
                }
            } else {
                $usage = PlanLimitMiddleware::usage($ctx->shopId, (int) ($ctx->subscription['plan_id'] ?? 0));
                $kind = $loc['type'] === 'branch' ? 'branches' : 'warehouses';
                if ($usage[$kind]['max'] !== null && $usage[$kind]['used'] >= $usage[$kind]['max']) {
                    throw new ForbiddenException("Your plan allows {$usage[$kind]['max']} $kind. Upgrade your plan to add more.", 'PLAN_LIMIT_REACHED');
                }
            }
            $t->updateVersioned('locations', $locationId, ['is_active' => $active ? 1 : 0], null);
            $t->exec('UPDATE branches SET is_active = :a WHERE shop_id = :shop_id AND location_id = :l', ['a' => $active ? 1 : 0, 'l' => $locationId]);
            if (!$active) {
                foreach ($t->column("SELECT id FROM devices WHERE shop_id = :shop_id AND location_id = :l AND status <> 'revoked'", ['l' => $locationId]) as $devId) {
                    TokenService::revokeDevice((int) $devId, 'location_deactivated');
                    $t->exec("UPDATE devices SET status = 'revoked' WHERE shop_id = :shop_id AND id = :id", ['id' => (int) $devId]);
                }
            }
            AuditService::log($ctx, $active ? 'location.activated' : 'location.deactivated', 'location', $locationId,
                ['is_active' => (bool) $loc['is_active']], ['is_active' => $active], $reason);
            return self::present($t, $t->findOrFail('locations', $locationId));
        });
    }
}
