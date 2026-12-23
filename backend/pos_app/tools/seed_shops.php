<?php
/**
 * Demo data for the OTHER tenant shops (Melcom Demo is filled by seed_demo.php).
 *
 *   php pos_app/tools/seed_shops.php            (additive — never deletes anything)
 *   php pos_app/tools/seed_shops.php --days=45
 *
 * For every demo shop it: approves/activates the shop on its plan, completes the Ghana tax set-up,
 * grows the branch network (each branch gets its own branch warehouse when the plan allows),
 * adds a warehouse manager, an accountant, a manager + cashier per branch (manager PIN 1470,
 * cashier PIN 2580, password Password@123), a till per branch, a shop-specific catalogue with
 * opening stock in every location, customers (some with warehouse credit limits), N days of
 * cash/MoMo trading, expenses, and rebuilds the daily summaries so dashboards are full.
 * Two brand-new shops are created through ShopProvisioner (the same path as self sign-up).
 * A shop that was already filled is skipped (marker: shop_sequences.demo_seeded).
 */

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}
if (Config::get('app.env') === 'production') {
    fwrite(STDERR, "Refusing to seed demo data in production.\n");
    exit(1);
}
$opts = getopt('', ['days::']);
$days = max(7, min(90, (int) ($opts['days'] ?? 30)));

mt_srand(20261222);
$now = new DateTimeImmutable('now', new DateTimeZone('Africa/Accra'));
$money = static fn (float $v): string => number_format(round($v, 2), 2, '.', '');
$pick = static fn (array $a) => $a[mt_rand(0, count($a) - 1)];

$pinCols = 'pin_hash, pin_kdf_salt, pin_kdf_hash, pin_kdf_iterations, pin_set_at';
$managerPin = DB::one("SELECT $pinCols FROM users WHERE shop_id = 1 AND staff_no = 'MEL-S002'") ?? [];
$cashierPin = DB::one("SELECT $pinCols FROM users WHERE shop_id = 1 AND staff_no = 'MEL-S004'") ?? [];
$password = password_hash('Password@123', PASSWORD_DEFAULT);

/* ------------------------------------------------------------------ catalogues */
$catalogues = [
    'grocery' => [
        'Fresh Produce' => [['Tomatoes (crate)', 280, 360, 0, 6], ['Onions 1kg', 9, 13, 0, 30], ['Plantain (bunch)', 35, 50, 0, 12], ['Yam (tuber)', 22, 32, 0, 20], ['Pepper 500g', 8, 12, 0, 25]],
        'Grains & Flour' => [['Royal Aroma Rice 5kg', 95, 125, 0, 15], ['Gari 1kg', 10, 15, 0, 30], ['Maize Flour 2kg', 18, 26, 0, 20], ['Frytol Oil 1L', 30, 42, 1, 24]],
        'Beverages' => [['Voltic Water 1.5L', 3.5, 5.5, 1, 60], ['Milo 400g', 38, 52, 1, 18], ['Bel Aqua Sachet (bag)', 6, 9, 1, 40], ['Ideal Milk 160g', 6.5, 9.5, 1, 48]],
        'Frozen' => [['Chicken Thighs 2kg', 95, 128, 0, 10], ['Mackerel (carton 10kg)', 380, 470, 0, 4], ['Sausages 500g', 28, 39, 1, 12]],
    ],
    'hardware' => [
        'Building' => [['Ghacem Cement 50kg', 88, 105, 1, 40], ['Iron Rod 12mm', 95, 120, 1, 30], ['Roofing Sheet (Aluzinc)', 85, 112, 1, 25], ['Nails 3" (1kg)', 18, 26, 1, 20]],
        'Plumbing' => [['PVC Pipe 1/2" (6m)', 24, 35, 1, 30], ['Polytank 1000L', 1150, 1420, 1, 3], ['Water Tap (chrome)', 32, 48, 1, 15]],
        'Electrical' => [['Cable 2.5mm (roll)', 420, 540, 1, 6], ['LED Bulb 15W', 12, 20, 1, 50], ['Socket (double)', 22, 35, 1, 25], ['Circuit Breaker 32A', 65, 95, 1, 10]],
        'Paint & Tools' => [['Azar Emulsion 18L', 380, 480, 1, 6], ['Paint Brush 4"', 12, 19, 1, 25], ['Claw Hammer', 45, 68, 1, 10], ['Measuring Tape 5m', 18, 28, 1, 15]],
    ],
    'pharmacy' => [
        'Pain & Fever' => [['Paracetamol 500mg (100s)', 18, 28, 0, 30], ['Ibuprofen 400mg (24s)', 9, 15, 0, 30], ['Efpac Junior Syrup', 14, 22, 0, 20]],
        'Anti-malaria' => [['Coartem 20/120 (24s)', 48, 68, 0, 20], ['Lonart DS', 32, 48, 0, 20], ['Malaria Test Kit', 7, 12, 0, 40]],
        'Vitamins' => [['Vitamin C 1000mg (30s)', 22, 35, 1, 20], ['Multivitamin Syrup 200ml', 25, 38, 1, 15], ['Zinc Tablets (20s)', 10, 16, 1, 20]],
        'Personal Care' => [['Dettol Antiseptic 500ml', 32, 45, 1, 15], ['Hand Sanitizer 250ml', 12, 19, 1, 25], ['Face Masks (50s)', 25, 38, 1, 15], ['Cotton Wool 100g', 6, 10, 1, 25]],
    ],
    'provisions' => [
        'Provisions' => [['Sugar 1kg', 12.5, 17, 0, 24], ['Peak Milk Tin 160g', 7, 10, 1, 48], ['Tomato Paste (Gino) 70g', 2.2, 3.5, 1, 100], ['Corned Beef 340g', 32, 45, 1, 12]],
        'Drinks' => [['Club Beer 625ml', 9, 13, 1, 48], ['Coca-Cola 350ml', 4, 6, 1, 60], ['Kalyppo 200ml', 2, 3, 1, 80]],
        'Household' => [['Key Soap (bar)', 5, 7.5, 1, 40], ['Match Box (pack)', 3, 5, 1, 40], ['Candles (pack)', 8, 12, 1, 20], ['Charcoal (bag)', 60, 85, 0, 10]],
    ],
    'electronics' => [
        'Phones' => [['Tecno Spark 20', 1450, 1850, 1, 5], ['Infinix Hot 40i', 1350, 1720, 1, 5], ['Samsung Galaxy A15', 2100, 2650, 1, 4], ['Itel A70', 780, 990, 1, 6]],
        'TV & Audio' => [['Nasco 43" Smart TV', 2600, 3250, 1, 3], ['Bluetooth Speaker', 180, 260, 1, 8], ['Sound Bar 2.1', 650, 880, 1, 4]],
        'Accessories' => [['Power Bank 20000mAh', 140, 210, 1, 15], ['USB-C Cable 1m', 15, 28, 1, 40], ['Earbuds (wireless)', 95, 150, 1, 15], ['Phone Case', 18, 35, 1, 30]],
        'Appliances' => [['Binatone Fan 16"', 320, 430, 1, 6], ['Electric Kettle 1.7L', 140, 199, 1, 8], ['Microwave 20L', 850, 1100, 1, 4]],
    ],
    // Beads: [name, buy, sell, taxable, reorder, unit, field values, variant label, parent name]
    'beads' => [
        'Loose beads' => [
            ['Krobo Beads', 18, 30, 1, 10, 'strand', ['bead_type' => 'Krobo', 'length' => '1 yard']],
            ['Krobo Beads — Red / 6mm', 18, 30, 1, 6, 'strand', ['bead_type' => 'Krobo', 'colour' => 'Red', 'bead_size' => '6mm'], 'Red / 6mm', 'Krobo Beads'],
            ['Krobo Beads — Red / 8mm', 20, 34, 1, 6, 'strand', ['bead_type' => 'Krobo', 'colour' => 'Red', 'bead_size' => '8mm'], 'Red / 8mm', 'Krobo Beads'],
            ['Krobo Beads — Blue / 6mm', 18, 30, 1, 6, 'strand', ['bead_type' => 'Krobo', 'colour' => 'Blue', 'bead_size' => '6mm'], 'Blue / 6mm', 'Krobo Beads'],
            ['Krobo Beads — Yellow / 8mm', 20, 34, 1, 6, 'strand', ['bead_type' => 'Krobo', 'colour' => 'Yellow', 'bead_size' => '8mm'], 'Yellow / 8mm', 'Krobo Beads'],
            ['Glass Seed Beads', 8, 14, 1, 20, 'hank', ['bead_type' => 'Seed']],
            ['Brass Beads', 45, 70, 1, 5, 'gross', ['bead_type' => 'Brass', 'colour' => 'Gold']],
            ['Recycled Glass Beads', 22, 38, 1, 10, 'strand', ['bead_type' => 'Recycled glass', 'colour' => 'Multi']],
        ],
        'Waist beads' => [
            ['Waist Beads — Multi', 10, 20, 1, 15, 'string', ['colour' => 'Multi']],
            ['Waist Beads — Gold', 12, 25, 1, 15, 'string', ['colour' => 'Gold']],
        ],
        'Necklaces' => [
            ['Krobo Necklace', 35, 65, 1, 6, 'pcs', ['bead_type' => 'Krobo']],
            ['Brass Pendant Necklace', 40, 75, 1, 5, 'pcs', ['bead_type' => 'Brass']],
        ],
        'Bracelets' => [
            ['Bead Bracelet', 8, 15, 1, 20, 'pair', ['colour' => 'Multi']],
            ['Wooden Bead Bracelet', 6, 12, 1, 20, 'pcs', ['bead_type' => 'Wooden']],
            ['Bead Earrings', 7, 14, 1, 20, 'pair', []],
        ],
        'Supplies' => [
            ['Bead Thread', 3, 6, 1, 30, 'roll', []],
            ['Elastic Cord', 4, 8, 1, 30, 'roll', []],
            ['Clasps', 5, 10, 1, 20, 'pack', []],
        ],
    ],
    'agro' => [
        'Seeds' => [['Hybrid Maize Seed 2kg', 85, 115, 0, 20], ['Tomato Seed (Pectomech)', 45, 65, 0, 15], ['Pepper Seed (Legon 18)', 40, 58, 0, 15]],
        'Fertilizer' => [['NPK 15-15-15 (50kg)', 380, 460, 0, 10], ['Urea (50kg)', 360, 435, 0, 10], ['Foliar Fertilizer 1L', 55, 78, 0, 15]],
        'Chemicals' => [['Herbicide (Glyphosate) 1L', 48, 68, 1, 20], ['Insecticide 1L', 65, 92, 1, 15], ['Fungicide 500g', 42, 60, 1, 15]],
        'Tools' => [['Cutlass', 35, 52, 1, 20], ['Hoe', 40, 58, 1, 15], ['Knapsack Sprayer 16L', 210, 290, 1, 6], ['Wellington Boots', 75, 110, 1, 10]],
    ],
];

/* ------------------------------------------------------------------ shops */
// Branch rows: [city, region, area]. The first row describes the existing first branch for old shops.
$shops = [
    ['slug' => 'kumasi-fresh-mart', 'plan' => 2, 'catalogue' => 'grocery', 'branch_wh' => true, 'branches' => [
        ['Kumasi (Adum)', 'Ashanti', 'Adum, Kumasi'], ['Kejetia', 'Ashanti', 'Kejetia Market, Kumasi'], ['Asokwa', 'Ashanti', 'Asokwa, Kumasi']]],
    ['slug' => 'tamale-hardware', 'plan' => 2, 'catalogue' => 'hardware', 'branch_wh' => true, 'branches' => [
        ['Tamale', 'Northern', 'Aboabo, Tamale'], ['Bolgatanga', 'Upper East', 'Commercial St, Bolgatanga'], ['Yendi', 'Northern', 'Main Road, Yendi']]],
    ['slug' => 'cape-coast-pharmacy', 'plan' => 3, 'catalogue' => 'pharmacy', 'branch_wh' => true, 'branches' => []],
    ['slug' => 'ho-provision-store', 'plan' => 1, 'catalogue' => 'provisions', 'branch_wh' => false, 'keep_status' => true, 'branches' => []],
    ['slug' => 'accra-electronics-hub', 'plan' => 3, 'catalogue' => 'electronics', 'branch_wh' => true, 'create' => [
        'shop_name' => 'Accra Electronics Hub', 'owner_name' => 'Nana Kwame Asante', 'city' => 'Accra', 'region' => 'Greater Accra',
        'branch_name' => 'Accra Electronics Hub — Accra Mall', 'phone' => '233302777100'], 'branches' => [
        ['Accra Mall', 'Greater Accra', 'Accra Mall, Spintex Rd'], ['Kumasi (Asafo)', 'Ashanti', 'Asafo Market, Kumasi'], ['Takoradi', 'Western', 'Market Circle, Takoradi'],
        ['Tamale', 'Northern', 'Hospital Rd, Tamale'], ['Koforidua', 'Eastern', 'Central Market, Koforidua'], ['Sunyani', 'Bono', 'Sunyani Main St']]],
    ['slug' => 'koforidua-agro-supplies', 'plan' => 2, 'catalogue' => 'agro', 'branch_wh' => true, 'create' => [
        'shop_name' => 'Koforidua Agro Supplies', 'owner_name' => 'Gifty Ampofo', 'city' => 'Koforidua', 'region' => 'Eastern',
        'branch_name' => 'Koforidua Agro Supplies — Koforidua', 'phone' => '233342888200'], 'branches' => [
        ['Koforidua', 'Eastern', 'Jackson Park, Koforidua'], ['Nkawkaw', 'Eastern', 'Lorry Station, Nkawkaw'], ['Suhum', 'Eastern', 'Accra-Kumasi Rd, Suhum']]],
    ['slug' => 'krobo-beads-house', 'plan' => 2, 'catalogue' => 'beads', 'branch_wh' => true, 'create' => [
        'shop_name' => 'Krobo Beads House', 'owner_name' => 'Akweley Tetteh', 'city' => 'Odumase Krobo', 'region' => 'Eastern',
        'branch_name' => 'Krobo Beads House — Odumase', 'phone' => '233342999300', 'business_type' => 'beads_crafts'], 'branches' => [
        ['Odumase Krobo', 'Eastern', 'Bead Market, Odumase Krobo'], ['Accra (Makola)', 'Greater Accra', 'Makola Market, Accra'], ['Kumasi (Kejetia)', 'Ashanti', 'Kejetia Market, Kumasi']]],
];

$firstNames = ['Akua', 'Kwabena', 'Adwoa', 'Yaw', 'Esi', 'Kofi', 'Ama', 'Kwaku', 'Afua', 'Kojo', 'Abena', 'Fiifi', 'Akosua', 'Nana', 'Selorm', 'Mawuli', 'Zainab', 'Issah', 'Comfort', 'Ebo'];
$lastNames = ['Boateng', 'Owusu', 'Mensah', 'Agyeman', 'Quaye', 'Addo', 'Ofori', 'Tetteh', 'Darko', 'Amponsah', 'Badu', 'Nkansah', 'Frimpong', 'Ansah', 'Dzokoto', 'Fuseini', 'Yakubu', 'Asare', 'Ocran', 'Sackey'];
$businesses = ['Enterprise', 'Ventures', 'Trading', 'Company Ltd', 'Supplies'];

$slugCity = static fn (string $c): string => trim((string) preg_replace('/[^a-z0-9]+/', '', strtolower((string) preg_replace('/\(.*\)/', '', $c))));

/**
 * Writes demo cash/MoMo sales for every branch from $fromD days ago down to $toD days ago (0 = today, up to now),
 * keeps product_stock and stock_movements in step, then rebuilds daily_sales_summary for the shop.
 * @return array{0:int,1:float} sales written, gross value
 */
function demoSales(int $sid, string $prefix, array $branchIds, array $cashiersAt, array $customerIds, int $ownerId, int $fromD, int $toD): array
{
    $now = new DateTimeImmutable('now', new DateTimeZone('Africa/Accra'));
    $money = static fn (float $v): string => number_format(round($v, 2), 2, '.', '');
    $pick = static fn (array $a) => $a[mt_rand(0, count($a) - 1)];
    $products = DB::all('SELECT p.id, p.sku, p.barcode, p.name, p.unit, p.buy_price, p.sell_price, tc.code tax_code, tc.treatment
                         FROM products p JOIN tax_classes tc ON tc.id = p.tax_class_id WHERE p.shop_id = :s AND p.status = \'active\' AND p.deleted_at IS NULL', ['s' => $sid]);
    $components = DB::all("SELECT id, code, name, rate FROM tax_components WHERE shop_id = :s AND is_active = 1 AND code IN ('VAT','NHIL','GETF') ORDER BY sort_order", ['s' => $sid]);
    $stock = [];
    foreach (DB::all('SELECT product_id, location_id, qty FROM product_stock WHERE shop_id = :s', ['s' => $sid]) as $r) {
        $stock[$r['product_id'] . ':' . $r['location_id']] = (float) $r['qty'];
    }
    $devices = [];
    foreach (DB::all("SELECT id, location_id FROM devices WHERE shop_id = :s AND type = 'pos_till'", ['s' => $sid]) as $d) {
        $devices[(int) $d['location_id']] = (int) $d['id'];
    }
    $saleNext = (int) DB::value("SELECT next_value FROM shop_sequences WHERE shop_id = :s AND seq_name = 'sale'", ['s' => $sid]);
    $restockRef = 900000 + $sid * 10000;
    $saleCount = 0;
    $gmv = 0.0;
    $customerIds = $customerIds ?: [null];

    for ($d = $fromD; $d >= $toD && $products; $d--) {
        $date = $now->setTime(0, 0)->modify("-$d days");
        $isToday = $d === 0;
        $weekday = (int) $date->format('N');
        DB::transaction(static function () use ($sid, $prefix, $date, $isToday, $weekday, $now, $branchIds, $cashiersAt, $devices, $products, $components,
            $customerIds, &$stock, &$saleNext, &$restockRef, &$saleCount, &$gmv, $pick, $money, $ownerId): void {
            foreach ($branchIds as $bi => $loc) {
                $base = ($bi === 0 ? 9 : 6) + ($weekday >= 5 ? 4 : 0);
                $n = $isToday ? max(2, (int) ($base * min(1, max(0.1, ((int) $now->format('G') - 8) / 12)))) : $base + mt_rand(-2, 3);
                $staff = $cashiersAt[$loc] ?: [$ownerId];
                for ($k = 0; $k < $n; $k++) {
                    $ts = $date->setTime(min(19, 8 + (int) floor(11 * $k / max(1, $n)) + mt_rand(0, 1)), mt_rand(0, 59), mt_rand(0, 59));
                    if ($isToday && $ts > $now) {
                        $ts = $now->modify('-' . mt_rand(1, 50) . ' minutes');
                    }
                    $lines = [];
                    foreach ((array) array_rand($products, min(mt_rand(1, 100) <= 60 ? mt_rand(1, 2) : mt_rand(3, 4), count($products))) as $idx) {
                        $p = $products[$idx];
                        $q = (float) ((float) $p['sell_price'] > 150 ? 1 : mt_rand(1, (float) $p['sell_price'] < 10 ? 6 : 3));
                        $key = $p['id'] . ':' . $loc;
                        if (($stock[$key] ?? 0) < $q) {
                            $add = max(12.0, $q * 10);
                            $stock[$key] = ($stock[$key] ?? 0) + $add;
                            DB::exec('INSERT INTO product_stock (shop_id, product_id, location_id, qty, reorder_level, updated_at) VALUES (:s, :p, :l, :q, 0, :t)
                                      ON DUPLICATE KEY UPDATE qty = VALUES(qty), updated_at = VALUES(updated_at)',
                                ['s' => $sid, 'p' => $p['id'], 'l' => $loc, 'q' => $stock[$key], 't' => $ts->format('Y-m-d H:i:s')]);
                            DB::insert('stock_movements', ['shop_id' => $sid, 'product_id' => $p['id'], 'location_id' => $loc, 'qty_change' => $add,
                                'qty_after' => $stock[$key], 'unit_cost' => $p['buy_price'], 'type' => 'purchase_receive', 'reference_type' => 'demo_restock',
                                'reference_id' => $restockRef++, 'reason' => 'Demo restock', 'user_id' => $ownerId,
                                'created_at' => $ts->modify('-5 minutes')->format('Y-m-d H:i:s')]);
                        }
                        $lines[] = [$p, $q];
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
                                $taxByComp[$c['id']] ??= ['c' => $c, 'base' => 0.0, 'amt' => 0.0];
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
                    $saleNo = $prefix . '-' . str_pad((string) $saleNext++, 6, '0', STR_PAD_LEFT);
                    $tsS = $ts->format('Y-m-d H:i:s');
                    $saleId = DB::insert('sales', [
                        'shop_id' => $sid, 'sale_no' => $saleNo, 'sale_type' => 'sale', 'location_id' => $loc, 'device_id' => $devices[$loc] ?? null,
                        'cashier_user_id' => $pick($staff), 'customer_id' => mt_rand(1, 100) <= 25 ? $pick($customerIds) : null, 'client_uuid' => Uuid::v4(),
                        'channel' => 'online', 'prices_include_tax' => 1, 'subtotal' => $money($subtotal), 'net_total' => $money($netTotal),
                        'tax_total' => $money($taxTotal), 'total' => $money($total), 'amount_paid' => $money($tendered), 'change_given' => $money($tendered - $total),
                        'cost_total' => $money($costTotal), 'profit_total' => $money($netTotal - $costTotal), 'verify_key_id' => 'r1',
                        'public_token' => bin2hex(random_bytes(16)), 'business_date' => $date->format('Y-m-d'), 'created_at' => $tsS, 'synced_at' => $tsS,
                    ]);
                    foreach ($items as $it) {
                        $p = $it['p'];
                        DB::insert('sale_items', [
                            'shop_id' => $sid, 'sale_id' => $saleId, 'line_no' => $it['line'], 'product_id' => $p['id'], 'sku' => $p['sku'], 'barcode' => $p['barcode'],
                            'name' => $p['name'], 'unit' => $p['unit'], 'qty' => $it['q'], 'unit_price' => $p['sell_price'], 'list_price' => $p['sell_price'],
                            'line_gross' => $money($it['gross']), 'net_amount' => $money($it['net']), 'tax_amount' => $money($it['tax']), 'line_total' => $money($it['gross']),
                            'unit_cost' => $p['buy_price'], 'cost_total' => $money($it['cost']), 'tax_class_code' => $p['tax_code'], 'tax_treatment' => $p['treatment'],
                            'tax_breakdown' => json_encode($it['breakdown']), 'created_at' => $tsS,
                        ]);
                        $key = $p['id'] . ':' . $loc;
                        $stock[$key] -= $it['q'];
                        DB::insert('stock_movements', ['shop_id' => $sid, 'product_id' => $p['id'], 'location_id' => $loc, 'qty_change' => -$it['q'],
                            'qty_after' => $stock[$key], 'unit_cost' => $p['buy_price'], 'type' => 'sale', 'reference_type' => 'sale', 'reference_id' => $saleId,
                            'reason' => $saleNo, 'user_id' => $ownerId, 'device_id' => $devices[$loc] ?? null, 'created_at' => $tsS]);
                        DB::exec('UPDATE product_stock SET qty = :q, updated_at = :t WHERE shop_id = :s AND product_id = :p AND location_id = :l',
                            ['q' => $stock[$key], 't' => $tsS, 's' => $sid, 'p' => $p['id'], 'l' => $loc]);
                    }
                    foreach ($taxByComp as $tc) {
                        DB::insert('sale_taxes', ['shop_id' => $sid, 'sale_id' => $saleId, 'tax_component_id' => $tc['c']['id'], 'code' => $tc['c']['code'],
                            'name' => $tc['c']['name'], 'rate' => $tc['c']['rate'], 'taxable_amount' => $money($tc['base']), 'tax_amount' => $money($tc['amt'])]);
                    }
                    DB::insert('sale_payments', ['shop_id' => $sid, 'sale_id' => $saleId, 'client_payment_uuid' => Uuid::v4(), 'method' => $method,
                        'amount' => $money($total), 'tendered' => $method === 'cash' ? $money($tendered) : null, 'change_given' => $money($tendered - $total),
                        'momo_network' => $method === 'momo' ? $pick(['mtn', 'mtn', 'telecel', 'at']) : null,
                        'payer_phone' => $method === 'momo' ? '23324' . mt_rand(1000000, 9999999) : null,
                        'provider_reference' => $method === 'cash' ? null : 'MOMO-DEMO-' . $saleId, 'created_at' => $tsS]);
                    $saleCount++;
                    $gmv += $total;
                }
            }
        });
    }
    DB::exec("UPDATE shop_sequences SET next_value = :v WHERE shop_id = :s AND seq_name = 'sale'", ['v' => $saleNext, 's' => $sid]);

    DB::exec('DELETE FROM daily_sales_summary WHERE shop_id = :s', ['s' => $sid]);
    foreach (DB::all("SELECT location_id, business_date, SUM(total) gross, SUM(discount_total) disc, SUM(tax_total) tax, SUM(net_total) net,
                             SUM(cost_total) cost, SUM(profit_total) profit, COUNT(*) n
                      FROM sales WHERE shop_id = :s AND sale_type = 'sale' GROUP BY location_id, business_date", ['s' => $sid]) as $g) {
        $p = ['s' => $sid, 'l' => (int) $g['location_id'], 'd' => $g['business_date']];
        $byMethod = [];
        foreach (DB::all('SELECT sp.method, SUM(sp.amount) amt FROM sale_payments sp JOIN sales s ON s.id = sp.sale_id
                          WHERE s.shop_id = :s AND s.location_id = :l AND s.business_date = :d GROUP BY sp.method', $p) as $m) {
            $byMethod[$m['method']] = (string) $m['amt'];
        }
        DB::insert('daily_sales_summary', ['shop_id' => $sid, 'location_id' => (int) $g['location_id'], 'summary_date' => $g['business_date'],
            'gross' => $g['gross'], 'discounts' => $g['disc'], 'tax' => $g['tax'], 'net' => $g['net'], 'cost' => $g['cost'], 'profit' => $g['profit'],
            'refunds' => 0, 'txn_count' => (int) $g['n'],
            'items_sold' => (string) DB::value('SELECT COALESCE(SUM(i.qty), 0) FROM sale_items i JOIN sales s ON s.id = i.sale_id
                                                WHERE s.shop_id = :s AND s.location_id = :l AND s.business_date = :d', $p),
            'by_payment_method' => json_encode($byMethod), 'rebuilt_at' => DB::now()]);
    }
    return [$saleCount, $gmv];
}

foreach ($shops as $si => $cfg) {
    $slug = $cfg['slug'];
    $sid = (int) (DB::value('SELECT id FROM shops WHERE slug = :s', ['s' => $slug]) ?? 0);

    if ($sid === 0 && isset($cfg['create'])) {
        $res = DB::transaction(static fn () => ShopProvisioner::create($cfg['create'] + [
            'slug' => $slug, 'email' => 'owner@' . $slug . '.test', 'password' => 'Password@123', 'plan_id' => $cfg['plan'], 'billing_cycle' => 'monthly',
        ], 'platform_admin', 1));
        $sid = (int) $res['shop_id'];
        // ShopProvisioner hashes the password itself; reuse it so every demo login matches.
        echo "  * created shop $slug (#$sid)\n";
    }
    if ($sid === 0) {
        echo "  - $slug not found, skipped\n";
        continue;
    }
    if (DB::value("SELECT next_value FROM shop_sequences WHERE shop_id = :s AND seq_name = 'demo_seeded'", ['s' => $sid]) !== null) {
        echo "  - $slug already has demo data, skipped\n";
        continue;
    }
    $shop = DB::one('SELECT * FROM shops WHERE id = :s', ['s' => $sid]);
    $prefix = (string) $shop['sku_prefix'];
    $domain = $slug . '.test';
    echo "Filling {$shop['name']} (#$sid, $prefix)…\n";

    /* ---------- shop status, plan, owner, tax, categories ---------- */
    DB::transaction(static function () use ($sid, $cfg, $now, $shop): void {
        if (empty($cfg['keep_status'])) {
            DB::exec("UPDATE shops SET status = 'active', approved_at = COALESCE(approved_at, :n), suspended_at = NULL, suspended_reason = NULL WHERE id = :s",
                ['n' => DB::now(), 's' => $sid]);
            $sub = DB::one('SELECT id, status FROM subscriptions WHERE shop_id = :s ORDER BY id DESC LIMIT 1', ['s' => $sid]);
            $start = $now->modify('-' . mt_rand(3, 20) . ' days');
            $end = $start->modify('+1 month');
            $amount = (string) DB::value('SELECT price_monthly FROM plans WHERE id = :p', ['p' => $cfg['plan']]);
            DB::exec("UPDATE subscriptions SET plan_id = :p, status = 'active', billing_cycle = 'monthly', trial_ends_at = NULL,
                      current_period_start = :a, current_period_end = :b, grace_ends_at = :g, auto_renew = 1 WHERE id = :id",
                ['p' => $cfg['plan'], 'a' => $start->format('Y-m-d H:i:s'), 'b' => $end->format('Y-m-d H:i:s'),
                 'g' => $end->modify('+3 days')->format('Y-m-d H:i:s'), 'id' => $sub['id']]);
            DB::insert('payments', ['shop_id' => $sid, 'subscription_id' => (int) $sub['id'], 'plan_id' => $cfg['plan'], 'billing_cycle' => 'monthly',
                'reference' => 'MOCK-DEMO-SHOP-' . str_pad((string) $sid, 6, '0', STR_PAD_LEFT), 'gateway' => 'mock', 'channel' => 'momo', 'momo_network' => 'mtn',
                'payer_phone' => '2332440' . str_pad((string) $sid, 5, '0', STR_PAD_LEFT), 'amount' => $amount, 'currency' => 'GHS', 'status' => 'paid',
                'gateway_transaction_id' => 'MOCKTXN-DEMO-SHOP-' . $sid, 'gateway_response' => json_encode(['status' => 'success', 'note' => 'demo']),
                'period_start' => $start->format('Y-m-d H:i:s'), 'period_end' => $end->format('Y-m-d H:i:s'),
                'paid_at' => $start->format('Y-m-d H:i:s'), 'verified_at' => $start->format('Y-m-d H:i:s'), 'activated_at' => $start->format('Y-m-d H:i:s')]);
            DB::insert('subscription_events', ['shop_id' => $sid, 'subscription_id' => (int) $sub['id'], 'from_status' => $sub['status'], 'to_status' => 'active',
                'plan_id' => $cfg['plan'], 'reason' => 'Subscribed (demo)', 'actor_type' => 'system']);
        }
        // Demo owners sign in with the password only (they can enrol MFA under Security).
        DB::exec('UPDATE users SET mfa_enabled = 0 WHERE shop_id = :s AND id = :u AND NOT EXISTS (SELECT 1 FROM mfa_secrets m WHERE m.user_id = :u2)',
            ['s' => $sid, 'u' => (int) $shop['owner_user_id'], 'u2' => (int) $shop['owner_user_id']]);

        if (DB::value('SELECT COUNT(*) FROM tax_components WHERE shop_id = :s', ['s' => $sid]) == 0) {
            $ids = [];
            foreach ([['VAT', 'Value Added Tax', '15.0000', 1], ['NHIL', 'National Health Insurance Levy', '2.5000', 2], ['GETF', 'GETFund Levy', '2.5000', 3]] as [$c, $n, $r, $o]) {
                $ids[] = DB::insert('tax_components', ['shop_id' => $sid, 'code' => $c, 'name' => $n, 'rate' => $r, 'calc_base' => 'net', 'sort_order' => $o]);
            }
            $std = DB::insert('tax_classes', ['shop_id' => $sid, 'code' => 'standard', 'name' => 'Standard rated', 'treatment' => 'taxable', 'is_default' => 1]);
            DB::insert('tax_classes', ['shop_id' => $sid, 'code' => 'exempt', 'name' => 'Exempt', 'treatment' => 'exempt', 'is_default' => 0]);
            DB::insert('tax_classes', ['shop_id' => $sid, 'code' => 'zero_rated', 'name' => 'Zero rated', 'treatment' => 'zero_rated', 'is_default' => 0]);
            foreach ($ids as $c) {
                DB::exec('INSERT INTO tax_class_components (shop_id, tax_class_id, tax_component_id) VALUES (:s, :c, :t)', ['s' => $sid, 'c' => $std, 't' => $c]);
            }
        }
        if (DB::value('SELECT COUNT(*) FROM expense_categories WHERE shop_id = :s', ['s' => $sid]) == 0) {
            foreach (['Rent', 'Utilities (ECG / Water)', 'Transport & Fuel', 'Salaries & Wages', 'Repairs & Maintenance', 'Miscellaneous'] as $n) {
                DB::insert('expense_categories', ['shop_id' => $sid, 'name' => $n]);
            }
        }
        $sequences = ['sku' => 1, 'sale' => 1, 'transfer' => 1, 'po' => 1, 'grn' => 1, 'audit' => 1, 'adjustment' => 1, 'staff' => 2, 'supplier_invoice' => 1];
        foreach ($sequences as $k => $v) {
            if (DB::value('SELECT next_value FROM shop_sequences WHERE shop_id = :s AND seq_name = :k', ['s' => $sid, 'k' => $k]) === null) {
                DB::insert('shop_sequences', ['shop_id' => $sid, 'seq_name' => $k, 'next_value' => $v]);
            }
        }
    });

    /* ---------- branch network ---------- */
    DB::transaction(static function () use ($sid, $cfg, $prefix, $now): void {
        $existing = DB::all("SELECT b.id branch_id, b.location_id, b.city FROM branches b WHERE b.shop_id = :s ORDER BY b.id", ['s' => $sid]);
        $codeN = (int) DB::value("SELECT COUNT(*) FROM locations WHERE shop_id = :s", ['s' => $sid]) + 1;
        $nextCode = static function (string $kind) use (&$codeN, $prefix, $sid): string {
            do {
                $code = $kind . '-' . $prefix . '-' . str_pad((string) $codeN++, 3, '0', STR_PAD_LEFT);
            } while (DB::value('SELECT id FROM locations WHERE shop_id = :s AND code = :c', ['s' => $sid, 'c' => $code]) !== null);
            return $code;
        };
        foreach (array_slice($cfg['branches'], count($existing)) as $i => [$city, $region, $area]) {
            $opened = $now->modify('-' . (45 + $i * 15) . ' days')->format('Y-m-d H:i:s');
            $name = DB::value('SELECT name FROM shops WHERE id = :s', ['s' => $sid]) . ' — ' . $city;
            $loc = DB::insert('locations', ['shop_id' => $sid, 'type' => 'branch', 'name' => $name, 'code' => $nextCode('BR'), 'address' => $area,
                'city' => $city, 'created_at' => $opened]);
            $bid = DB::insert('branches', ['shop_id' => $sid, 'location_id' => $loc, 'name' => $name, 'city' => $city, 'region' => $region,
                'opening_time' => '08:00:00', 'closing_time' => '19:00:00', 'created_at' => $opened]);
            $existing[] = ['branch_id' => $bid, 'location_id' => $loc, 'city' => $city];
        }
        if ($cfg['branch_wh']) {
            foreach ($existing as $b) {
                $has = DB::value("SELECT id FROM locations WHERE shop_id = :s AND type = 'branch_warehouse' AND branch_id = :b", ['s' => $sid, 'b' => $b['branch_id']]);
                if ($has === null) {
                    $city = (string) ($b['city'] ?: 'Branch');
                    DB::insert('locations', ['shop_id' => $sid, 'type' => 'branch_warehouse', 'name' => $city . ' Store Room', 'code' => $nextCode('WH'),
                        'branch_id' => (int) $b['branch_id'], 'city' => $city]);
                }
            }
        }
    });
    $locations = DB::all("SELECT l.id, l.type, l.name, l.city, l.branch_id, b.id own_branch_id FROM locations l LEFT JOIN branches b ON b.location_id = l.id
                          WHERE l.shop_id = :s AND l.is_active = 1 AND l.deleted_at IS NULL ORDER BY l.id", ['s' => $sid]);
    $branchLocs = array_values(array_filter($locations, static fn ($l) => $l['type'] === 'branch'));
    $mainWh = array_values(array_filter($locations, static fn ($l) => $l['type'] === 'main_warehouse'))[0] ?? null;
    $whByBranch = [];
    foreach ($locations as $l) {
        if ($l['type'] === 'branch_warehouse') {
            $whByBranch[(int) $l['branch_id']] = (int) $l['id'];
        }
    }

    /* ---------- staff ---------- */
    $roles = [];
    foreach (DB::all('SELECT id, name FROM roles WHERE shop_id = :s', ['s' => $sid]) as $r) {
        $roles[$r['name']] = (int) $r['id'];
    }
    $cashiersAt = [];
    $staffLog = [];
    DB::transaction(static function () use ($sid, $prefix, $domain, $roles, $branchLocs, $mainWh, $whByBranch, $password, $managerPin, $cashierPin,
        $firstNames, $lastNames, $slugCity, $si, &$cashiersAt, &$staffLog): void {
        $next = (int) DB::value("SELECT next_value FROM shop_sequences WHERE shop_id = :s AND seq_name = 'staff'", ['s' => $sid]);
        $nameN = $si * 3;
        $phoneN = 1;
        $add = static function (string $email, string $role, array $locs, array $pin) use ($sid, $prefix, $roles, $password, $firstNames, $lastNames,
            &$next, &$nameN, &$phoneN, &$staffLog): ?int {
            if (DB::value('SELECT id FROM users WHERE shop_id = :s AND email = :e', ['s' => $sid, 'e' => $email]) !== null || !isset($roles[$role])) {
                return null;
            }
            $name = $firstNames[$nameN % count($firstNames)] . ' ' . $lastNames[($nameN * 7 + 3) % count($lastNames)];
            $nameN++;
            $staffNo = $prefix . '-S' . str_pad((string) $next++, 3, '0', STR_PAD_LEFT);
            $uid = DB::insert('users', ['shop_id' => $sid, 'staff_no' => $staffNo, 'name' => $name, 'email' => $email,
                'phone' => '2332' . str_pad((string) $sid, 2, '0', STR_PAD_LEFT) . str_pad((string) $phoneN++, 6, '0', STR_PAD_LEFT),
                'password_hash' => $password, 'role_id' => $roles[$role], 'status' => 'active', 'mfa_enabled' => 0, 'password_changed_at' => DB::now()] + $pin);
            foreach (array_values(array_unique($locs)) as $n => $l) {
                DB::insert('user_locations', ['shop_id' => $sid, 'user_id' => $uid, 'location_id' => $l, 'is_primary' => $n === 0 ? 1 : 0]);
            }
            $staffLog[] = "$staffNo $role $email";
            return $uid;
        };
        if ($mainWh !== null) {
            $wm = $add('warehouse@' . $domain, 'Warehouse Manager', [(int) $mainWh['id']], $managerPin);
            if ($wm !== null) {
                DB::exec('UPDATE locations SET manager_user_id = :u WHERE shop_id = :s AND id = :l', ['u' => $wm, 's' => $sid, 'l' => $mainWh['id']]);
            }
        }
        $add('accounts@' . $domain, 'Accountant', [], []);
        foreach ($branchLocs as $b) {
            $c = $slugCity((string) ($b['city'] ?: $b['name'])) ?: 'branch' . $b['id'];
            $wh = $whByBranch[(int) $b['own_branch_id']] ?? null;
            $m = $add($c . '.manager@' . $domain, 'Branch Manager', array_filter([(int) $b['id'], $wh]), $managerPin);
            $k = $add($c . '.cashier@' . $domain, 'Cashier', [(int) $b['id']], $cashierPin);
            if ($m !== null) {
                DB::exec('UPDATE locations SET manager_user_id = :u WHERE shop_id = :s AND id IN (:a, :b)', ['u' => $m, 's' => $sid, 'a' => $b['id'], 'b' => $wh ?? $b['id']]);
                DB::exec('UPDATE branches SET manager_user_id = :u WHERE shop_id = :s AND location_id = :l', ['u' => $m, 's' => $sid, 'l' => $b['id']]);
                DB::insert('devices', ['shop_id' => $sid, 'location_id' => (int) $b['id'], 'device_uuid' => Uuid::v4(), 'type' => 'pos_till',
                    'name' => trim((string) ($b['city'] ?: $b['name'])) . ' Till 1', 'status' => 'active', 'platform' => 'web',
                    'registered_by_user_id' => $m, 'registered_at' => DB::now()]);
            }
            $cashiersAt[(int) $b['id']] = array_values(array_filter([$k, $m]));
        }
        DB::exec("UPDATE shop_sequences SET next_value = :v WHERE shop_id = :s AND seq_name = 'staff'", ['v' => $next, 's' => $sid]);
    });
    foreach ($branchLocs as $b) {
        if (empty($cashiersAt[(int) $b['id']])) {
            $cashiersAt[(int) $b['id']] = array_map('intval', DB::column('SELECT user_id FROM user_locations WHERE shop_id = :s AND location_id = :l', ['s' => $sid, 'l' => $b['id']])) ?: [(int) $shop['owner_user_id']];
        }
    }
    echo '  + ' . count($staffLog) . " staff\n";

    /* ---------- catalogue + opening stock ---------- */
    $std = (int) DB::value("SELECT id FROM tax_classes WHERE shop_id = :s AND code = 'standard'", ['s' => $sid]);
    $exempt = (int) DB::value("SELECT id FROM tax_classes WHERE shop_id = :s AND code = 'exempt'", ['s' => $sid]);
    $ownerId = (int) $shop['owner_user_id'];
    DB::transaction(static function () use ($sid, $prefix, $catalogues, $cfg, $locations, $std, $exempt, $ownerId, $now): void {
        $sku = (int) DB::value("SELECT next_value FROM shop_sequences WHERE shop_id = :s AND seq_name = 'sku'", ['s' => $sid]);
        $order = (int) DB::value('SELECT COALESCE(MAX(sort_order), 0) FROM categories WHERE shop_id = :s', ['s' => $sid]);
        foreach ($catalogues[$cfg['catalogue']] as $cat => $items) {
            $catId = (int) (DB::value('SELECT id FROM categories WHERE shop_id = :s AND name = :n', ['s' => $sid, 'n' => $cat])
                ?? DB::insert('categories', ['shop_id' => $sid, 'name' => $cat, 'sort_order' => ++$order]));
            $byName = [];
            foreach ($items as $item) {
                [$name, $buy, $sell, $taxable, $reorder] = $item;
                $parentId = isset($item[8]) ? ($byName[$item[8]] ?? null) : null;
                $code = $prefix . '-' . str_pad((string) $sku++, 4, '0', STR_PAD_LEFT);
                $created = $now->modify('-60 days')->format('Y-m-d H:i:s');
                $pid = DB::insert('products', ['shop_id' => $sid, 'sku' => $code, 'barcode' => $code, 'name' => $name, 'category_id' => $catId, 'unit' => $item[5] ?? 'pcs',
                    'attributes' => !empty($item[6]) ? json_encode($item[6]) : null, 'parent_id' => $parentId, 'variant_label' => $item[7] ?? null,
                    'buy_price' => number_format($buy, 2, '.', ''), 'sell_price' => number_format($sell, 2, '.', ''), 'tax_class_id' => $taxable ? $std : $exempt,
                    'status' => 'active', 'default_reorder_level' => $reorder, 'catalog_version' => 1, 'created_by' => $ownerId, 'created_at' => $created]);
                $byName[$name] = $pid;
                DB::insert('price_history', ['shop_id' => $sid, 'product_id' => $pid, 'new_buy' => $buy, 'new_sell' => $sell, 'source' => 'system',
                    'reason' => 'Initial price (demo)', 'changed_by' => $ownerId, 'changed_at' => $created]);
                foreach ($locations as $l) {
                    $qty = match ($l['type']) { 'main_warehouse' => $reorder * 12, 'branch_warehouse' => $reorder * 3, default => $reorder * 4 };
                    DB::insert('product_stock', ['shop_id' => $sid, 'product_id' => $pid, 'location_id' => (int) $l['id'], 'qty' => $qty,
                        'reorder_level' => $l['type'] === 'main_warehouse' ? $reorder * 2 : $reorder, 'updated_at' => $created]);
                    DB::insert('stock_movements', ['shop_id' => $sid, 'product_id' => $pid, 'location_id' => (int) $l['id'], 'qty_change' => $qty,
                        'qty_after' => $qty, 'unit_cost' => $buy, 'type' => 'opening', 'reference_type' => 'opening', 'reference_id' => $pid,
                        'reason' => 'Opening stock (demo)', 'user_id' => $ownerId, 'created_at' => $created]);
                }
            }
        }
        DB::exec("UPDATE shop_sequences SET next_value = :v WHERE shop_id = :s AND seq_name = 'sku'", ['v' => $sku, 's' => $sid]);
        DB::exec('UPDATE shops SET catalog_version = catalog_version + 1 WHERE id = :s', ['s' => $sid]);
    });

    /* ---------- customers ---------- */
    $customerIds = [];
    DB::transaction(static function () use ($sid, $firstNames, $lastNames, $businesses, $branchLocs, $ownerId, &$customerIds): void {
        for ($i = 0; $i < 12; $i++) {
            $isBiz = $i < 3;
            $last = $lastNames[($i * 3 + $sid) % count($lastNames)];
            $name = $isBiz ? $firstNames[($i + $sid) % count($firstNames)] . ' ' . $last . ' ' . $businesses[$i % count($businesses)]
                           : $firstNames[($i * 5 + $sid) % count($firstNames)] . ' ' . $last;
            $customerIds[] = DB::insert('customers', ['shop_id' => $sid, 'name' => $name,
                'phone' => '2335' . str_pad((string) $sid, 2, '0', STR_PAD_LEFT) . str_pad((string) ($i + 1), 6, '0', STR_PAD_LEFT),
                'address' => $branchLocs[$i % max(1, count($branchLocs))]['city'] ?? null, 'credit_limit' => $isBiz ? number_format(2000 + $i * 1500, 2, '.', '') : '0.00',
                'marketing_consent' => $i % 3 === 0 ? 1 : 0, 'consent_at' => $i % 3 === 0 ? DB::now() : null, 'created_by' => $ownerId,
                'notes' => $isBiz ? 'Trade account — credit at the warehouse only' : null]);
        }
    });

    /* ---------- sales ---------- */
    $branchIds = array_map(static fn ($b) => (int) $b['id'], $branchLocs);
    $stopDaysAgo = !empty($cfg['keep_status']) && $shop['status'] === 'suspended' ? 30 : 0; // a suspended shop stopped trading when it lapsed
    [$saleCount, $gmv] = demoSales($sid, $prefix, $branchIds, $cashiersAt, $customerIds, $ownerId, $days - 1 + $stopDaysAgo, $stopDaysAgo);
    echo "  + $saleCount sales (₵" . number_format($gmv, 2) . ")\n";

    /* ---------- expenses ---------- */
    $cats = array_map('intval', DB::column('SELECT id FROM expense_categories WHERE shop_id = :s ORDER BY id', ['s' => $sid]));
    DB::transaction(static function () use ($sid, $branchLocs, $cats, $cashiersAt, $ownerId, $now): void {
        $rows = [[0, 1800.00, 'Landlord — monthly rent', 'bank'], [1, 320.00, 'ECG Prepaid', 'momo'], [2, 150.00, 'Delivery fuel', 'cash'], [5, 45.00, 'Cleaning materials', 'cash']];
        foreach ($branchLocs as $b) {
            foreach ($rows as $i => [$cat, $amt, $payee, $method]) {
                $day = $now->modify('-' . ($i * 6 + 2) . ' days');
                DB::insert('expenses', ['shop_id' => $sid, 'location_id' => (int) $b['id'], 'category_id' => $cats[$cat] ?? $cats[0], 'amount' => $amt,
                    'expense_date' => $day->format('Y-m-d'), 'payee' => $payee, 'payment_method' => $method, 'description' => $payee,
                    'status' => $i === 3 ? 'pending' : 'approved', 'client_uuid' => Uuid::v4(), 'created_by' => end($cashiersAt[(int) $b['id']]) ?: $ownerId,
                    'approved_by' => $i === 3 ? null : $ownerId, 'approved_at' => $i === 3 ? null : $day->format('Y-m-d 12:00:00'),
                    'created_at' => $day->format('Y-m-d 11:00:00')]);
            }
        }
    });

    DB::exec("INSERT INTO shop_sequences (shop_id, seq_name, next_value) VALUES (:s, 'demo_seeded', 1)", ['s' => $sid]);
    $nb = count($branchLocs);
    $nw = count(array_filter($locations, static fn ($l) => $l['type'] !== 'branch'));
    echo "  = $nb branches, $nw warehouses. Owner login: owner@$domain / Password@123\n";
}

/* ------------------------------------------------------------------ top-up: keep every demo shop trading up to today */
// Demo data is written once; without this the 7-day chart flattens after a few days. Fills the days since each
// active shop's last sale (Melcom Demo included). Safe to run again: a shop whose last sale is today is left alone.
$today = $now->format('Y-m-d');
foreach (DB::all("SELECT s.id, s.sku_prefix, s.owner_user_id, s.name FROM shops s
                  WHERE s.status = 'active' AND EXISTS (SELECT 1 FROM sales x WHERE x.shop_id = s.id)
                  ORDER BY s.id") as $s) {
    $sid = (int) $s['id'];
    $last = DB::value("SELECT MAX(business_date) FROM sales WHERE shop_id = :s AND sale_type = 'sale'", ['s' => $sid]);
    if ($last === null || $last >= $today) {
        continue;
    }
    $gap = (int) (new DateTimeImmutable($last))->diff(new DateTimeImmutable($today))->days;
    $branchIds = array_map('intval', DB::column("SELECT id FROM locations WHERE shop_id = :s AND type = 'branch' AND is_active = 1 AND deleted_at IS NULL ORDER BY id", ['s' => $sid]));
    $cashiersAt = [];
    foreach (DB::all("SELECT ul.location_id, ul.user_id FROM user_locations ul JOIN users u ON u.id = ul.user_id JOIN roles r ON r.id = u.role_id
                      WHERE ul.shop_id = :s AND u.status = 'active' AND r.name IN ('Cashier', 'Branch Manager')", ['s' => $sid]) as $r) {
        $cashiersAt[(int) $r['location_id']][] = (int) $r['user_id'];
    }
    foreach ($branchIds as $b) {
        $cashiersAt[$b] ??= [(int) $s['owner_user_id']];
    }
    $customers = array_map('intval', DB::column('SELECT id FROM customers WHERE shop_id = :s AND deleted_at IS NULL', ['s' => $sid]));
    [$n, $v] = demoSales($sid, (string) $s['sku_prefix'], $branchIds, $cashiersAt, $customers, (int) $s['owner_user_id'], $gap - 1, 0);
    echo "Top-up {$s['name']}: $gap day(s), $n sales (₵" . number_format($v, 2) . ")\n";
}
echo "Done.\n";
