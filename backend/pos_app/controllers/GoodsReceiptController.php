<?php
/**
 * Goods received notes (GRN). Receiving posts purchase_receive stock movements at the warehouse,
 * updates the purchase order's received quantities/status and the product cost (costing_method setting).
 * Idempotent on client_uuid: a retried receipt returns the first GRN and moves no stock twice.
 */

declare(strict_types=1);

final class GoodsReceiptController extends Controller
{
    private function present(TenantRepository $t, array $g, bool $full = false): array
    {
        $out = [
            'id' => (int) $g['id'], 'grn_no' => $g['grn_no'], 'po_id' => $g['po_id'] !== null ? (int) $g['po_id'] : null,
            'po_no' => $g['po_id'] !== null ? $t->value('SELECT po_no FROM purchase_orders WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $g['po_id']]) : null,
            'supplier' => ['id' => (int) $g['supplier_id'], 'name' => $t->value('SELECT name FROM suppliers WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $g['supplier_id']])],
            'location_id' => (int) $g['location_id'], 'location' => PurchasingService::locationName($t, (int) $g['location_id']),
            'supplier_delivery_note' => $g['supplier_delivery_note'], 'total_cost' => Money::toPesewas((string) $g['total_cost']), 'notes' => $g['notes'],
            'received_by' => PurchasingService::userName($t, (int) $g['received_by']), 'received_at' => Clock::iso($g['received_at']),
        ];
        if ($full) {
            $out['items'] = array_map(static fn (array $i): array => [
                'product_id' => (int) $i['product_id'], 'name' => $i['name'], 'sku' => $i['sku'], 'unit' => $i['unit'],
                'qty_received' => Money::milliToQty(Money::qtyToMilli((string) $i['qty_received'])), 'unit_cost' => Money::toPesewas((string) $i['unit_cost']),
                'line_total' => Money::toPesewas((string) $i['line_total']), 'batch_no' => $i['batch_no'], 'expiry_date' => $i['expiry_date'],
            ], $t->all('SELECT i.*, p.name, p.sku, p.unit FROM goods_receipt_items i JOIN products p ON p.id = i.product_id
                        WHERE i.shop_id = :shop_id AND i.grn_id = :g ORDER BY p.name', ['g' => (int) $g['id']]));
        }
        return $out;
    }

    public function index(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $pg = Paginator::fromRequest($req, ['received_at' => 'g.id', 'total' => 'g.total_cost'], '-received_at');
        [$frag, $params] = $ctx->locationFilter('g.location_id');
        $where = "FROM goods_receipts g JOIN suppliers s ON s.id = g.supplier_id WHERE g.shop_id = :shop_id AND $frag";
        foreach (['location_id' => 'g.location_id', 'supplier_id' => 'g.supplier_id', 'po_id' => 'g.po_id'] as $q => $col) {
            if ($v = $req->queryInt($q)) {
                $where .= " AND $col = :$q";
                $params[$q] = $v;
            }
        }
        if (($like = $pg->like()) !== null) {
            $where .= ' AND (g.grn_no LIKE :q OR s.name LIKE :q2 OR g.supplier_delivery_note LIKE :q3)';
            $params += ['q' => $like, 'q2' => $like, 'q3' => $like];
        }
        [$rows, $total] = $pg->run($t, 'g.*', $where, $params);
        return $pg->response(array_map(fn (array $g): array => $this->present($t, $g), $rows), $total);
    }

    public function show(Request $req): Response
    {
        $t = $this->tenant($req);
        $g = $t->findOrFail('goods_receipts', $req->paramInt('id'), 'Goods receipt');
        $this->ctx($req)->requireLocation((int) $g['location_id']);
        return $this->ok($this->present($t, $g, true));
    }

    public function store(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $in = $this->validate($req, [
            'location_id' => 'required|id', 'po_id' => 'nullable|id', 'supplier_id' => 'nullable|id', 'client_uuid' => 'required|uuid',
            'supplier_delivery_note' => 'nullable|string|max:64', 'notes' => 'nullable|string|max:500', 'items' => 'required|list|min:1|max:300',
        ]);
        $items = Validator::each($in['items'], ['product_id' => 'required|id', 'qty' => 'required|qty|positive', 'unit_cost' => 'nullable|money',
            'batch_no' => 'nullable|string|max:40', 'expiry_date' => 'nullable|date'], 'items');
        $ctx->requireLocation($in['location_id']);
        $loc = $t->findOrFail('locations', $in['location_id'], 'Location');
        if ($loc['type'] === 'branch') {
            throw ValidationException::field('location_id', 'Goods are received into a warehouse.');
        }
        $po = null;
        if ($in['po_id'] !== null) {
            $po = $t->findOrFail('purchase_orders', $in['po_id'], 'Purchase order');
            if (!in_array($po['status'], ['sent', 'partially_received'], true)) {
                throw new ConflictException('Only a sent purchase order can be received (this one is ' . str_replace('_', ' ', $po['status']) . ').', 'INVALID_STATE');
            }
            if ((int) $po['location_id'] !== $in['location_id']) {
                throw ValidationException::field('location_id', 'This purchase order is delivered to ' . PurchasingService::locationName($t, (int) $po['location_id']) . '.');
            }
        } elseif ($in['supplier_id'] === null) {
            throw ValidationException::field('supplier_id', 'Choose the supplier (or the purchase order).');
        }
        $supplierId = $po !== null ? (int) $po['supplier_id'] : (int) $in['supplier_id'];
        $t->findOrFail('suppliers', $supplierId, 'Supplier');

        $id = DB::transaction(function () use ($ctx, $t, $in, $items, $po, $supplierId): int {
            if (($existing = $t->value('SELECT id FROM goods_receipts WHERE shop_id = :shop_id AND client_uuid = :u', ['u' => $in['client_uuid']])) !== null) {
                return (int) $existing;
            }
            $poItems = [];
            if ($po !== null) {
                $t->one('SELECT id FROM purchase_orders WHERE shop_id = :shop_id AND id = :id FOR UPDATE', ['id' => (int) $po['id']]);
                foreach ($t->all('SELECT * FROM purchase_order_items WHERE shop_id = :shop_id AND po_id = :p', ['p' => (int) $po['id']]) as $pi) {
                    $poItems[(int) $pi['product_id']] = $pi;
                }
            }
            $lines = [];
            $total = 0;
            foreach ($items as $n => $it) {
                $p = $t->findOrFail('products', $it['product_id'], 'Product');
                if (isset($lines[$it['product_id']])) {
                    throw ValidationException::field("items.$n.product_id", 'This product is listed twice.');
                }
                $qty = Money::qtyToMilli($it['qty']);
                $poItem = $poItems[$it['product_id']] ?? null;
                if ($po !== null) {
                    if ($poItem === null) {
                        throw ValidationException::field("items.$n.product_id", $p['name'] . ' is not on this purchase order.');
                    }
                    $outstanding = Money::qtyToMilli((string) $poItem['qty_ordered']) - Money::qtyToMilli((string) $poItem['qty_received']);
                    if ($qty > $outstanding) {
                        throw ValidationException::field("items.$n.qty", 'Only ' . Money::milliToQty(max(0, $outstanding)) . ' still to receive for ' . $p['name'] . '.');
                    }
                }
                $cost = $it['unit_cost'] !== null ? Money::toPesewas($it['unit_cost']) : ($poItem !== null ? Money::toPesewas((string) $poItem['unit_cost']) : Money::toPesewas((string) $p['buy_price']));
                $line = Money::lineAmount($cost, $qty);
                $total += $line;
                $lines[$it['product_id']] = ['product_id' => $it['product_id'], 'qty' => $qty, 'cost' => $cost, 'line' => $line,
                    'po_item_id' => $poItem !== null ? (int) $poItem['id'] : null, 'batch_no' => $it['batch_no'], 'expiry_date' => $it['expiry_date'],
                    'before' => PurchasingService::shopQty($t, $it['product_id'])];
            }
            $no = SequenceService::nextDoc($ctx->shopId, 'grn');
            $id = $t->insert('goods_receipts', [
                'grn_no' => $no, 'po_id' => $po !== null ? (int) $po['id'] : null, 'supplier_id' => $supplierId, 'location_id' => $in['location_id'],
                'supplier_delivery_note' => $in['supplier_delivery_note'], 'total_cost' => Money::format($total), 'notes' => $in['notes'],
                'client_uuid' => $in['client_uuid'], 'received_by' => $ctx->userIdOrFail(), 'received_at' => Clock::now(),
            ]);
            $moves = [];
            foreach ($lines as $l) {
                $t->insert('goods_receipt_items', ['grn_id' => $id, 'po_item_id' => $l['po_item_id'], 'product_id' => $l['product_id'],
                    'qty_received' => Money::milliToQty($l['qty']), 'unit_cost' => Money::format($l['cost']), 'line_total' => Money::format($l['line']),
                    'batch_no' => $l['batch_no'], 'expiry_date' => $l['expiry_date']]);
                $moves[] = ['product_id' => $l['product_id'], 'location_id' => $in['location_id'], 'qty_milli' => $l['qty'], 'unit_cost' => $l['cost']];
            }
            StockService::move($ctx->shopId, $moves, 'purchase_receive', 'grn', $id, $ctx->userIdOrFail(), $ctx->deviceId, $no);
            foreach ($lines as $l) {
                PurchasingService::applyCost($ctx, $t, $l['product_id'], $l['before'], $l['qty'], $l['cost'], $no);
            }
            $poStatus = $po !== null ? PurchasingService::refreshPo($t, (int) $po['id']) : null;
            DB::exec('UPDATE shops SET catalog_version = catalog_version + 1 WHERE id = :s', ['s' => $ctx->shopId]); // new costs reach the tills
            AuditService::log($ctx, 'grn.received', 'goods_receipt', $id, null, ['grn_no' => $no, 'po_id' => $po['id'] ?? null, 'po_status' => $poStatus,
                'location_id' => $in['location_id'], 'total_cost' => Money::format($total), 'lines' => count($lines)]);
            return $id;
        });
        return $this->created($req, $this->present($t, $t->findOrFail('goods_receipts', $id), true), 'goods_receipt', $id, 'Goods received into stock');
    }
}
