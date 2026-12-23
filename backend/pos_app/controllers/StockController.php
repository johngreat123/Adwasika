<?php
/** Stock balances per location, movements ledger, low stock and reorder levels. */

declare(strict_types=1);

final class StockController extends Controller
{
    /** Balances: one row per product × location (filtered by ?location_id, ?q, ?category_id, ?stock=low|out). */
    public function index(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $pg = Paginator::fromRequest($req, ['name' => 'p.name', 'sku' => 'p.sku', 'qty' => 'ps.qty', 'location' => 'l.name'], 'name', 500);
        [$frag, $params] = $ctx->locationFilter('ps.location_id');
        $where = "FROM product_stock ps JOIN products p ON p.id = ps.product_id JOIN locations l ON l.id = ps.location_id
                  LEFT JOIN categories c ON c.id = p.category_id
                  WHERE ps.shop_id = :shop_id AND p.deleted_at IS NULL AND l.deleted_at IS NULL AND $frag";
        if ($lid = $req->queryInt('location_id') ?? ($ctx->isPosGrant() ? $ctx->pinnedLocationId : null)) {
            $ctx->requireLocation($lid);
            $where .= ' AND ps.location_id = :lid';
            $params['lid'] = $lid;
        }
        if ($pid = $req->queryInt('product_id')) {
            $where .= ' AND ps.product_id = :pid';
            $params['pid'] = $pid;
        }
        if ($cid = $req->queryInt('category_id')) {
            $where .= ' AND p.category_id = :cid';
            $params['cid'] = $cid;
        }
        if (($like = $pg->like()) !== null) {
            $where .= ' AND (p.name LIKE :q OR p.sku LIKE :q2 OR p.barcode LIKE :q3)';
            $params += ['q' => $like, 'q2' => $like, 'q3' => $like];
        }
        $stock = $req->query('stock');
        if ($stock === 'low') {
            $where .= ' AND ps.qty > 0 AND ps.reorder_level > 0 AND ps.qty <= ps.reorder_level';
        } elseif ($stock === 'out') {
            $where .= ' AND ps.qty <= 0';
        } elseif ($stock === 'attention') {
            $where .= ' AND (ps.qty <= 0 OR (ps.reorder_level > 0 AND ps.qty <= ps.reorder_level))';
        }
        [$rows, $total] = $pg->run($t, 'ps.*, p.sku, p.barcode, p.name product_name, p.unit, p.buy_price, p.sell_price, p.image_path, c.name category, l.name location_name, l.code location_code, l.type location_type', $where, $params);
        $data = array_map(static function (array $r): array {
            $q = Money::qtyToMilli((string) $r['qty']);
            $ro = Money::qtyToMilli((string) $r['reorder_level']);
            $buy = Money::toPesewas((string) $r['buy_price']);
            return [
                'product_id' => (int) $r['product_id'], 'sku' => $r['sku'], 'barcode' => $r['barcode'], 'name' => $r['product_name'],
                'unit' => $r['unit'], 'category' => $r['category'], 'image_url' => $r['image_path'],
                'location_id' => (int) $r['location_id'], 'location' => $r['location_name'], 'location_code' => $r['location_code'], 'location_type' => $r['location_type'],
                'qty' => Money::milliToQty($q), 'reorder_level' => Money::milliToQty($ro), 'status' => ProductService::stockStatus($q, $ro),
                'sell_price' => Money::toPesewas((string) $r['sell_price']), 'buy_price' => $buy,
                'value_at_cost' => Money::lineAmount($buy, max(0, $q)), 'updated_at' => Clock::iso($r['updated_at']),
            ];
        }, $rows);
        $sumSql = "SELECT COALESCE(SUM(ps.qty),0) units, COALESCE(SUM(GREATEST(ps.qty,0) * p.buy_price),0) val,
                          COUNT(CASE WHEN ps.qty <= 0 THEN 1 END) out_n, COUNT(CASE WHEN ps.qty > 0 AND ps.reorder_level > 0 AND ps.qty <= ps.reorder_level THEN 1 END) low_n $where";
        $s = $t->one($sumSql, $params);
        $meta = ['summary' => [
            'units' => Money::milliToQty(Money::qtyToMilli((string) $s['units'])), 'out_of_stock' => (int) $s['out_n'], 'low_stock' => (int) $s['low_n'],
            'value_at_cost' => Money::toPesewas(number_format((float) $s['val'], 2, '.', '')),
        ]];
        if (!$ctx->can('cost.view')) {
            unset($meta['summary']['value_at_cost']);
        }
        return $pg->response($this->redact($req, $data), $total, $meta);
    }

    public function byProduct(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $p = $t->findOrFail('products', $req->paramInt('id'), 'Product');
        return $this->ok($this->redact($req, ProductService::present($t, $p, $ctx->locationIds(), true)));
    }

    public function movements(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $pg = Paginator::fromRequest($req, ['created_at' => 'm.id'], '-created_at', 200);
        [$frag, $params] = $ctx->locationFilter('m.location_id');
        $where = "FROM stock_movements m JOIN products p ON p.id = m.product_id JOIN locations l ON l.id = m.location_id LEFT JOIN users u ON u.id = m.user_id
                  WHERE m.shop_id = :shop_id AND $frag";
        foreach (['location_id' => 'm.location_id', 'product_id' => 'm.product_id', 'user_id' => 'm.user_id'] as $k => $col) {
            if ($v = $req->queryInt($k)) {
                if ($k === 'location_id') {
                    $ctx->requireLocation($v);
                }
                $where .= " AND $col = :f_$k";
                $params["f_$k"] = $v;
            }
        }
        if (($type = $req->query('type')) && in_array($type, StockService::TYPES, true)) {
            $where .= ' AND m.type = :ty';
            $params['ty'] = $type;
        }
        if ($from = $req->query('from')) {
            $where .= ' AND m.created_at >= :from';
            $params['from'] = Validator::make(['d' => $from], ['d' => 'required|date'])['d'] . ' 00:00:00';
        }
        if ($to = $req->query('to')) {
            $where .= ' AND m.created_at <= :to';
            $params['to'] = Validator::make(['d' => $to], ['d' => 'required|date'])['d'] . ' 23:59:59';
        }
        if (($like = $pg->like()) !== null) {
            $where .= ' AND (p.name LIKE :q OR p.sku LIKE :q2)';
            $params += ['q' => $like, 'q2' => $like];
        }
        [$rows, $total] = $pg->run($t, 'm.*, p.name product_name, p.sku, l.name location_name, u.name user_name', $where, $params);
        $data = array_map(static fn (array $m): array => [
            'id' => (int) $m['id'], 'product_id' => (int) $m['product_id'], 'product' => $m['product_name'], 'sku' => $m['sku'],
            'location_id' => (int) $m['location_id'], 'location' => $m['location_name'], 'type' => $m['type'],
            'qty_change' => Money::milliToQty(Money::qtyToMilli((string) $m['qty_change'])), 'qty_after' => Money::milliToQty(Money::qtyToMilli((string) $m['qty_after'])),
            'unit_cost' => $m['unit_cost'] !== null ? Money::toPesewas((string) $m['unit_cost']) : null,
            'reference_type' => $m['reference_type'], 'reference_id' => (int) $m['reference_id'], 'reason' => $m['reason'],
            'user' => $m['user_name'], 'created_at' => Clock::iso($m['created_at']),
        ], $rows);
        return $pg->response($this->redact($req, $data), $total);
    }

    public function low(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        [$frag, $params] = $ctx->locationFilter('ps.location_id');
        $where = '';
        if ($lid = $req->queryInt('location_id')) {
            $where = ' AND ps.location_id = :lid';
            $params['lid'] = $lid;
        }
        $rows = $t->all("SELECT ps.*, p.name, p.sku, p.unit, l.name location_name, l.type location_type FROM product_stock ps
                           JOIN products p ON p.id = ps.product_id JOIN locations l ON l.id = ps.location_id
                          WHERE ps.shop_id = :shop_id AND p.deleted_at IS NULL AND p.status = 'active' AND l.is_active = 1 AND $frag$where
                            AND ps.reorder_level > 0 AND ps.qty <= ps.reorder_level
                          ORDER BY (ps.qty / ps.reorder_level), p.name LIMIT 500", $params);
        return $this->ok(array_map(static function (array $r): array {
            $q = Money::qtyToMilli((string) $r['qty']);
            $ro = Money::qtyToMilli((string) $r['reorder_level']);
            return [
                'product_id' => (int) $r['product_id'], 'name' => $r['name'], 'sku' => $r['sku'], 'unit' => $r['unit'],
                'location_id' => (int) $r['location_id'], 'location' => $r['location_name'], 'location_type' => $r['location_type'],
                'qty' => Money::milliToQty($q), 'reorder_level' => Money::milliToQty($ro), 'status' => ProductService::stockStatus($q, $ro),
                'suggested_order' => Money::milliToQty(max(0, $ro * 2 - $q)),
            ];
        }, $rows));
    }

    public function reorderLevels(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $in = $this->validate($req, ['location_id' => 'required|id', 'items' => 'required|list|min:1|max:500']);
        $items = Validator::each($in['items'], ['product_id' => 'required|id', 'reorder_level' => 'required|qty'], 'items');
        $ctx->requireLocation($in['location_id']);
        $t->findOrFail('locations', $in['location_id'], 'Location');
        $n = DB::transaction(static function () use ($ctx, $t, $in, $items): int {
            $n = 0;
            foreach ($items as $it) {
                $t->findOrFail('products', $it['product_id'], 'Product');
                DB::exec('INSERT INTO product_stock (shop_id, product_id, location_id, qty, reorder_level) VALUES (:s, :p, :l, 0, :r)
                          ON DUPLICATE KEY UPDATE reorder_level = VALUES(reorder_level)',
                    ['s' => $t->shopId, 'p' => $it['product_id'], 'l' => $in['location_id'], 'r' => $it['reorder_level']]);
                $n++;
            }
            AuditService::log($ctx, 'stock.reorder_levels_changed', 'location', $in['location_id'], null, ['items' => $items]);
            return $n;
        });
        return $this->ok(['updated' => $n], 'Reorder levels saved');
    }
}
