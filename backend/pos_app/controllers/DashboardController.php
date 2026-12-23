<?php
/**
 * Dashboard (mockup: "POS Dashboard — Overview").
 * KPI cards: total sales (month to date vs same period last month), active branches,
 * warehouse stock (units + low-stock count), daily transactions (today vs yesterday),
 * 7-day sales trend, recent products, plus per-branch and per-warehouse panels.
 * Everything is limited to the caller's locations. Money in pesewas, quantities as strings.
 */

declare(strict_types=1);

final class DashboardController extends Controller
{
    /** Signed sales amount: refunds and voids reduce takings. */
    private const SIGNED_TOTAL = "CASE WHEN s.sale_type = 'sale' THEN s.total ELSE -ABS(s.total) END";

    public function index(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        [$locFrag, $locParams] = $this->scope($req, 's.location_id');

        $today = Clock::today();
        $yesterday = date('Y-m-d', strtotime($today . ' -1 day'));
        $monthStart = substr($today, 0, 8) . '01';
        $prevMonthStart = date('Y-m-01', strtotime($monthStart . ' -1 month'));
        $dayOfMonth = (int) substr($today, 8, 2);
        $prevMonthDays = (int) date('t', strtotime($prevMonthStart));
        $prevSameDay = substr($prevMonthStart, 0, 8) . str_pad((string) min($dayOfMonth, $prevMonthDays), 2, '0', STR_PAD_LEFT);

        $sum = fn (string $from, string $to): int => Money::toPesewas((string) ($t->value(
            'SELECT COALESCE(SUM(' . self::SIGNED_TOTAL . '), 0) FROM sales s WHERE s.shop_id = :shop_id AND s.business_date BETWEEN :f AND :t AND ' . $locFrag,
            ['f' => $from, 't' => $to] + $locParams) ?? '0'));
        $count = fn (string $day): int => (int) $t->value(
            "SELECT COUNT(*) FROM sales s WHERE s.shop_id = :shop_id AND s.sale_type = 'sale' AND s.business_date = :d AND " . $locFrag,
            ['d' => $day] + $locParams);

        $mtd = $sum($monthStart, $today);
        $prevMtd = $sum($prevMonthStart, $prevSameDay);
        $txToday = $count($today);
        $txYesterday = $count($yesterday);

        // 7-day trend (zero-filled)
        $from7 = date('Y-m-d', strtotime($today . ' -6 days'));
        $rows = $t->all('SELECT s.business_date AS d, COALESCE(SUM(' . self::SIGNED_TOTAL . "), 0) AS amt, SUM(s.sale_type = 'sale') AS n
                           FROM sales s WHERE s.shop_id = :shop_id AND s.business_date BETWEEN :f AND :t AND $locFrag
                          GROUP BY s.business_date", ['f' => $from7, 't' => $today] + $locParams);
        $byDay = [];
        foreach ($rows as $r) {
            $byDay[$r['d']] = ['amount' => Money::toPesewas((string) $r['amt']), 'transactions' => (int) $r['n']];
        }
        $trend = [];
        for ($i = 6; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime($today . " -$i days"));
            $trend[] = ['date' => $d] + ($byDay[$d] ?? ['amount' => 0, 'transactions' => 0]);
        }

        // Branches (active, within scope)
        [$bFrag, $bParams] = $this->scope($req, 'b.location_id');
        $branches = $t->all("SELECT b.id, b.name, b.city, b.location_id FROM branches b
                              WHERE b.shop_id = :shop_id AND b.is_active = 1 AND b.deleted_at IS NULL AND $bFrag ORDER BY b.name", $bParams);

        // Stock
        [$pFrag, $pParams] = $this->scope($req, 'ps.location_id');
        $wh = $t->one("SELECT COALESCE(SUM(ps.qty), 0) AS units, COUNT(DISTINCT ps.product_id) AS products
                         FROM product_stock ps JOIN locations l ON l.id = ps.location_id
                        WHERE ps.shop_id = :shop_id AND l.type IN ('main_warehouse','branch_warehouse') AND l.deleted_at IS NULL AND $pFrag", $pParams);
        $low = (int) $t->value("SELECT COUNT(*) FROM product_stock ps JOIN products p ON p.id = ps.product_id
                                 WHERE ps.shop_id = :shop_id AND p.status = 'active' AND p.deleted_at IS NULL
                                   AND ps.reorder_level > 0 AND ps.qty <= ps.reorder_level AND $pFrag", $pParams);
        $inTransit = (int) $t->value("SELECT COUNT(*) FROM stock_transfers WHERE shop_id = :shop_id AND status = 'in_transit'");

        // Recent products with stock across the caller's locations
        $recent = $t->all("SELECT p.id, p.sku, p.barcode, p.name, p.image_path, p.sell_price, p.unit, c.name AS category,
                                  COALESCE((SELECT SUM(ps.qty) FROM product_stock ps WHERE ps.shop_id = p.shop_id AND ps.product_id = p.id AND $pFrag), 0) AS stock,
                                  COALESCE((SELECT SUM(ps.reorder_level) FROM product_stock ps WHERE ps.shop_id = p.shop_id AND ps.product_id = p.id AND $pFrag), 0) AS reorder
                             FROM products p LEFT JOIN categories c ON c.id = p.category_id
                            WHERE p.shop_id = :shop_id AND p.deleted_at IS NULL AND p.status = 'active'
                         ORDER BY COALESCE(p.updated_at, p.created_at) DESC, p.id DESC LIMIT 5", $pParams);

        return $this->ok([
            'as_of'  => Clock::iso(Clock::now()),
            'today'  => $today,
            'total_sales' => [
                'amount'         => $mtd,
                'previous'       => $prevMtd,
                'change_percent' => $prevMtd !== 0 ? round(($mtd - $prevMtd) * 100 / abs($prevMtd), 1) : null,
                'period'         => 'month_to_date',
            ],
            'branches_active' => [
                'count' => count($branches),
                'names' => array_map(static fn (array $b): string => (string) ($b['city'] ?: $b['name']), $branches),
            ],
            'warehouse_stock' => [
                'units'      => Money::milliToQty(Money::qtyToMilli((string) $wh['units'])),
                'products'   => (int) $wh['products'],
                'low_stock'  => $low,
                'in_transit' => $inTransit,
            ],
            'daily_transactions' => [
                'count'     => $txToday,
                'yesterday' => $txYesterday,
                'change'    => $txToday - $txYesterday,
            ],
            'sales_trend' => $trend,
            'recent_products' => array_map(static function (array $p): array {
                $stock = Money::qtyToMilli((string) $p['stock']);
                $reorder = Money::qtyToMilli((string) $p['reorder']);
                return [
                    'id'         => (int) $p['id'],
                    'sku'        => $p['sku'],
                    'barcode'    => $p['barcode'],
                    'name'       => $p['name'],
                    'category'   => $p['category'],
                    'image_url'  => $p['image_path'],
                    'unit'       => $p['unit'],
                    'sell_price' => Money::toPesewas((string) $p['sell_price']),
                    'stock'      => Money::milliToQty($stock),
                    'status'     => $stock <= 0 ? 'out_of_stock' : ($reorder > 0 && $stock <= $reorder ? 'low_stock' : 'in_stock'),
                ];
            }, $recent),
            'scope' => ['all_locations' => $ctx->hasAllLocations(), 'location_id' => $req->queryInt('location_id')],
        ]);
    }

    /** Branch cards: sales today, staff, online (till heartbeat < 3 min), open now. */
    public function branches(Request $req): Response
    {
        $t = $this->tenant($req);
        [$frag, $params] = $this->scope($req, 'b.location_id');
        $today = Clock::today();
        $rows = $t->all("SELECT b.id, b.name, b.city, b.location_id, b.opening_time, b.closing_time, l.code,
                                (SELECT COALESCE(SUM(" . self::SIGNED_TOTAL . "), 0) FROM sales s WHERE s.shop_id = b.shop_id AND s.location_id = b.location_id AND s.business_date = :d) AS sales_today,
                                (SELECT COUNT(*) FROM sales s WHERE s.shop_id = b.shop_id AND s.location_id = b.location_id AND s.business_date = :d2 AND s.sale_type = 'sale') AS tx_today,
                                (SELECT COUNT(DISTINCT ul.user_id) FROM user_locations ul JOIN users u ON u.id = ul.user_id
                                  WHERE ul.shop_id = b.shop_id AND ul.location_id = b.location_id AND u.status = 'active' AND u.deleted_at IS NULL) AS staff,
                                (SELECT MAX(d.last_heartbeat_at) FROM devices d WHERE d.shop_id = b.shop_id AND d.location_id = b.location_id AND d.status = 'active' AND d.type = 'pos_till') AS last_heartbeat
                           FROM branches b JOIN locations l ON l.id = b.location_id
                          WHERE b.shop_id = :shop_id AND b.is_active = 1 AND b.deleted_at IS NULL AND $frag
                       ORDER BY b.name", ['d' => $today, 'd2' => $today] + $params);
        $now = date('H:i:s');
        return $this->ok(array_map(static fn (array $b): array => [
            'id'             => (int) $b['id'],
            'name'           => $b['name'],
            'city'           => $b['city'],
            'code'           => $b['code'],
            'location_id'    => (int) $b['location_id'],
            'sales_today'    => Money::toPesewas((string) $b['sales_today']),
            'transactions_today' => (int) $b['tx_today'],
            'staff'          => (int) $b['staff'],
            'online'         => $b['last_heartbeat'] !== null && Clock::toTs($b['last_heartbeat']) > Clock::ts() - 180,
            'last_heartbeat_at' => Clock::iso($b['last_heartbeat']),
            'open'           => $b['opening_time'] !== null && $b['closing_time'] !== null && $now >= $b['opening_time'] && $now < $b['closing_time'],
            'opening_time'   => $b['opening_time'] ? substr($b['opening_time'], 0, 5) : null,
            'closing_time'   => $b['closing_time'] ? substr($b['closing_time'], 0, 5) : null,
        ], $rows));
    }

    /** Warehouse cards: units in stock, inbound (in-transit transfers to it), low stock lines. */
    public function warehouses(Request $req): Response
    {
        $t = $this->tenant($req);
        [$frag, $params] = $this->scope($req, 'l.id');
        $rows = $t->all("SELECT l.id, l.name, l.code, l.type, l.city,
                                (SELECT COALESCE(SUM(ps.qty), 0) FROM product_stock ps WHERE ps.shop_id = l.shop_id AND ps.location_id = l.id) AS units,
                                (SELECT COUNT(*) FROM product_stock ps WHERE ps.shop_id = l.shop_id AND ps.location_id = l.id AND ps.reorder_level > 0 AND ps.qty <= ps.reorder_level) AS low,
                                (SELECT COALESCE(SUM(ti.qty_dispatched), 0) FROM stock_transfers st JOIN transfer_items ti ON ti.transfer_id = st.id
                                  WHERE st.shop_id = l.shop_id AND st.to_location_id = l.id AND st.status = 'in_transit') AS inbound
                           FROM locations l
                          WHERE l.shop_id = :shop_id AND l.type IN ('main_warehouse','branch_warehouse') AND l.is_active = 1 AND l.deleted_at IS NULL AND $frag
                       ORDER BY l.type = 'main_warehouse' DESC, l.name", $params);
        return $this->ok(array_map(static fn (array $w): array => [
            'id'        => (int) $w['id'],
            'name'      => $w['name'],
            'code'      => $w['code'],
            'type'      => $w['type'],
            'city'      => $w['city'],
            'units'     => Money::milliToQty(Money::qtyToMilli((string) $w['units'])),
            'inbound'   => Money::milliToQty(Money::qtyToMilli((string) $w['inbound'])),
            'low_stock' => (int) $w['low'],
        ], $rows));
    }

    /** Caller scope, optionally narrowed by ?location_id (already checked by LocationScopeMiddleware). */
    private function scope(Request $req, string $column): array
    {
        $ctx = $this->ctx($req);
        $loc = $req->queryInt('location_id');
        if ($loc !== null) {
            $ctx->requireLocation($loc);
            $p = 'dl' . substr(md5($column), 0, 6);
            return ["$column = :$p", [$p => $loc]];
        }
        return $ctx->locationFilter($column, 'l' . substr(md5($column), 0, 6));
    }
}
