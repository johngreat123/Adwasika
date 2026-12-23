<?php
/**
 * Demo data for presentations and development: fills Melcom Demo with 30 days of realistic
 * trading so the dashboard, charts, branch cards, stock and reports are full, and adds a few
 * extra shops so the Super Admin console has something to manage.
 *
 *   php pos_app/tools/seed_demo.php            (run once after importing database/database.sql)
 *   php pos_app/tools/seed_demo.php --days=60  (more history)
 *
 * Everything is written through the same tables the app uses (sales, sale_items, sale_taxes,
 * sale_payments, stock_movements, product_stock, daily_sales_summary), so stock ledgers
 * reconcile. It refuses to run twice. Do NOT run it on a production database.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}
$opts = getopt('', ['days::', 'shop::']);
$days = max(7, min(120, (int) ($opts['days'] ?? 30)));
$shopId = (int) ($opts['shop'] ?? 1);

if (Config::get('app.env') === 'production') {
    fwrite(STDERR, "Refusing to seed demo data in production.\n");
    exit(1);
}
if (DB::value("SELECT next_value FROM shop_sequences WHERE shop_id = :s AND seq_name = 'demo_seeded'", ['s' => $shopId]) !== null) {
    fwrite(STDERR, "Demo data is already loaded for shop $shopId. Re-import database/database.sql to start again.\n");
    exit(1);
}

mt_srand(20261218);
$pick = static fn (array $a) => $a[mt_rand(0, count($a) - 1)];
$money = static fn (float $v): string => number_format(round($v, 2), 2, '.', '');
$now = new DateTimeImmutable('now', new DateTimeZone('Africa/Accra'));
$pw = (string) DB::value('SELECT password_hash FROM users WHERE shop_id = :s ORDER BY id LIMIT 1', ['s' => $shopId]);

echo "Seeding demo data for shop $shopId ($days days)…\n";

/* ------------------------------------------------------------------ plan + branch network */
// Melcom grows from 2 to 7 branches (each with its own branch warehouse) so it needs the Enterprise plan.
DB::transaction(static function () use ($shopId, $now): void {
    $sub = DB::one('SELECT id, plan_id, status FROM subscriptions WHERE shop_id = :s ORDER BY id DESC LIMIT 1', ['s' => $shopId]);
    if ($sub === null) {
        return;
    }
    $start = $now->format('Y-m-d H:i:s');
    $end = $now->modify('+1 month')->format('Y-m-d H:i:s');
    $amount = (string) DB::value('SELECT price_monthly FROM plans WHERE id = 3');
    DB::exec("UPDATE subscriptions SET plan_id = 3, status = 'active', billing_cycle = 'monthly', trial_ends_at = NULL,
              current_period_start = :a, current_period_end = :b, grace_ends_at = :g WHERE id = :id",
        ['a' => $start, 'b' => $end, 'g' => $now->modify('+1 month +3 days')->format('Y-m-d H:i:s'), 'id' => $sub['id']]);
    DB::insert('payments', ['shop_id' => $shopId, 'subscription_id' => (int) $sub['id'], 'plan_id' => 3, 'billing_cycle' => 'monthly',
        'reference' => 'MOCK-DEMO-UPG-' . str_pad((string) $shopId, 6, '0', STR_PAD_LEFT), 'gateway' => 'mock', 'channel' => 'momo', 'momo_network' => 'mtn',
        'payer_phone' => '233244000001', 'amount' => $amount, 'currency' => 'GHS', 'status' => 'paid', 'gateway_transaction_id' => 'MOCKTXN-DEMO-UPG-' . $shopId,
        'gateway_response' => json_encode(['status' => 'success', 'note' => 'demo upgrade']), 'period_start' => $start, 'period_end' => $end,
        'initiated_by' => 1, 'paid_at' => $start, 'verified_at' => $start, 'activated_at' => $start]);
    DB::insert('subscription_events', ['shop_id' => $shopId, 'subscription_id' => (int) $sub['id'], 'from_status' => $sub['status'], 'to_status' => 'active',
        'plan_id' => 3, 'reason' => 'Upgraded to Enterprise (demo)', 'actor_type' => 'system']);
});

$newBranches = [
    // city, region, area, code, manager, cashier, phone block
    ['Tema', 'Greater Accra', 'Community 1, Tema', 'TEM', ['Nii Armah', 'tema'], ['Dede Tetteh', 'tema'], 10],
    ['Takoradi', 'Western', 'Market Circle, Takoradi', 'TKD', ['Kobina Eshun', 'takoradi'], ['Araba Quansah', 'takoradi'], 12],
    ['Tamale', 'Northern', 'Central Market, Tamale', 'TML', ['Abdul-Rahman Iddrisu', 'tamale'], ['Fati Alhassan', 'tamale'], 14],
    ['Cape Coast', 'Central', 'Kotokuraba, Cape Coast', 'CPC', ['Ekua Ansah', 'capecoast'], ['Kweku Arthur', 'capecoast'], 16],
    ['Ho', 'Volta', 'Civic Centre, Ho', 'HOV', ['Selasi Kpodo', 'ho'], ['Edem Agbenyega', 'ho'], 18],
];
$pinCols = 'pin_hash, pin_kdf_salt, pin_kdf_hash, pin_kdf_iterations, pin_set_at';
$managerPin = DB::one("SELECT $pinCols FROM users WHERE shop_id = :s AND staff_no = :n", ['s' => $shopId, 'n' => 'MEL-S002']) ?? [];
$cashierPin = DB::one("SELECT $pinCols FROM users WHERE shop_id = :s AND staff_no = :n", ['s' => $shopId, 'n' => 'MEL-S004']) ?? [];
$staffPrefix = (string) DB::value('SELECT sku_prefix FROM shops WHERE id = :s', ['s' => $shopId]);
DB::transaction(static function () use ($newBranches, $shopId, $pw, $now, $managerPin, $cashierPin, $staffPrefix): void {
    $mgrRole = (int) DB::value("SELECT id FROM roles WHERE shop_id = :s AND name = 'Branch Manager'", ['s' => $shopId]);
    $cashRole = (int) DB::value("SELECT id FROM roles WHERE shop_id = :s AND name = 'Cashier'", ['s' => $shopId]);
    $staffNext = (int) DB::value("SELECT next_value FROM shop_sequences WHERE shop_id = :s AND seq_name = 'staff'", ['s' => $shopId]);
    $existing = DB::all("SELECT id, buy_price, default_reorder_level FROM products WHERE shop_id = :s AND status = 'active' AND deleted_at IS NULL", ['s' => $shopId]);
    foreach ($newBranches as $i => [$city, $region, $area, $code, $mgr, $cash, $ph]) {
        $opened = $now->modify('-' . (60 + $i * 20) . ' days')->format('Y-m-d H:i:s');
        if (DB::value('SELECT id FROM locations WHERE shop_id = :s AND code = :c', ['s' => $shopId, 'c' => 'BR-' . $code . '-001']) !== null) {
            continue;
        }
        $branchLoc = DB::insert('locations', ['shop_id' => $shopId, 'type' => 'branch', 'name' => $city . ' Branch', 'code' => 'BR-' . $code . '-001',
            'phone' => '2333' . $ph . '000500', 'address' => $area, 'city' => $city, 'created_at' => $opened]);
        $branchId = DB::insert('branches', ['shop_id' => $shopId, 'location_id' => $branchLoc, 'name' => $city . ' Branch', 'city' => $city, 'region' => $region,
            'phone' => '2333' . $ph . '000500', 'opening_time' => '08:00:00', 'closing_time' => '20:00:00', 'created_at' => $opened]);
        $whLoc = DB::insert('locations', ['shop_id' => $shopId, 'type' => 'branch_warehouse', 'name' => $city . ' Branch Warehouse', 'code' => 'WH-' . $code . '-001',
            'branch_id' => $branchId, 'phone' => '2333' . $ph . '000501', 'address' => $area, 'city' => $city, 'created_at' => $opened]);

        // Staff: a branch manager (branch + its warehouse) and a cashier (branch).
        $users = [];
        foreach ([[$mgr, 'manager', $mgrRole, $managerPin, [$branchLoc, $whLoc]], [$cash, 'cashier', $cashRole, $cashierPin, [$branchLoc]]] as $k => [[$name, $slug], $kind, $role, $pin, $locs]) {
            $uid = DB::insert('users', [
                'shop_id' => $shopId, 'staff_no' => $staffPrefix . '-S' . str_pad((string) $staffNext++, 3, '0', STR_PAD_LEFT), 'name' => $name,
                'email' => $slug . '.' . $kind . '@melcomdemo.test', 'phone' => '2332440' . $ph . $k . '0' . $i, 'password_hash' => $pw,
                'role_id' => $role, 'status' => 'active', 'mfa_enabled' => 0, 'password_changed_at' => $opened, 'created_at' => $opened,
            ] + $pin);
            foreach ($locs as $n => $l) {
                DB::insert('user_locations', ['shop_id' => $shopId, 'user_id' => $uid, 'location_id' => $l, 'is_primary' => $n === 0 ? 1 : 0]);
            }
            $users[$kind] = $uid;
        }
        DB::exec('UPDATE locations SET manager_user_id = :u WHERE shop_id = :s AND id IN (:a, :b)', ['u' => $users['manager'], 's' => $shopId, 'a' => $branchLoc, 'b' => $whLoc]);
        DB::exec('UPDATE branches SET manager_user_id = :u WHERE shop_id = :s AND id = :b', ['u' => $users['manager'], 's' => $shopId, 'b' => $branchId]);
        DB::insert('devices', ['shop_id' => $shopId, 'location_id' => $branchLoc, 'device_uuid' => Uuid::v4(), 'type' => 'pos_till', 'name' => $city . ' Till 1',
            'status' => 'active', 'platform' => 'web', 'registered_by_user_id' => $users['manager'], 'registered_at' => $opened, 'created_at' => $opened]);

        // Opening stock for the existing catalogue (new demo products get theirs in the products section below).
        foreach ($existing as $p) {
            $reorder = max(5, (int) $p['default_reorder_level']);
            foreach ([[$branchLoc, $reorder * 4], [$whLoc, $reorder * 3]] as [$l, $qty]) {
                DB::insert('product_stock', ['shop_id' => $shopId, 'product_id' => (int) $p['id'], 'location_id' => $l, 'qty' => $qty,
                    'reorder_level' => $reorder, 'updated_at' => $opened]);
                DB::insert('stock_movements', ['shop_id' => $shopId, 'product_id' => (int) $p['id'], 'location_id' => $l, 'qty_change' => $qty,
                    'qty_after' => $qty, 'unit_cost' => $p['buy_price'], 'type' => 'opening', 'reference_type' => 'opening', 'reference_id' => (int) $p['id'],
                    'reason' => 'Opening stock (demo)', 'user_id' => 1, 'created_at' => $opened]);
            }
        }
    }
    DB::exec("UPDATE shop_sequences SET next_value = :v WHERE shop_id = :s AND seq_name = 'staff'", ['v' => $staffNext, 's' => $shopId]);
});
echo '  + ' . count($newBranches) . " branches with branch warehouses, managers (PIN 1470), cashiers (PIN 2580) and tills — shop moved to Enterprise\n";

/* ------------------------------------------------------------------ products */
$newProducts = [
    // name, category, buy, sell, tax_class (1 standard, 2 exempt), reorder
    ['Coca-Cola 500ml', 1, 4.20, 6.00, 1, 48], ['Fanta Orange 500ml', 1, 4.20, 6.00, 1, 48], ['Malta Guinness 330ml', 1, 5.50, 8.00, 1, 36],
    ['Nescafé Classic 100g', 1, 28.00, 39.00, 1, 12], ['Lipton Yellow Label 100 bags', 1, 18.00, 25.00, 1, 12],
    ['Golden Penny Spaghetti 500g', 2, 7.80, 11.00, 2, 40], ['Indomie Chicken 70g', 2, 1.60, 2.50, 2, 120], ['Titus Sardine 125g', 2, 8.50, 12.50, 1, 36],
    ['Sugar (St Louis) 1kg', 2, 12.50, 17.00, 2, 24], ['Mama Gold Rice 25kg', 2, 520.00, 610.00, 2, 6],
    ['Omo Detergent 1kg', 3, 22.00, 31.00, 1, 15], ['Sunlight Dishwash 750ml', 3, 11.00, 16.00, 1, 15],
    ['Always Pads Ultra 8s', 4, 9.50, 14.00, 1, 20], ['Geisha Soap 125g', 4, 4.00, 6.00, 1, 40], ['Nivea Body Lotion 400ml', 4, 38.00, 52.00, 1, 10],
    ['Binatone Blender 1.5L', 5, 310.00, 420.00, 1, 4], ['Philips Rechargeable Lamp', 5, 95.00, 140.00, 1, 6], ['Tecno Phone Charger', 5, 22.00, 35.00, 1, 15],
];
$skuNext = (int) DB::value("SELECT next_value FROM shop_sequences WHERE shop_id = :s AND seq_name = 'sku'", ['s' => $shopId]);
$prefix = (string) DB::value('SELECT sku_prefix FROM shops WHERE id = :s', ['s' => $shopId]);
$locations = DB::all("SELECT id, type FROM locations WHERE shop_id = :s AND is_active = 1 AND deleted_at IS NULL", ['s' => $shopId]);
$branchIds = array_map('intval', array_column(array_filter($locations, static fn ($l) => $l['type'] === 'branch'), 'id'));

DB::transaction(static function () use ($newProducts, &$skuNext, $prefix, $shopId, $locations, $now): void {
    foreach ($newProducts as $i => [$name, $cat, $buy, $sell, $tax, $reorder]) {
        $sku = $prefix . '-' . str_pad((string) $skuNext++, 4, '0', STR_PAD_LEFT);
        $created = $now->modify('-' . (count($newProducts) - $i) . ' hours')->format('Y-m-d H:i:s');
        $pid = DB::insert('products', [
            'shop_id' => $shopId, 'sku' => $sku, 'barcode' => $sku, 'name' => $name, 'category_id' => $cat, 'unit' => 'pcs',
            'buy_price' => number_format($buy, 2, '.', ''), 'sell_price' => number_format($sell, 2, '.', ''), 'tax_class_id' => $tax,
            'status' => 'active', 'default_reorder_level' => $reorder, 'catalog_version' => 1, 'created_by' => 1, 'created_at' => $created,
        ]);
        DB::insert('price_history', ['shop_id' => $shopId, 'product_id' => $pid, 'new_buy' => $buy, 'new_sell' => $sell, 'source' => 'system',
            'reason' => 'Initial price (demo)', 'changed_by' => 1, 'changed_at' => $created]);
        foreach ($locations as $l) {
            $qty = match ($l['type']) { 'main_warehouse' => $reorder * 12, 'branch_warehouse' => $reorder * 3, default => $reorder * 4 };
            DB::insert('product_stock', ['shop_id' => $shopId, 'product_id' => $pid, 'location_id' => (int) $l['id'], 'qty' => $qty,
                'reorder_level' => $l['type'] === 'main_warehouse' ? $reorder * 2 : $reorder, 'updated_at' => $created]);
            DB::insert('stock_movements', ['shop_id' => $shopId, 'product_id' => $pid, 'location_id' => (int) $l['id'], 'qty_change' => $qty,
                'qty_after' => $qty, 'unit_cost' => $buy, 'type' => 'opening', 'reference_type' => 'opening', 'reference_id' => $pid,
                'reason' => 'Opening stock (demo)', 'user_id' => 1, 'created_at' => $created]);
        }
    }
    DB::exec("UPDATE shop_sequences SET next_value = :v WHERE shop_id = :s AND seq_name = 'sku'", ['v' => $skuNext, 's' => $shopId]);
    DB::exec('UPDATE shops SET catalog_version = catalog_version + 1 WHERE id = :s', ['s' => $shopId]);
});
echo '  + ' . count($newProducts) . " products with opening stock\n";

/* ------------------------------------------------------------------ staff */
$staffNext = (int) DB::value("SELECT next_value FROM shop_sequences WHERE shop_id = :s AND seq_name = 'staff'", ['s' => $shopId]);
$cashierRole = (int) DB::value("SELECT id FROM roles WHERE shop_id = :s AND name = 'Cashier'", ['s' => $shopId]);
$managerRole = (int) DB::value("SELECT id FROM roles WHERE shop_id = :s AND name = 'Branch Manager'", ['s' => $shopId]);
$cashiers = [];
foreach (DB::all("SELECT ul.location_id, ul.user_id FROM user_locations ul JOIN users u ON u.id = ul.user_id
                  WHERE ul.shop_id = :s AND u.role_id IN (:c, :m) AND u.status = 'active'", ['s' => $shopId, 'c' => $cashierRole, 'm' => $managerRole]) as $r) {
    $cashiers[(int) $r['location_id']][] = (int) $r['user_id'];
}
$demoStaff = [['Yaa Asantewaa', 'kumasi.cashier', '233244000006'], ['Kwesi Appiah', 'kumasi.manager', '233244000007'], ['Efua Sarpong', 'accra.cashier2', '233244000008']];
DB::transaction(static function () use ($demoStaff, &$staffNext, $prefix, $shopId, $pw, $cashierRole, $managerRole, $branchIds, &$cashiers): void {
    foreach ($demoStaff as $i => [$name, $mail, $phone]) {
        $loc = $i === 2 ? $branchIds[0] : ($branchIds[1] ?? $branchIds[0]);
        $role = $i === 1 ? $managerRole : $cashierRole;
        $uid = DB::insert('users', [
            'shop_id' => $shopId, 'staff_no' => $prefix . '-S' . str_pad((string) $staffNext++, 3, '0', STR_PAD_LEFT), 'name' => $name,
            'email' => $mail . '@melcomdemo.test', 'phone' => $phone, 'password_hash' => $pw, 'role_id' => $role, 'status' => 'active',
            'mfa_enabled' => 0, 'password_changed_at' => DB::now(),
        ]);
        DB::insert('user_locations', ['shop_id' => $shopId, 'user_id' => $uid, 'location_id' => $loc, 'is_primary' => 1]);
        $cashiers[$loc][] = $uid;
        if ($i === 1) {
            DB::exec('UPDATE locations SET manager_user_id = :u WHERE shop_id = :s AND id = :l', ['u' => $uid, 's' => $shopId, 'l' => $loc]);
            DB::exec('UPDATE branches SET manager_user_id = :u WHERE shop_id = :s AND location_id = :l', ['u' => $uid, 's' => $shopId, 'l' => $loc]);
        }
    }
    DB::exec("UPDATE shop_sequences SET next_value = :v WHERE shop_id = :s AND seq_name = 'staff'", ['v' => $staffNext, 's' => $shopId]);
});
echo '  + ' . count($demoStaff) . " staff (password: Password@123)\n";

/* ------------------------------------------------------------------ customers */
$firstNames = ['Akua', 'Kwabena', 'Adwoa', 'Yaw', 'Esi', 'Kofi', 'Ama', 'Kwaku', 'Afua', 'Kojo', 'Abena', 'Fiifi', 'Akosua', 'Nana', 'Selorm'];
$lastNames = ['Boateng', 'Owusu', 'Mensah', 'Agyeman', 'Quaye', 'Addo', 'Ofori', 'Tetteh', 'Darko', 'Amponsah', 'Badu', 'Nkansah', 'Frimpong', 'Ansah', 'Dzokoto'];
$customerIds = array_map('intval', DB::column('SELECT id FROM customers WHERE shop_id = :s', ['s' => $shopId]));
DB::transaction(static function () use ($firstNames, $lastNames, $shopId, &$customerIds, $pick): void {
    foreach ($firstNames as $i => $fn) {
        $customerIds[] = DB::insert('customers', [
            'shop_id' => $shopId, 'name' => $fn . ' ' . $lastNames[$i], 'phone' => '2332' . str_pad((string) (40000000 + $i * 7919), 8, '0', STR_PAD_LEFT),
            'address' => $pick(['Osu, Accra', 'Adum, Kumasi', 'Madina', 'Kasoa', 'Tema Comm. 25', 'Asafo, Kumasi', 'East Legon']),
            'marketing_consent' => $i % 3 === 0 ? 1 : 0, 'consent_at' => $i % 3 === 0 ? DB::now() : null, 'created_by' => 1,
        ]);
    }
});
echo '  + ' . count($firstNames) . " customers\n";

/* ------------------------------------------------------------------ sales */
$products = DB::all('SELECT p.id, p.sku, p.barcode, p.name, p.unit, p.buy_price, p.sell_price, tc.code tax_code, tc.treatment
                     FROM products p JOIN tax_classes tc ON tc.id = p.tax_class_id
                     WHERE p.shop_id = :s AND p.status = \'active\' AND p.deleted_at IS NULL', ['s' => $shopId]);
$components = DB::all("SELECT id, code, name, rate FROM tax_components WHERE shop_id = :s AND is_active = 1 AND code IN ('VAT','NHIL','GETF') ORDER BY sort_order", ['s' => $shopId]);
$stock = [];
foreach (DB::all('SELECT product_id, location_id, qty FROM product_stock WHERE shop_id = :s', ['s' => $shopId]) as $r) {
    $stock[$r['product_id'] . ':' . $r['location_id']] = (float) $r['qty'];
}
$devices = [];
foreach (DB::all("SELECT id, location_id FROM devices WHERE shop_id = :s AND type = 'pos_till'", ['s' => $shopId]) as $d) {
    $devices[(int) $d['location_id']] = (int) $d['id'];
}
$saleNext = (int) DB::value("SELECT next_value FROM shop_sequences WHERE shop_id = :s AND seq_name = 'sale'", ['s' => $shopId]);
$restockRef = 900000;
$saleCount = 0;
$gmv = 0.0;

for ($d = $days - 1; $d >= 0; $d--) {
    $date = $now->setTime(0, 0)->modify("-$d days");
    $isToday = $d === 0;
    $weekday = (int) $date->format('N');
    $summary = [];
    DB::transaction(static function () use (
        $date, $isToday, $weekday, $now, $branchIds, $cashiers, $devices, $products, $components, $customerIds, $shopId, $prefix,
        &$stock, &$saleNext, &$restockRef, &$saleCount, &$gmv, $pick, $money
    ): void {
        foreach ($branchIds as $bi => $loc) {
            // Busier on Fri/Sat, Accra busier than Kumasi, a gentle upward trend.
            $base = ($bi === 0 ? 14 : 9) + ($weekday >= 5 ? 6 : 0) + (int) ((30 - min(30, (int) $now->diff($date)->days)) / 6);
            $n = $isToday ? max(2, (int) ($base * min(1, max(0.1, ((int) $now->format('G') - 8) / 12)))) : $base + mt_rand(-3, 4);
            $staff = $cashiers[$loc] ?? [1];
            for ($k = 0; $k < $n; $k++) {
                $hour = 8 + (int) floor(12 * $k / max(1, $n)) + mt_rand(0, 1);
                $ts = $date->setTime(min(20, $hour), mt_rand(0, 59), mt_rand(0, 59));
                if ($isToday && $ts > $now) {
                    $ts = $now->modify('-' . mt_rand(1, 50) . ' minutes');
                }
                $lines = [];
                $nLines = mt_rand(1, 100) <= 55 ? mt_rand(1, 2) : mt_rand(3, 5);
                foreach ((array) array_rand($products, min($nLines, count($products))) as $idx) {
                    $p = $products[$idx];
                    $q = (float) ((float) $p['sell_price'] > 150 ? 1 : mt_rand(1, (float) $p['sell_price'] < 10 ? 6 : 3));
                    $key = $p['id'] . ':' . $loc;
                    if (($stock[$key] ?? 0) < $q) {
                        // Branch ran out: book a demo restock first so the ledger stays consistent.
                        $add = max(24.0, $q * 10);
                        $stock[$key] = ($stock[$key] ?? 0) + $add;
                        DB::exec('INSERT INTO product_stock (shop_id, product_id, location_id, qty, reorder_level, updated_at) VALUES (:s, :p, :l, :q, 0, :t)
                                  ON DUPLICATE KEY UPDATE qty = VALUES(qty), updated_at = VALUES(updated_at)',
                            ['s' => $shopId, 'p' => $p['id'], 'l' => $loc, 'q' => $stock[$key], 't' => $ts->format('Y-m-d H:i:s')]);
                        DB::insert('stock_movements', ['shop_id' => $shopId, 'product_id' => $p['id'], 'location_id' => $loc, 'qty_change' => $add,
                            'qty_after' => $stock[$key], 'unit_cost' => $p['buy_price'], 'type' => 'purchase_receive', 'reference_type' => 'demo_restock',
                            'reference_id' => $restockRef++, 'reason' => 'Demo restock', 'user_id' => 1, 'created_at' => $ts->modify('-5 minutes')->format('Y-m-d H:i:s')]);
                    }
                    $lines[] = [$p, $q];
                }
                if (!$lines) {
                    continue;
                }
                $subtotal = $netTotal = $taxTotal = $costTotal = 0.0;
                $items = [];
                $taxByComp = [];
                foreach ($lines as $ln => [$p, $q]) {
                    $gross = round((float) $p['sell_price'] * $q, 2);
                    $taxable = $p['treatment'] === 'taxable';
                    $net = $taxable ? round($gross / 1.2, 2) : $gross;
                    $tax = round($gross - $net, 2);
                    $breakdown = [];
                    if ($taxable) {
                        $left = $tax;
                        foreach ($components as $ci => $c) {
                            $amt = $ci === count($components) - 1 ? round($left, 2) : round($net * (float) $c['rate'] / 100, 2);
                            $left -= $amt;
                            $breakdown[] = ['code' => $c['code'], 'rate' => $c['rate'], 'amount' => $money($amt)];
                            $taxByComp[$c['id']] = ($taxByComp[$c['id']] ?? ['c' => $c, 'base' => 0.0, 'amt' => 0.0]);
                            $taxByComp[$c['id']]['base'] += $net;
                            $taxByComp[$c['id']]['amt'] += $amt;
                        }
                    }
                    $cost = round((float) $p['buy_price'] * $q, 2);
                    $subtotal += $gross;
                    $netTotal += $net;
                    $taxTotal += $tax;
                    $costTotal += $cost;
                    $items[] = compact('p', 'q', 'gross', 'net', 'tax', 'cost', 'breakdown') + ['line' => $ln + 1];
                }
                $total = round($subtotal, 2);
                $method = $pick(['cash', 'cash', 'cash', 'momo', 'momo']);
                $tendered = $method === 'cash' ? (float) (ceil($total / 10) * 10) : $total;
                $customer = mt_rand(1, 100) <= 30 ? $pick($customerIds) : null;
                $saleNo = $prefix . '-' . str_pad((string) $saleNext++, 6, '0', STR_PAD_LEFT);
                $tsS = $ts->format('Y-m-d H:i:s');
                $saleId = DB::insert('sales', [
                    'shop_id' => $shopId, 'sale_no' => $saleNo, 'sale_type' => 'sale', 'location_id' => $loc, 'device_id' => $devices[$loc] ?? null,
                    'cashier_user_id' => $pick($staff), 'customer_id' => $customer, 'client_uuid' => Uuid::v4(), 'channel' => 'online',
                    'prices_include_tax' => 1, 'subtotal' => $money($subtotal), 'net_total' => $money($netTotal), 'tax_total' => $money($taxTotal),
                    'total' => $money($total), 'amount_paid' => $money($tendered), 'change_given' => $money($tendered - $total),
                    'cost_total' => $money($costTotal), 'profit_total' => $money($netTotal - $costTotal), 'verify_key_id' => 'r1',
                    'public_token' => bin2hex(random_bytes(16)), 'business_date' => $date->format('Y-m-d'), 'created_at' => $tsS, 'synced_at' => $tsS,
                ]);
                foreach ($items as $it) {
                    $p = $it['p'];
                    DB::insert('sale_items', [
                        'shop_id' => $shopId, 'sale_id' => $saleId, 'line_no' => $it['line'], 'product_id' => $p['id'], 'sku' => $p['sku'], 'barcode' => $p['barcode'],
                        'name' => $p['name'], 'unit' => $p['unit'], 'qty' => $it['q'], 'unit_price' => $p['sell_price'], 'list_price' => $p['sell_price'],
                        'line_gross' => $money($it['gross']), 'net_amount' => $money($it['net']), 'tax_amount' => $money($it['tax']), 'line_total' => $money($it['gross']),
                        'unit_cost' => $p['buy_price'], 'cost_total' => $money($it['cost']), 'tax_class_code' => $p['tax_code'], 'tax_treatment' => $p['treatment'],
                        'tax_breakdown' => json_encode($it['breakdown']), 'created_at' => $tsS,
                    ]);
                    $key = $p['id'] . ':' . $loc;
                    $stock[$key] -= $it['q'];
                    DB::insert('stock_movements', ['shop_id' => $shopId, 'product_id' => $p['id'], 'location_id' => $loc, 'qty_change' => -$it['q'],
                        'qty_after' => $stock[$key], 'unit_cost' => $p['buy_price'], 'type' => 'sale', 'reference_type' => 'sale', 'reference_id' => $saleId,
                        'reason' => $saleNo, 'user_id' => 1, 'device_id' => $devices[$loc] ?? null, 'created_at' => $tsS]);
                    DB::exec('UPDATE product_stock SET qty = :q, updated_at = :t WHERE shop_id = :s AND product_id = :p AND location_id = :l',
                        ['q' => $stock[$key], 't' => $tsS, 's' => $shopId, 'p' => $p['id'], 'l' => $loc]);
                }
                foreach ($taxByComp as $tc) {
                    DB::insert('sale_taxes', ['shop_id' => $shopId, 'sale_id' => $saleId, 'tax_component_id' => $tc['c']['id'], 'code' => $tc['c']['code'],
                        'name' => $tc['c']['name'], 'rate' => $tc['c']['rate'], 'taxable_amount' => $money($tc['base']), 'tax_amount' => $money($tc['amt'])]);
                }
                DB::insert('sale_payments', ['shop_id' => $shopId, 'sale_id' => $saleId, 'client_payment_uuid' => Uuid::v4(), 'method' => $method,
                    'amount' => $money($total), 'tendered' => $method === 'cash' ? $money($tendered) : null, 'change_given' => $money($tendered - $total),
                    'momo_network' => $method === 'momo' ? $pick(['mtn', 'mtn', 'telecel', 'at']) : null,
                    'payer_phone' => $method === 'momo' ? '23324' . mt_rand(1000000, 9999999) : null,
                    'provider_reference' => $method === 'cash' ? null : strtoupper($method) . '-DEMO-' . $saleId, 'created_at' => $tsS]);
                $saleCount++;
                $gmv += $total;
            }
        }
    });
}
DB::exec("UPDATE shop_sequences SET next_value = :v WHERE shop_id = :s AND seq_name = 'sale'", ['v' => $saleNext, 's' => $shopId]);

// Rebuild the pre-aggregated daily summaries from the sales just written.
DB::exec('DELETE FROM daily_sales_summary WHERE shop_id = :s', ['s' => $shopId]);
$groups = DB::all("SELECT location_id, business_date, SUM(total) gross, SUM(discount_total) disc, SUM(tax_total) tax, SUM(net_total) net,
                          SUM(cost_total) cost, SUM(profit_total) profit, COUNT(*) n
                   FROM sales WHERE shop_id = :s AND sale_type = 'sale' GROUP BY location_id, business_date", ['s' => $shopId]);
foreach ($groups as $g) {
    $p = ['s' => $shopId, 'l' => (int) $g['location_id'], 'd' => $g['business_date']];
    $itemsSold = (string) DB::value('SELECT COALESCE(SUM(i.qty), 0) FROM sale_items i JOIN sales s ON s.id = i.sale_id
                                     WHERE s.shop_id = :s AND s.location_id = :l AND s.business_date = :d', $p);
    $byMethod = [];
    foreach (DB::all('SELECT sp.method, SUM(sp.amount) amt FROM sale_payments sp JOIN sales s ON s.id = sp.sale_id
                      WHERE s.shop_id = :s AND s.location_id = :l AND s.business_date = :d GROUP BY sp.method', $p) as $m) {
        $byMethod[$m['method']] = (string) $m['amt'];
    }
    DB::insert('daily_sales_summary', ['shop_id' => $shopId, 'location_id' => (int) $g['location_id'], 'summary_date' => $g['business_date'],
        'gross' => $g['gross'], 'discounts' => $g['disc'], 'tax' => $g['tax'], 'net' => $g['net'], 'cost' => $g['cost'], 'profit' => $g['profit'],
        'refunds' => 0, 'txn_count' => (int) $g['n'], 'refund_count' => 0, 'items_sold' => $itemsSold, 'by_payment_method' => json_encode($byMethod),
        'rebuilt_at' => DB::now()]);
}
echo "  + $saleCount sales over $days days (₵" . number_format($gmv, 2) . ")\n";

/* ------------------------------------------------------------------ expenses */
$expenses = [[1, 2500.00, 'Landlord — monthly rent', 'bank'], [2, 410.00, 'ECG Prepaid', 'momo'], [3, 180.00, 'Delivery van fuel', 'cash'],
             [5, 95.00, 'Fridge repair', 'cash'], [6, 60.00, 'Cleaning materials', 'cash']];
DB::transaction(static function () use ($expenses, $branchIds, $shopId, $now): void {
    foreach ($branchIds as $loc) {
        foreach ($expenses as $i => [$cat, $amt, $payee, $method]) {
            $day = $now->modify('-' . ($i * 5 + 2) . ' days');
            DB::insert('expenses', ['shop_id' => $shopId, 'location_id' => $loc, 'category_id' => $cat, 'amount' => $amt, 'expense_date' => $day->format('Y-m-d'),
                'payee' => $payee, 'payment_method' => $method, 'description' => $payee, 'status' => $i === 4 ? 'pending' : 'approved',
                'client_uuid' => Uuid::v4(), 'created_by' => 2, 'approved_by' => $i === 4 ? null : 1, 'approved_at' => $i === 4 ? null : $day->format('Y-m-d 12:00:00'),
                'created_at' => $day->format('Y-m-d 11:00:00')]);
        }
    }
});
echo "  + expenses\n";

/* ------------------------------------------------------------------ extra shops (Super Admin console) */
$extra = [
    ['kumasi-fresh-mart', 'Kumasi Fresh Mart', 'KFM', 'Kumasi', 'Ashanti', 'active', 1, 'trial', 'Grace Owusu'],
    ['tamale-hardware', 'Tamale Hardware Centre', 'THC', 'Tamale', 'Northern', 'pending', 1, 'trial', 'Ibrahim Mahama'],
    ['cape-coast-pharmacy', 'Cape Coast Pharmacy', 'CCP', 'Cape Coast', 'Central', 'active', 3, 'active', 'Ekow Mensah'],
    ['ho-provision-store', 'Ho Provision Store', 'HPS', 'Ho', 'Volta', 'suspended', 1, 'expired', 'Elikem Agbeko'],
];
foreach ($extra as $i => [$slug, $name, $pre, $city, $region, $status, $planId, $subStatus, $owner]) {
    if (DB::value('SELECT id FROM shops WHERE slug = :s', ['s' => $slug]) !== null) {
        continue;
    }
    DB::transaction(static function () use ($slug, $name, $pre, $city, $region, $status, $planId, $subStatus, $owner, $i, $pw, $now): void {
        $created = $now->modify('-' . (3 + $i * 6) . ' days')->format('Y-m-d H:i:s');
        $sid = DB::insert('shops', ['slug' => $slug, 'name' => $name, 'legal_name' => $name . ' Ltd', 'sku_prefix' => $pre, 'email' => 'hello@' . $slug . '.test',
            'phone' => '23330' . (2000000 + $i * 1111), 'city' => $city, 'region' => $region, 'brand_color' => '#1B7A3A', 'currency' => 'GHS',
            'timezone' => 'Africa/Accra', 'status' => $status, 'catalog_version' => 1, 'approved_at' => $status === 'pending' ? null : $created,
            'suspended_at' => $status === 'suspended' ? DB::now() : null, 'suspended_reason' => $status === 'suspended' ? 'Subscription unpaid for 30 days (demo)' : null,
            'created_at' => $created]);
        DB::exec('INSERT INTO roles (shop_id, name, description, is_system, is_owner, location_scope, template_role_id)
                  SELECT :s, name, description, 1, is_owner, location_scope, id FROM roles WHERE shop_id IS NULL', ['s' => $sid]);
        DB::exec('INSERT INTO role_permissions (shop_id, role_id, permission_id)
                  SELECT :s, r.id, rp.permission_id FROM roles r JOIN role_permissions rp ON rp.role_id = r.template_role_id WHERE r.shop_id = :s2', ['s' => $sid, 's2' => $sid]);
        $ownerRole = (int) DB::value('SELECT id FROM roles WHERE shop_id = :s AND is_owner = 1', ['s' => $sid]);
        $uid = DB::insert('users', ['shop_id' => $sid, 'staff_no' => $pre . '-S001', 'name' => $owner, 'email' => 'owner@' . $slug . '.test',
            'phone' => '23324' . (5000000 + $i * 3), 'password_hash' => $pw, 'role_id' => $ownerRole, 'status' => 'active', 'mfa_enabled' => 1,
            'password_changed_at' => $created, 'created_at' => $created]);
        DB::exec('UPDATE shops SET owner_user_id = :u WHERE id = :s', ['u' => $uid, 's' => $sid]);
        DB::insert('locations', ['shop_id' => $sid, 'type' => 'main_warehouse', 'name' => 'Main Store Room', 'code' => 'WH-' . $pre . '-001', 'city' => $city, 'main_marker' => 1]);
        $bl = DB::insert('locations', ['shop_id' => $sid, 'type' => 'branch', 'name' => $name . ' — ' . $city, 'code' => 'BR-' . $pre . '-001', 'city' => $city]);
        $firstBranch = DB::insert('branches', ['shop_id' => $sid, 'location_id' => $bl, 'name' => $name . ' — ' . $city, 'city' => $city, 'region' => $region]);
        if ($planId === 3) {
            // Enterprise demo shop: a branch warehouse at the first branch plus five more branches, each with its own store room.
            DB::insert('locations', ['shop_id' => $sid, 'type' => 'branch_warehouse', 'name' => $city . ' Store Room', 'code' => 'WH-' . $pre . '-002',
                'branch_id' => $firstBranch, 'city' => $city]);
            $more = [['Elmina', 'Central'], ['Winneba', 'Central'], ['Kasoa', 'Central'], ['Takoradi', 'Western'], ['Accra (Lapaz)', 'Greater Accra']];
            foreach ($more as $m => [$mCity, $mRegion]) {
                $n = str_pad((string) ($m + 2), 3, '0', STR_PAD_LEFT);
                $ml = DB::insert('locations', ['shop_id' => $sid, 'type' => 'branch', 'name' => $name . ' — ' . $mCity, 'code' => 'BR-' . $pre . '-' . $n, 'city' => $mCity]);
                $mb = DB::insert('branches', ['shop_id' => $sid, 'location_id' => $ml, 'name' => $name . ' — ' . $mCity, 'city' => $mCity, 'region' => $mRegion]);
                DB::insert('locations', ['shop_id' => $sid, 'type' => 'branch_warehouse', 'name' => $mCity . ' Store Room',
                    'code' => 'WH-' . $pre . '-' . str_pad((string) ($m + 3), 3, '0', STR_PAD_LEFT), 'branch_id' => $mb, 'city' => $mCity]);
            }
        }
        foreach (['sku' => 1, 'sale' => 1, 'transfer' => 1, 'po' => 1, 'grn' => 1, 'audit' => 1, 'adjustment' => 1, 'staff' => 2, 'supplier_invoice' => 1] as $k => $v) {
            DB::insert('shop_sequences', ['shop_id' => $sid, 'seq_name' => $k, 'next_value' => $v]);
        }
        $start = new DateTimeImmutable($created);
        $sub = DB::insert('subscriptions', ['shop_id' => $sid, 'plan_id' => $planId, 'billing_cycle' => 'monthly', 'status' => $subStatus,
            'trial_ends_at' => $subStatus === 'trial' ? $start->modify('+14 days')->format('Y-m-d H:i:s') : null,
            'current_period_start' => $created,
            'current_period_end' => $subStatus === 'expired' ? $now->modify('-30 days')->format('Y-m-d H:i:s') : $start->modify('+30 days')->format('Y-m-d H:i:s'),
            'grace_ends_at' => $subStatus === 'expired' ? $now->modify('-27 days')->format('Y-m-d H:i:s') : $start->modify('+33 days')->format('Y-m-d H:i:s'),
            'auto_renew' => 0]);
        DB::insert('subscription_events', ['shop_id' => $sid, 'subscription_id' => $sub, 'to_status' => $subStatus, 'plan_id' => $planId,
            'reason' => 'Demo shop', 'actor_type' => 'system']);
        if ($subStatus === 'active') {
            $amount = (string) DB::value('SELECT price_monthly FROM plans WHERE id = :p', ['p' => $planId]);
            DB::insert('payments', ['shop_id' => $sid, 'subscription_id' => $sub, 'plan_id' => $planId, 'billing_cycle' => 'monthly',
                'reference' => 'MOCK-DEMO-' . str_pad((string) $sid, 6, '0', STR_PAD_LEFT), 'gateway' => 'mock', 'channel' => 'momo', 'amount' => $amount,
                'currency' => 'GHS', 'status' => 'paid', 'gateway_transaction_id' => 'MOCKTXN-DEMO-' . $sid, 'period_start' => $created,
                'period_end' => $start->modify('+30 days')->format('Y-m-d H:i:s'), 'paid_at' => $created, 'verified_at' => $created, 'activated_at' => $created]);
        }
    });
}
echo '  + ' . count($extra) . " demo shops for the Super Admin console\n";

DB::exec("INSERT INTO shop_sequences (shop_id, seq_name, next_value) VALUES (:s, 'demo_seeded', 1)", ['s' => $shopId]);
echo "Done. Open the dashboard: it now shows {$days} days of trading.\n";
