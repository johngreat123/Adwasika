<?php
/**
 * Purchase orders: draft → sent → partially_received → received → closed (or cancelled).
 * Ordered to a warehouse (main or branch store room). Goods are received through GoodsReceiptController.
 */

declare(strict_types=1);

final class PurchaseOrderController extends Controller
{
    private function present(TenantRepository $t, array $p, bool $full = false): array
    {
        $out = [
            'id' => (int) $p['id'], 'po_no' => $p['po_no'], 'status' => $p['status'],
            'supplier' => ['id' => (int) $p['supplier_id'], 'name' => $t->value('SELECT name FROM suppliers WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $p['supplier_id']])],
            'location_id' => (int) $p['location_id'], 'location' => PurchasingService::locationName($t, (int) $p['location_id']),
            'order_date' => $p['order_date'], 'expected_date' => $p['expected_date'],
            'subtotal' => Money::toPesewas((string) $p['subtotal']), 'tax_total' => Money::toPesewas((string) $p['tax_total']), 'total' => Money::toPesewas((string) $p['total']),
            'notes' => $p['notes'], 'created_by' => PurchasingService::userName($t, (int) $p['created_by']),
            'approved_by' => PurchasingService::userName($t, $p['approved_by'] !== null ? (int) $p['approved_by'] : null),
            'sent_at' => Clock::iso($p['sent_at']), 'closed_at' => Clock::iso($p['closed_at']), 'created_at' => Clock::iso($p['created_at']),
            'row_version' => (int) $p['row_version'],
        ];
        $agg = $t->one('SELECT COUNT(*) n, COALESCE(SUM(qty_ordered), 0) ordered, COALESCE(SUM(qty_received), 0) received FROM purchase_order_items WHERE shop_id = :shop_id AND po_id = :p', ['p' => (int) $p['id']]);
        $out['line_count'] = (int) $agg['n'];
        $ordered = Money::qtyToMilli((string) $agg['ordered']);
        $out['received_pct'] = $ordered > 0 ? (int) floor(Money::qtyToMilli((string) $agg['received']) * 100 / $ordered) : 0;
        if ($full) {
            $out['items'] = array_map(static fn (array $i): array => [
                'id' => (int) $i['id'], 'product_id' => (int) $i['product_id'], 'name' => $i['name'], 'sku' => $i['sku'], 'unit' => $i['unit'],
                'qty_ordered' => Money::milliToQty(Money::qtyToMilli((string) $i['qty_ordered'])),
                'qty_received' => Money::milliToQty(Money::qtyToMilli((string) $i['qty_received'])),
                'qty_outstanding' => Money::milliToQty(max(0, Money::qtyToMilli((string) $i['qty_ordered']) - Money::qtyToMilli((string) $i['qty_received']))),
                'unit_cost' => Money::toPesewas((string) $i['unit_cost']), 'line_total' => Money::toPesewas((string) $i['line_total']),
            ], $t->all('SELECT i.*, p.name, p.sku, p.unit FROM purchase_order_items i JOIN products p ON p.id = i.product_id
                        WHERE i.shop_id = :shop_id AND i.po_id = :p ORDER BY p.name', ['p' => (int) $p['id']]));
            $out['receipts'] = array_map(static fn (array $g): array => [
                'id' => (int) $g['id'], 'grn_no' => $g['grn_no'], 'received_at' => Clock::iso($g['received_at']), 'total_cost' => Money::toPesewas((string) $g['total_cost']),
            ], $t->all('SELECT id, grn_no, received_at, total_cost FROM goods_receipts WHERE shop_id = :shop_id AND po_id = :p ORDER BY id', ['p' => (int) $p['id']]));
            $out['invoices'] = array_map(static fn (array $g): array => [
                'id' => (int) $g['id'], 'invoice_no' => $g['invoice_no'], 'status' => $g['status'], 'match_status' => $g['match_status'], 'total' => Money::toPesewas((string) $g['total']),
            ], $t->all('SELECT id, invoice_no, status, match_status, total FROM supplier_invoices WHERE shop_id = :shop_id AND po_id = :p ORDER BY id', ['p' => (int) $p['id']]));
        }
        return $out;
    }

    private function load(Request $req): array
    {
        $p = $this->tenant($req)->findOrFail('purchase_orders', $req->paramInt('id'), 'Purchase order');
        $this->ctx($req)->requireLocation((int) $p['location_id']);
        return $p;
    }

    public function index(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $pg = Paginator::fromRequest($req, ['created_at' => 'p.id', 'order_date' => 'p.order_date', 'total' => 'p.total'], '-created_at');
        [$frag, $params] = $ctx->locationFilter('p.location_id');
        $where = "FROM purchase_orders p JOIN suppliers s ON s.id = p.supplier_id WHERE p.shop_id = :shop_id AND $frag";
        foreach (['location_id' => 'p.location_id', 'supplier_id' => 'p.supplier_id'] as $q => $col) {
            if ($v = $req->queryInt($q)) {
                $where .= " AND $col = :$q";
                $params[$q] = $v;
            }
        }
        if (($st = $req->query('status')) && in_array($st, ['draft', 'sent', 'partially_received', 'received', 'closed', 'cancelled'], true)) {
            $where .= ' AND p.status = :st';
            $params['st'] = $st;
        } elseif ($req->query('status') === 'open') {
            $where .= " AND p.status IN ('draft','sent','partially_received')";
        }
        if (($like = $pg->like()) !== null) {
            $where .= ' AND (p.po_no LIKE :q OR s.name LIKE :q2)';
            $params += ['q' => $like, 'q2' => $like];
        }
        [$rows, $total] = $pg->run($t, 'p.*', $where, $params);
        return $pg->response(array_map(fn (array $p): array => $this->present($t, $p), $rows), $total);
    }

    public function show(Request $req): Response
    {
        return $this->ok($this->present($this->tenant($req), $this->load($req), true));
    }

    private function input(Request $req, TenantRepository $t, bool $create): array
    {
        $in = $this->validate($req, [
            'supplier_id' => ($create ? 'required' : 'nullable') . '|id', 'location_id' => ($create ? 'required' : 'nullable') . '|id',
            'order_date' => 'nullable|date', 'expected_date' => 'nullable|date', 'notes' => 'nullable|string|max:500',
            'tax_total' => 'nullable|money', 'items' => ($create ? 'required' : 'nullable') . '|list|min:1|max:300', 'row_version' => 'nullable|integer',
        ]);
        if ($in['supplier_id'] !== null) {
            $t->findOrFail('suppliers', $in['supplier_id'], 'Supplier');
        }
        if ($in['location_id'] !== null) {
            $loc = $t->findOrFail('locations', $in['location_id'], 'Location');
            if ($loc['type'] === 'branch') {
                throw ValidationException::field('location_id', 'Purchase orders are delivered to a warehouse (main warehouse or a branch store room).');
            }
            $this->ctx($req)->requireLocation($in['location_id']);
        }
        return $in;
    }

    private function writeItems(TenantRepository $t, int $poId, array $lines, int $tax): void
    {
        $t->exec('DELETE FROM purchase_order_items WHERE shop_id = :shop_id AND po_id = :p', ['p' => $poId]);
        $sub = 0;
        foreach ($lines as $l) {
            $t->insert('purchase_order_items', ['po_id' => $poId, 'product_id' => $l['product_id'], 'qty_ordered' => Money::milliToQty($l['qty_milli']),
                'unit_cost' => Money::format($l['unit_cost']), 'line_total' => Money::format($l['line_total'])]);
            $sub += $l['line_total'];
        }
        $t->exec('UPDATE purchase_orders SET subtotal = :s, tax_total = :x, total = :t WHERE shop_id = :shop_id AND id = :id',
            ['s' => Money::format($sub), 'x' => Money::format($tax), 't' => Money::format($sub + $tax), 'id' => $poId]);
    }

    public function store(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $in = $this->input($req, $t, true);
        [$lines] = PurchasingService::lines($t, $in['items']);
        $id = DB::transaction(function () use ($ctx, $t, $in, $lines): int {
            $no = SequenceService::nextDoc($ctx->shopId, 'po');
            $id = $t->insert('purchase_orders', [
                'po_no' => $no, 'supplier_id' => $in['supplier_id'], 'location_id' => $in['location_id'], 'status' => 'draft',
                'order_date' => $in['order_date'] ?? Clock::today(), 'expected_date' => $in['expected_date'], 'notes' => $in['notes'],
                'created_by' => $ctx->userIdOrFail(),
            ]);
            $this->writeItems($t, $id, $lines, Money::toPesewas($in['tax_total'] ?? '0'));
            AuditService::log($ctx, 'po.created', 'purchase_order', $id, null, ['po_no' => $no, 'supplier_id' => $in['supplier_id'], 'lines' => count($lines)]);
            return $id;
        });
        return $this->created($req, $this->present($t, $t->findOrFail('purchase_orders', $id), true), 'purchase_order', $id, 'Purchase order saved as draft');
    }

    public function update(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $p = $this->load($req);
        if ($p['status'] !== 'draft') {
            throw new ConflictException('Only a draft purchase order can be edited.', 'INVALID_STATE');
        }
        $in = $this->input($req, $t, false);
        $lines = $in['items'] !== null ? PurchasingService::lines($t, $in['items'])[0] : null;
        DB::transaction(function () use ($ctx, $t, $p, $in, $lines, $req): void {
            $data = array_filter(['supplier_id' => $in['supplier_id'], 'location_id' => $in['location_id'], 'order_date' => $in['order_date']], static fn ($v) => $v !== null);
            foreach (['expected_date', 'notes'] as $k) {
                if (array_key_exists($k, $req->json())) {
                    $data[$k] = $in[$k];
                }
            }
            $t->updateVersioned('purchase_orders', (int) $p['id'], $data, $in['row_version'] ?? $req->ifMatchVersion());
            if ($lines !== null || $in['tax_total'] !== null) {
                $cur = $lines ?? array_map(static fn (array $i): array => ['product_id' => (int) $i['product_id'], 'qty_milli' => Money::qtyToMilli((string) $i['qty_ordered']),
                    'unit_cost' => Money::toPesewas((string) $i['unit_cost']), 'line_total' => Money::toPesewas((string) $i['line_total'])],
                    $t->all('SELECT * FROM purchase_order_items WHERE shop_id = :shop_id AND po_id = :p', ['p' => (int) $p['id']]));
                $this->writeItems($t, (int) $p['id'], $cur, $in['tax_total'] !== null ? Money::toPesewas($in['tax_total']) : Money::toPesewas((string) $p['tax_total']));
            }
            AuditService::log($ctx, 'po.updated', 'purchase_order', (int) $p['id'], null, $data + ['lines_replaced' => $lines !== null]);
        });
        return $this->ok($this->present($t, $t->findOrFail('purchase_orders', (int) $p['id']), true), 'Purchase order updated');
    }

    public function send(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $p = $this->load($req);
        if ((int) $t->value('SELECT COUNT(*) FROM purchase_order_items WHERE shop_id = :shop_id AND po_id = :p', ['p' => (int) $p['id']]) === 0) {
            throw new UnprocessableException('Add at least one product before sending.', 'PO_EMPTY');
        }
        DB::transaction(function () use ($ctx, $t, $p): void {
            StateMachine::transition($t, 'purchase_orders', (int) $p['id'], 'draft', 'sent', ['approved_by' => $ctx->userIdOrFail(), 'sent_at' => Clock::now()]);
            AuditService::log($ctx, 'po.sent', 'purchase_order', (int) $p['id'], ['status' => 'draft'], ['status' => 'sent']);
            NotificationService::toPermission($ctx->shopId, 'po.receive', (int) $p['location_id'], 'po.sent', 'Purchase order ' . $p['po_no'] . ' is on its way',
                'Receive the goods against this order when they arrive.', 'purchase_order', (int) $p['id'], '/purchasing?po=' . $p['id'], 'po_sent:' . $p['id']);
        });
        return $this->ok($this->present($t, $t->findOrFail('purchase_orders', (int) $p['id']), true), 'Purchase order approved and sent');
    }

    public function cancel(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $p = $this->load($req);
        $in = $this->validate($req, ['reason' => 'required|string|min:3|max:255']);
        if ((int) $t->value('SELECT COUNT(*) FROM goods_receipts WHERE shop_id = :shop_id AND po_id = :p', ['p' => (int) $p['id']]) > 0) {
            throw new UnprocessableException('Goods were already received on this order — close it instead of cancelling.', 'PO_HAS_RECEIPTS');
        }
        DB::transaction(function () use ($ctx, $t, $p, $in): void {
            StateMachine::transition($t, 'purchase_orders', (int) $p['id'], (string) $p['status'], 'cancelled', ['closed_at' => Clock::now(),
                'notes' => mb_substr(trim(($p['notes'] ? $p['notes'] . ' · ' : '') . 'Cancelled: ' . $in['reason']), 0, 500)]);
            AuditService::log($ctx, 'po.cancelled', 'purchase_order', (int) $p['id'], ['status' => $p['status']], ['status' => 'cancelled'], $in['reason']);
        });
        return $this->ok($this->present($t, $t->findOrFail('purchase_orders', (int) $p['id']), true), 'Purchase order cancelled');
    }

    public function close(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $p = $this->load($req);
        $in = $this->validate($req, ['reason' => 'nullable|string|max:255']);
        DB::transaction(function () use ($ctx, $t, $p, $in): void {
            StateMachine::transition($t, 'purchase_orders', (int) $p['id'], (string) $p['status'], 'closed', ['closed_at' => Clock::now()]);
            AuditService::log($ctx, 'po.closed', 'purchase_order', (int) $p['id'], ['status' => $p['status']], ['status' => 'closed'], $in['reason']);
        });
        return $this->ok($this->present($t, $t->findOrFail('purchase_orders', (int) $p['id']), true), 'Purchase order closed');
    }
}
