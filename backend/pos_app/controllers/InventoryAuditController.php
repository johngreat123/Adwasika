<?php
/**
 * Inventory audits (stocktake): draft → counting → submitted → approved → posted (or rejected / cancelled).
 *
 * Selling during a count — how it stays correct:
 *  - "Start" freezes a snapshot: each product's system qty AND the highest stock_movements.id at that instant.
 *  - Staff count shelves while the shop keeps trading. On submit, every line's movements_since =
 *    Σ qty_change of movements with id > snapshot id (sales, transfers, receipts during the count).
 *  - variance = counted − (snapshot + movements_since). So a sale during the count is neither
 *    a false shortage nor double-counted. Counters should count each shelf in one go.
 *  - Approval (by someone who neither created nor submitted the audit) posts audit_adjustment movements
 *    for the variances, using the cost snapshot taken at the start.
 */

declare(strict_types=1);

final class InventoryAuditController extends Controller
{
    private function present(TenantRepository $t, array $a, bool $items = false): array
    {
        $stats = $t->one('SELECT COUNT(*) n, SUM(counted_qty IS NOT NULL) counted FROM inventory_audit_items WHERE shop_id = :shop_id AND audit_id = :a', ['a' => (int) $a['id']]);
        $out = [
            'id' => (int) $a['id'], 'audit_no' => $a['audit_no'], 'location_id' => (int) $a['location_id'], 'location' => PurchasingService::locationName($t, (int) $a['location_id']),
            'scope' => $a['scope'], 'category_ids' => Json::tryDecode($a['category_ids'], []), 'status' => $a['status'],
            'snapshot_at' => Clock::iso($a['snapshot_at']), 'notes' => $a['notes'],
            'variance_qty' => $a['variance_qty'] !== null ? Money::milliToQty(Money::qtyToMilli((string) $a['variance_qty'])) : null,
            'variance_value' => $a['variance_value'] !== null ? Money::toPesewas((string) $a['variance_value']) : null,
            'line_count' => (int) $stats['n'], 'counted_count' => (int) $stats['counted'],
            'created_by' => PurchasingService::userName($t, (int) $a['created_by']), 'created_by_id' => (int) $a['created_by'],
            'submitted_by' => PurchasingService::userName($t, $a['submitted_by'] !== null ? (int) $a['submitted_by'] : null),
            'submitted_by_id' => $a['submitted_by'] !== null ? (int) $a['submitted_by'] : null, 'submitted_at' => Clock::iso($a['submitted_at']),
            'approved_by' => PurchasingService::userName($t, $a['approved_by'] !== null ? (int) $a['approved_by'] : null),
            'approved_at' => Clock::iso($a['approved_at']), 'posted_at' => Clock::iso($a['posted_at']), 'created_at' => Clock::iso($a['created_at']),
        ];
        if ($items) {
            $out['items'] = array_map(static fn (array $i): array => [
                'product_id' => (int) $i['product_id'], 'name' => $i['name'], 'sku' => $i['sku'], 'barcode' => $i['barcode'], 'unit' => $i['unit'], 'category' => $i['category'],
                'system_qty_snapshot' => Money::milliToQty(Money::qtyToMilli((string) $i['system_qty_snapshot'])),
                'counted_qty' => $i['counted_qty'] !== null ? Money::milliToQty(Money::qtyToMilli((string) $i['counted_qty'])) : null,
                'movements_since' => $i['movements_since'] !== null ? Money::milliToQty(Money::qtyToMilli((string) $i['movements_since'])) : null,
                'variance_qty' => $i['variance_qty'] !== null ? Money::milliToQty(Money::qtyToMilli((string) $i['variance_qty'])) : null,
                'unit_cost' => Money::toPesewas((string) $i['unit_cost']),
                'variance_value' => $i['variance_value'] !== null ? Money::toPesewas((string) $i['variance_value']) : null,
                'counted_at' => Clock::iso($i['counted_at']), 'note' => $i['note'],
            ], $t->all('SELECT i.*, p.name, p.sku, p.barcode, p.unit, c.name category FROM inventory_audit_items i JOIN products p ON p.id = i.product_id
                        LEFT JOIN categories c ON c.id = p.category_id WHERE i.shop_id = :shop_id AND i.audit_id = :a ORDER BY c.name, p.name', ['a' => (int) $a['id']]));
        }
        return $out;
    }

    private function load(Request $req): array
    {
        $a = $this->tenant($req)->findOrFail('inventory_audits', $req->paramInt('id'), 'Audit');
        $this->ctx($req)->requireLocation((int) $a['location_id']);
        return $a;
    }

    public function index(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $pg = Paginator::fromRequest($req, ['created_at' => 'a.id'], '-created_at');
        [$frag, $params] = $ctx->locationFilter('a.location_id');
        $where = "FROM inventory_audits a WHERE a.shop_id = :shop_id AND $frag";
        if ($v = $req->queryInt('location_id')) {
            $where .= ' AND a.location_id = :lid';
            $params['lid'] = $v;
        }
        if (($s = $req->query('status')) && in_array($s, ['draft', 'counting', 'submitted', 'approved', 'rejected', 'posted', 'cancelled'], true)) {
            $where .= ' AND a.status = :st';
            $params['st'] = $s;
        }
        if (($like = $pg->like()) !== null) {
            $where .= ' AND a.audit_no LIKE :q';
            $params['q'] = $like;
        }
        [$rows, $total] = $pg->run($t, 'a.*', $where, $params);
        return $pg->response($this->redact($req, array_map(fn (array $a): array => $this->present($t, $a), $rows)), $total);
    }

    public function show(Request $req): Response
    {
        return $this->ok($this->redact($req, $this->present($this->tenant($req), $this->load($req), true)));
    }

    public function store(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $in = $this->validate($req, ['location_id' => 'required|id', 'scope' => 'nullable|string|in:full,category', 'category_ids' => 'nullable|list|max:100',
            'notes' => 'nullable|string|max:500']);
        $ctx->requireLocation($in['location_id']);
        $t->findOrFail('locations', $in['location_id'], 'Location');
        $scope = $in['scope'] ?? 'full';
        $cats = [];
        if ($scope === 'category') {
            foreach ((array) $in['category_ids'] as $c) {
                $cats[] = (int) $t->findOrFail('categories', (int) $c, 'Category')['id'];
            }
            if (!$cats) {
                throw ValidationException::field('category_ids', 'Choose at least one category to count.');
            }
        }
        if ($t->value("SELECT id FROM inventory_audits WHERE shop_id = :shop_id AND location_id = :l AND status IN ('draft','counting','submitted')", ['l' => $in['location_id']]) !== null) {
            throw new ConflictException('This location already has an audit in progress. Finish or cancel it first.', 'AUDIT_IN_PROGRESS');
        }
        $id = DB::transaction(function () use ($ctx, $t, $in, $scope, $cats): int {
            $no = SequenceService::nextDoc($ctx->shopId, 'audit');
            $id = $t->insert('inventory_audits', ['audit_no' => $no, 'location_id' => $in['location_id'], 'scope' => $scope,
                'category_ids' => $cats ? Json::encode($cats) : null, 'status' => 'draft', 'notes' => $in['notes'], 'created_by' => $ctx->userIdOrFail()]);
            AuditService::log($ctx, 'audit.created', 'inventory_audit', $id, null, ['audit_no' => $no, 'location_id' => $in['location_id'], 'scope' => $scope]);
            return $id;
        });
        return $this->created($req, $this->present($t, $t->findOrFail('inventory_audits', $id)), 'inventory_audit', $id, 'Audit created — start it when counting begins');
    }

    public function start(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $a = $this->load($req);
        DB::transaction(function () use ($ctx, $t, $a): void {
            $cut = (int) DB::value('SELECT COALESCE(MAX(id), 0) FROM stock_movements WHERE shop_id = :s', ['s' => $ctx->shopId]);
            StateMachine::transition($t, 'inventory_audits', (int) $a['id'], 'draft', 'counting', ['snapshot_at' => Clock::now(), 'snapshot_movement_id' => $cut]);
            $sql = "SELECT p.id, p.buy_price, COALESCE(ps.qty, 0) qty FROM products p
                    LEFT JOIN product_stock ps ON ps.shop_id = p.shop_id AND ps.product_id = p.id AND ps.location_id = :l
                    WHERE p.shop_id = :shop_id AND p.deleted_at IS NULL AND (p.status = 'active' OR COALESCE(ps.qty, 0) <> 0)";
            $params = ['l' => (int) $a['location_id']];
            $cats = Json::tryDecode($a['category_ids'], []);
            if ($a['scope'] === 'category' && $cats) {
                $in = [];
                foreach (array_values($cats) as $n => $c) {
                    $in[] = ':c' . $n;
                    $params['c' . $n] = (int) $c;
                }
                $sql .= ' AND p.category_id IN (' . implode(',', $in) . ')';
            }
            foreach ($t->all($sql, $params) as $p) {
                $t->insert('inventory_audit_items', ['audit_id' => (int) $a['id'], 'product_id' => (int) $p['id'], 'system_qty_snapshot' => $p['qty'], 'unit_cost' => $p['buy_price']]);
            }
            AuditService::log($ctx, 'audit.started', 'inventory_audit', (int) $a['id'], ['status' => 'draft'], ['status' => 'counting', 'snapshot_movement_id' => $cut]);
        });
        return $this->ok($this->redact($req, $this->present($t, $t->findOrFail('inventory_audits', (int) $a['id']), true)), 'Snapshot frozen — start counting');
    }

    public function counts(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $a = $this->load($req);
        if ($a['status'] !== 'counting') {
            throw new ConflictException('Counts can only be entered while the audit is counting.', 'INVALID_STATE');
        }
        $in = $this->validate($req, ['items' => 'required|list|min:1|max:500']);
        $items = Validator::each($in['items'], ['product_id' => 'required|id', 'counted_qty' => 'nullable|qty', 'note' => 'nullable|string|max:255'], 'items');
        $n = DB::transaction(function () use ($ctx, $t, $a, $items): int {
            $n = 0;
            foreach ($items as $it) {
                $n += $t->exec('UPDATE inventory_audit_items SET counted_qty = :q, note = :note, counted_by = :u, counted_at = :at
                                WHERE shop_id = :shop_id AND audit_id = :a AND product_id = :p',
                    ['q' => $it['counted_qty'], 'note' => $it['note'], 'u' => $ctx->userIdOrFail(), 'at' => $it['counted_qty'] !== null ? Clock::now() : null,
                     'a' => (int) $a['id'], 'p' => $it['product_id']]);
            }
            return $n;
        });
        return $this->ok(['updated' => $n] + $this->present($t, $t->findOrFail('inventory_audits', (int) $a['id'])), $n . ' count(s) saved');
    }

    public function submit(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $a = $this->load($req);
        if ((int) $t->value('SELECT COUNT(*) FROM inventory_audit_items WHERE shop_id = :shop_id AND audit_id = :a AND counted_qty IS NOT NULL', ['a' => (int) $a['id']]) === 0) {
            throw new UnprocessableException('Enter at least one count before submitting.', 'NO_COUNTS');
        }
        DB::transaction(function () use ($ctx, $t, $a): void {
            StateMachine::transition($t, 'inventory_audits', (int) $a['id'], 'counting', 'submitted', ['submitted_by' => $ctx->userIdOrFail(), 'submitted_at' => Clock::now()]);
            $since = [];
            foreach ($t->all('SELECT product_id, SUM(qty_change) q FROM stock_movements WHERE shop_id = :shop_id AND location_id = :l AND id > :cut GROUP BY product_id',
                ['l' => (int) $a['location_id'], 'cut' => (int) $a['snapshot_movement_id']]) as $m) {
                $since[(int) $m['product_id']] = Money::qtyToMilli((string) $m['q']);
            }
            $vq = 0;
            $vv = 0;
            foreach ($t->all('SELECT * FROM inventory_audit_items WHERE shop_id = :shop_id AND audit_id = :a', ['a' => (int) $a['id']]) as $i) {
                if ($i['counted_qty'] === null) {
                    $t->exec('UPDATE inventory_audit_items SET movements_since = NULL, variance_qty = NULL, variance_value = NULL WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $i['id']]);
                    continue;
                }
                $ms = $since[(int) $i['product_id']] ?? 0;
                $var = Money::qtyToMilli((string) $i['counted_qty']) - (Money::qtyToMilli((string) $i['system_qty_snapshot']) + $ms);
                $val = ($var < 0 ? -1 : 1) * Money::lineAmount(Money::toPesewas((string) $i['unit_cost']), abs($var));
                $vq += $var;
                $vv += $val;
                $t->exec('UPDATE inventory_audit_items SET movements_since = :m, variance_qty = :v, variance_value = :vv WHERE shop_id = :shop_id AND id = :id',
                    ['m' => Money::milliToQty($ms), 'v' => Money::milliToQty($var), 'vv' => Money::format($val), 'id' => (int) $i['id']]);
            }
            $t->exec('UPDATE inventory_audits SET variance_qty = :q, variance_value = :v WHERE shop_id = :shop_id AND id = :id',
                ['q' => Money::milliToQty($vq), 'v' => Money::format($vv), 'id' => (int) $a['id']]);
            AuditService::log($ctx, 'audit.submitted', 'inventory_audit', (int) $a['id'], ['status' => 'counting'], ['status' => 'submitted', 'variance_value' => Money::format($vv)]);
            NotificationService::toPermission($ctx->shopId, 'audit.approve', (int) $a['location_id'], 'audit.submitted', 'Stock count ' . $a['audit_no'] . ' needs approval',
                'Variance GHS ' . Money::format($vv), 'inventory_audit', (int) $a['id'], '/audits?id=' . $a['id'], 'audit_submitted:' . $a['id'] . ':' . Clock::ts(),
                [(int) $a['created_by'], $ctx->userIdOrFail()]);
        });
        return $this->ok($this->redact($req, $this->present($t, $t->findOrFail('inventory_audits', (int) $a['id']), true)), 'Submitted for approval');
    }

    public function approve(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $a = $this->load($req);
        $in = $this->validate($req, ['note' => 'nullable|string|max:255']);
        $me = $ctx->userIdOrFail();
        if ($me === (int) $a['created_by'] || $me === (int) $a['submitted_by']) {
            throw new ForbiddenException('You created or submitted this count, so someone else must approve it.', 'MAKER_CHECKER');
        }
        DB::transaction(function () use ($ctx, $t, $a, $in, $me): void {
            StateMachine::transition($t, 'inventory_audits', (int) $a['id'], 'submitted', 'approved', ['approved_by' => $me, 'approved_at' => Clock::now()],
                'created_by <> :me AND submitted_by <> :me2', ['me' => $me, 'me2' => $me]);
            $lines = [];
            foreach ($t->all('SELECT product_id, variance_qty, unit_cost FROM inventory_audit_items WHERE shop_id = :shop_id AND audit_id = :a AND variance_qty IS NOT NULL AND variance_qty <> 0',
                ['a' => (int) $a['id']]) as $i) {
                $lines[] = ['product_id' => (int) $i['product_id'], 'location_id' => (int) $a['location_id'],
                    'qty_milli' => Money::qtyToMilli((string) $i['variance_qty']), 'unit_cost' => Money::toPesewas((string) $i['unit_cost'])];
            }
            if ($lines) {
                StockService::move($ctx->shopId, $lines, 'audit_adjustment', 'inventory_audit', (int) $a['id'], $me, $ctx->deviceId, 'Stock count ' . $a['audit_no'], true);
            }
            StateMachine::transition($t, 'inventory_audits', (int) $a['id'], 'approved', 'posted', ['posted_at' => Clock::now()]);
            AuditService::log($ctx, 'audit.posted', 'inventory_audit', (int) $a['id'], ['status' => 'submitted'],
                ['status' => 'posted', 'lines_adjusted' => count($lines), 'variance_value' => $a['variance_value']], $in['note']);
            $limit = Money::toPesewas((string) Settings::get($ctx->shopId, 'adjustment_alert_value', '500.00'));
            if ($limit > 0 && abs(Money::toPesewas((string) $a['variance_value'])) >= $limit) {
                $t->insert('fraud_alerts', ['rule_key' => 'large_audit_variance', 'severity' => 'warning', 'location_id' => (int) $a['location_id'],
                    'user_id' => (int) $a['submitted_by'], 'entity_type' => 'inventory_audit', 'entity_id' => (int) $a['id'], 'dedupe_key' => 'audit_var:' . $a['id'],
                    'details' => Json::encode(['audit_no' => $a['audit_no'], 'variance_value' => $a['variance_value']])], true);
            }
        });
        return $this->ok($this->redact($req, $this->present($t, $t->findOrFail('inventory_audits', (int) $a['id']), true)), 'Count approved — stock corrected');
    }

    public function reject(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $a = $this->load($req);
        $in = $this->validate($req, ['reason' => 'required|string|min:3|max:255', 'recount' => 'nullable|boolean']);
        DB::transaction(function () use ($ctx, $t, $a, $in): void {
            $notes = mb_substr(trim(($a['notes'] ? $a['notes'] . ' · ' : '') . 'Rejected: ' . $in['reason']), 0, 500);
            StateMachine::transition($t, 'inventory_audits', (int) $a['id'], 'submitted', ($in['recount'] ?? true) ? 'counting' : 'rejected', ['notes' => $notes]);
            AuditService::log($ctx, 'audit.rejected', 'inventory_audit', (int) $a['id'], ['status' => 'submitted'], ['recount' => $in['recount'] ?? true], $in['reason']);
            NotificationService::toUsers($ctx->shopId, array_values(array_unique(array_filter([(int) $a['created_by'], (int) $a['submitted_by']]))), 'audit.rejected',
                'Stock count ' . $a['audit_no'] . ' sent back', $in['reason'], 'inventory_audit', (int) $a['id'], '/audits?id=' . $a['id'], 'audit_rejected:' . $a['id'] . ':' . Clock::ts());
        });
        return $this->ok($this->present($t, $t->findOrFail('inventory_audits', (int) $a['id']), true), ($in['recount'] ?? true) ? 'Sent back for a recount' : 'Audit rejected');
    }

    public function cancel(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $a = $this->load($req);
        DB::transaction(function () use ($ctx, $t, $a): void {
            StateMachine::transition($t, 'inventory_audits', (int) $a['id'], (string) $a['status'], 'cancelled');
            AuditService::log($ctx, 'audit.cancelled', 'inventory_audit', (int) $a['id'], ['status' => $a['status']], ['status' => 'cancelled']);
        });
        return $this->ok($this->present($t, $t->findOrFail('inventory_audits', (int) $a['id'])), 'Audit cancelled');
    }
}
