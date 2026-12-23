<?php
/**
 * Demo data: grow the smaller demo shops to 6 branches + 6 branch warehouses each, the way a
 * real shop owner would, through the same services the API uses (run as the shop owner):
 *
 *   1. upgrade the subscription to Enterprise (mock gateway checkout → pay),
 *   2. create each new branch with its own warehouse (POST /v1/branches, create_warehouse),
 *   3. stock it from the main warehouse with push transfers (create → approve/dispatch → receive).
 *      Branches are only ever filled by warehouse → branch transfers (counter sales reduce branch
 *      stock; wholesale reduces warehouse stock).
 *
 *   php tools/grow_demo_locations.php
 *
 * Safe to run again: branches that already exist (by name) are skipped.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(1);
}

/** slug => [owner e-mail, brand used in branch names, region, [new branch towns]] */
$plan = [
    'kumasi-fresh-mart'       => ['owner@kumasi-fresh-mart.test', 'Kumasi Fresh Mart', 'Ashanti', [
        ['Bantama', 'Bantama High Street', '233322001401'], ['Suame', 'Suame Magazine Road', '233322001402'], ['Ejisu', 'Ejisu–Kumasi Road, near the market', '233322001403']]],
    'tamale-hardware'         => ['owner@tamale-hardware.test', 'Tamale Hardware Centre', 'Northern', [
        ['Savelugu', 'Savelugu main road, opposite the lorry station', '233372001401'], ['Walewale', 'Walewale market square', '233372001402'], ['Damongo', 'Damongo–Sawla Road', '233372001403']]],
    'koforidua-agro-supplies' => ['owner@koforidua-agro-supplies.test', 'Koforidua Agro Supplies', 'Eastern', [
        ['Akim Oda', 'Oda central market road', '233342001401'], ['Somanya', 'Somanya–Kpong Road', '233342001402'], ['Mpraeso', 'Mpraeso township, near the district office', '233342001403']]],
];

/** The shop owner's context, built like AuthMiddleware does for a signed-in owner. */
function ownerContext(int $shopId): AuthContext
{
    $r = DB::one('SELECT s.id, s.slug, s.name, s.status, s.sku_prefix, s.catalog_version, s.brand_color, s.logo_path, s.owner_user_id,
                         u.name AS user_name, u.staff_no, u.role_id, ro.location_scope,
                         sub.id AS sub_id, sub.plan_id, sub.status AS sub_status, sub.trial_ends_at, sub.current_period_end, sub.grace_ends_at, sub.billing_cycle
                    FROM shops s JOIN users u ON u.id = s.owner_user_id JOIN roles ro ON ro.id = u.role_id
               LEFT JOIN subscriptions sub ON sub.shop_id = s.id
                   WHERE s.id = :s ORDER BY sub.id DESC LIMIT 1', ['s' => $shopId]);
    $ctx = new AuthContext();
    $ctx->type = 'user';
    $ctx->clientType = 'backoffice';
    $ctx->shopId = $shopId;
    $ctx->userId = (int) $r['owner_user_id'];
    $ctx->roleId = (int) $r['role_id'];
    $ctx->isOwner = true;
    $ctx->locationScope = 'all';
    $ctx->userName = (string) $r['user_name'];
    $ctx->staffNo = $r['staff_no'];
    $ctx->shop = ['id' => $shopId, 'slug' => $r['slug'], 'name' => $r['name'], 'status' => $r['status'], 'sku_prefix' => $r['sku_prefix'],
        'catalog_version' => (int) $r['catalog_version'], 'brand_color' => $r['brand_color'], 'logo_path' => $r['logo_path'], 'owner_user_id' => (int) $r['owner_user_id']];
    $ctx->subscription = $r['sub_id'] === null ? [] : ['id' => (int) $r['sub_id'], 'plan_id' => (int) $r['plan_id'], 'status' => $r['sub_status'],
        'trial_ends_at' => $r['trial_ends_at'], 'current_period_end' => $r['current_period_end'], 'grace_ends_at' => $r['grace_ends_at'], 'billing_cycle' => $r['billing_cycle']];
    $ctx->setPermissions(AuthService::loadPermissions($ctx->roleId, true));
    $ctx->setLocationIds(null);
    return $ctx;
}

foreach ($plan as $slug => [$email, $brand, $region, $towns]) {
    $shopId = (int) DB::value('SELECT id FROM shops WHERE slug = :s', ['s' => $slug]);
    if ($shopId === 0) {
        echo "skip $slug (not found)\n";
        continue;
    }
    echo "== $slug\n";
    $ctx = ownerContext($shopId);

    // ---------------------------------------------------------------- 1. upgrade to Enterprise
    $enterprise = (int) DB::value("SELECT id FROM plans WHERE code = 'enterprise'");
    if ((int) ($ctx->subscription['plan_id'] ?? 0) !== $enterprise) {
        $phone = (string) (DB::value('SELECT phone FROM users WHERE id = :u', ['u' => $ctx->userId]) ?: '233244000000');
        [$p] = BillingService::checkout($ctx, $enterprise, 'monthly', 'momo', 'mtn', $phone, $email);
        BillingService::markPaid((int) $p['id'], 'MOCKTXN-' . strtoupper(bin2hex(random_bytes(5))), ['status' => 'success', 'test' => true]);
        BillingService::activate((int) $p['id'], 'user', $ctx->userId);
        echo "  upgraded to Enterprise (payment {$p['reference']})\n";
        $ctx = ownerContext($shopId);
    }

    $mainWh = (int) DB::value("SELECT id FROM locations WHERE shop_id = :s AND type = 'main_warehouse' AND deleted_at IS NULL ORDER BY id LIMIT 1", ['s' => $shopId]);
    $products = DB::all('SELECT ps.product_id FROM product_stock ps JOIN products p ON p.id = ps.product_id
                          WHERE ps.shop_id = :s AND ps.location_id = :l AND ps.qty >= 20 AND p.status = \'active\' AND p.deleted_at IS NULL
                          ORDER BY ps.qty DESC LIMIT 12', ['s' => $shopId, 'l' => $mainWh]);

    foreach ($towns as [$town, $address, $phone]) {
        $name = "$brand — $town";
        if (DB::value('SELECT id FROM locations WHERE shop_id = :s AND name = :n AND deleted_at IS NULL', ['s' => $shopId, 'n' => $name]) !== null) {
            echo "  exists: $name\n";
            continue;
        }
        // ------------------------------------------------------------ 2. branch + its warehouse
        $branch = LocationService::createBranch($ctx, ['name' => $name, 'code' => null, 'city' => $town, 'region' => $region, 'phone' => $phone,
            'email' => null, 'address' => $address, 'manager_user_id' => null, 'receipt_header' => null, 'receipt_footer' => null,
            'opening_time' => '07:30', 'closing_time' => '20:00', 'create_warehouse' => true]);
        $branchLoc = (int) $branch['id'];
        $whLoc = (int) DB::value("SELECT l.id FROM locations l JOIN branches b ON b.id = l.branch_id WHERE l.shop_id = :s AND b.location_id = :b AND l.type = 'branch_warehouse'",
            ['s' => $shopId, 'b' => $branchLoc]);
        DB::exec('UPDATE locations SET name = :n WHERE id = :id AND shop_id = :s', ['n' => "$town Store Room", 'id' => $whLoc, 's' => $shopId]);
        echo "  branch: $name (+ $town Store Room)\n";

        // ------------------------------------------------------------ 3. stock by transfer
        foreach ([[$branchLoc, 0.10, 'branch'], [$whLoc, 0.06, 'store room']] as [$to, $share, $label]) {
            $items = [];
            foreach ($products as $p) {
                $avail = (float) DB::value('SELECT qty FROM product_stock WHERE shop_id = :s AND product_id = :p AND location_id = :l',
                    ['s' => $shopId, 'p' => (int) $p['product_id'], 'l' => $mainWh]);
                $q = (int) floor(min($avail * $share, 40));
                if ($q >= 2) {
                    $items[] = ['product_id' => (int) $p['product_id'], 'qty' => (string) $q];
                }
            }
            if (!$items) {
                continue;
            }
            $tr = TransferService::create($ctx, ['from_location_id' => $mainWh, 'to_location_id' => $to, 'direction' => 'push', 'reason' => 'replenishment',
                'notes' => "Opening stock for the new $label", 'items' => $items, 'submit' => true, 'client_uuid' => Uuid::v4()]);
            $id = (int) $tr['id'];
            for ($i = 0; $i < 5 && !in_array($tr['status'] ?? '', ['received', 'completed'], true); $i++) {
                $tr = match ($tr['status'] ?? '') {
                    'draft' => TransferService::submit($ctx, $id),
                    'requested', 'pending_approval', 'submitted' => TransferService::approve($ctx, $id, null, null),
                    'approved' => TransferService::dispatch($ctx, $id, null, null),
                    'in_transit', 'dispatched' => TransferService::receive($ctx, $id, null, null),
                    default => throw new RuntimeException("Transfer $id stuck at {$tr['status']}"),
                };
            }
            echo "    transfer #$id (" . count($items) . " products) → {$tr['status']}\n";
        }
    }
    $counts = DB::all('SELECT type, COUNT(*) n FROM locations WHERE shop_id = :s AND deleted_at IS NULL GROUP BY type', ['s' => $shopId]);
    echo '  now: ' . implode(', ', array_map(static fn ($x) => $x['type'] . ' ' . $x['n'], $counts)) . "\n";
}
echo "Done.\n";
