<?php
/**
 * Stock adjustments with maker–checker (spec 11F-7): the creator cannot approve.
 * Stock only moves on approval (through StockService). Small adjustments can be auto-approved
 * when the creator also holds stock.adjust_approve AND the value is under the shop's threshold
 * (setting adjustment_auto_approve_limit, default 0 = never).
 */

declare(strict_types=1);

final class AdjustmentController extends Controller
{
    private function present(TenantRepository $t, array $a, bool $items = false): array
    {
        $names = [];
        foreach (array_filter([(int) $a['created_by'], (int) ($a['approved_by'] ?? 0)]) as $uid) {
            $names[$uid] = $t->value('SELECT name FROM users WHERE shop_id = :shop_id AND id = :id', ['id' => $uid]);
        }
        $out = [
            'id' => (int) $a['id'], 'adjustment_no' => $a['adjustment_no'], 'location_id' => (int) $a['location_id'],
            'location' => $t->value('SELECT name FROM locations WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $a['location_id']]),
            'type' => $a['type'], 'status' => $a['status'], 'reason' => $a['reason'],
            'value_at_cost' => Money::toPesewas((string) $a['value_at_cost']),
            'source_type' => $a['source_type'], 'source_id' => $a['source_id'] !== null ? (int) $a['source_id'] : null,
            'created_by' => ['id' => (int) $a['created_by'], 'name' => $names[(int) $a['created_by']] ?? null],
            'approved_by' => $a['approved_by'] !== null ? ['id' => (int) $a['approved_by'], 'name' => $names[(int) $a['approved_by']] ?? null] : null,
            'approved_at' => Clock::iso($a['approved_at']), 'rejected_reason' => $a['rejected_reason'],
            'created_at' => Clock::iso($a['created_at']),
            'line_count' => (int) $t->value('SELECT COUNT(*) FROM stock_adjustment_items WHERE shop_id = :shop_id AND adjustment_id = :a', ['a' => (int) $a['id']]),
        ];
        if ($items) {
            $out['items'] = array_map(static fn (array $i): array => [
                'product_id' => (int) $i['product_id'], 'name' => $i['name'], 'sku' => $i['sku'], 'unit' => $i['unit'],
                'qty_change' => Money::milliToQty(Money::qtyToMilli((string) $i['qty_change'])),
                'unit_cost' => Money::toPesewas((string) $i['unit_cost']), 'note' => $i['note'],
                'on_hand' => Money::milliToQty(Money::qtyToMilli((string) ($i['on_hand'] ?? '0'))),
            ], $t->all('SELECT i.*, p.name, p.sku, p.unit, ps.qty on_hand FROM stock_adjustment_items i JOIN products p ON p.id = i.product_id
                          LEFT JOIN product_stock ps ON ps.shop_id = i.shop_id AND ps.product_id = i.product_id AND ps.location_id = :l
                         WHERE i.shop_id = :shop_id AND i.adjustment_id = :a ORDER BY p.name', ['a' => (int) $a['id'], 'l' => (int) $a['location_id']]));
        }
        return $out;
    }

    private function load(Request $req): array
    {
        $a = $this->tenant($req)->findOrFail('stock_adjustments', $req->paramInt('id'), 'Adjustment');
        $this->ctx($req)->requireLocation((int) $a['location_id']);
        return $a;
    }

    public function index(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $pg = Paginator::fromRequest($req, ['created_at' => 'a.id', 'value' => 'a.value_at_cost'], '-created_at');
        [$frag, $params] = $ctx->locationFilter('a.location_id');
        $where = "FROM stock_adjustments a WHERE a.shop_id = :shop_id AND $frag";
        if ($lid = $req->queryInt('location_id')) {
            $where .= ' AND a.location_id = :lid';
            $params['lid'] = $lid;
        }
        if (($s = $req->query('status')) && in_array($s, ['pending', 'approved', 'rejected', 'cancelled'], true)) {
            $where .= ' AND a.status = :st';
            $params['st'] = $s;
        }
        if (($like = $pg->like()) !== null) {
            $where .= ' AND (a.adjustment_no LIKE :q OR a.reason LIKE :q2)';
            $params += ['q' => $like, 'q2' => $like];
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
        $in = $this->validate($req, [
            'location_id' => 'required|id',
            'type'        => 'nullable|string|in:adjustment,damage,return_to_supplier',
            'reason'      => 'required|string|min:3|max:255',
            'items'       => 'required|list|min:1|max:200',
            'client_uuid' => 'nullable|uuid',
        ]);
        $items = Validator::each($in['items'], ['product_id' => 'required|id', 'qty_change' => 'required|signed_qty|nonzero', 'note' => 'nullable|string|max:255'], 'items');
        $type = $in['type'] ?? 'adjustment';
        if ($type !== 'adjustment') {
            foreach ($items as $i => $it) {
                if (Money::qtyToMilli($it['qty_change']) > 0) {
                    throw ValidationException::field("items.$i.qty_change", 'Damage and supplier returns can only reduce stock.');
                }
            }
        }
        $ctx->requireLocation($in['location_id']);
        $t->findOrFail('locations', $in['location_id'], 'Location');
        $id = DB::transaction(function () use ($ctx, $t, $in, $items, $type): int {
            if ($in['client_uuid'] !== null && ($existing = $t->value('SELECT id FROM stock_adjustments WHERE shop_id = :shop_id AND client_uuid = :u', ['u' => $in['client_uuid']])) !== null) {
                return (int) $existing;
            }
            $value = 0;
            $lines = [];
            foreach ($items as $it) {
                $p = $t->findOrFail('products', $it['product_id'], 'Product');
                $cost = Money::toPesewas((string) $p['buy_price']);
                $qm = Money::qtyToMilli($it['qty_change']);
                $value += Money::lineAmount($cost, abs($qm));
                $lines[$it['product_id']] = ['product_id' => $it['product_id'], 'qty_change' => $it['qty_change'], 'unit_cost' => Money::format($cost), 'note' => $it['note']];
            }
            $no = SequenceService::nextDoc($ctx->shopId, 'adjustment');
            $id = $t->insert('stock_adjustments', [
                'adjustment_no' => $no, 'location_id' => $in['location_id'], 'type' => $type, 'status' => 'pending',
                'reason' => $in['reason'], 'value_at_cost' => Money::format($value), 'source_type' => 'manual',
                'created_by' => $ctx->userIdOrFail(), 'client_uuid' => $in['client_uuid'],
            ]);
            foreach ($lines as $l) {
                $t->insert('stock_adjustment_items', ['adjustment_id' => $id] + $l);
            }
            AuditService::log($ctx, 'stock.adjustment_requested', 'stock_adjustment', $id, null,
                ['adjustment_no' => $no, 'location_id' => $in['location_id'], 'value_at_cost' => Money::format($value), 'lines' => count($lines)], $in['reason']);
            $loc = (string) $t->value('SELECT name FROM locations WHERE shop_id = :shop_id AND id = :id', ['id' => $in['location_id']]);
            NotificationService::toPermission($ctx->shopId, 'stock.adjust_approve', $in['location_id'], 'adjustment.pending',
                "Stock adjustment $no needs approval", $loc . ' — ' . $in['reason'], 'stock_adjustment', $id, '/inventory/adjustments/' . $id,
                'adj_pending:' . $id, [$ctx->userIdOrFail()]);
            $limit = Money::toPesewas((string) Settings::get($ctx->shopId, 'adjustment_auto_approve_limit', '0'));
            if ($limit > 0 && $value <= $limit && $ctx->can('stock.adjust_approve')) {
                $this->post($ctx, $t, $id, null, true);
            }
            return $id;
        });
        $a = $t->findOrFail('stock_adjustments', $id);
        return $this->created($req, $this->redact($req, $this->present($t, $a, true)), 'stock_adjustment', $id,
            $a['status'] === 'approved' ? 'Adjustment posted' : 'Adjustment sent for approval');
    }

    /** Approve and post the movements. $system = auto-approval under the threshold (no maker–checker). */
    private function post(AuthContext $ctx, TenantRepository $t, int $id, ?string $note, bool $system = false): void
    {
        $a = $t->findOrFail('stock_adjustments', $id, 'Adjustment');
        $approver = $ctx->userIdOrFail();
        if (!$system && (int) $a['created_by'] === $approver) {
            throw new ForbiddenException('You created this adjustment, so someone else must approve it.', 'MAKER_CHECKER');
        }
        $extra = ['approved_at' => Clock::now()];
        $guard = '';
        $gp = [];
        if (!$system) {
            $extra['approved_by'] = $approver;
            $guard = 'created_by <> :approver';
            $gp = ['approver' => $approver];
        }
        StateMachine::transition($t, 'stock_adjustments', $id, 'pending', 'approved', $extra, $guard, $gp);
        $items = $t->all('SELECT * FROM stock_adjustment_items WHERE shop_id = :shop_id AND adjustment_id = :a', ['a' => $id]);
        $lines = array_map(static fn (array $i): array => [
            'product_id' => (int) $i['product_id'], 'location_id' => (int) $a['location_id'],
            'qty_milli' => Money::qtyToMilli((string) $i['qty_change']), 'unit_cost' => Money::toPesewas((string) $i['unit_cost']),
        ], $items);
        StockService::move($ctx->shopId, $lines, $a['type'], 'adjustment', $id, $approver, $ctx->deviceId, $a['reason']);
        AuditService::log($ctx, 'stock.adjustment_approved', 'stock_adjustment', $id, ['status' => 'pending'],
            ['status' => 'approved', 'auto' => $system, 'value_at_cost' => $a['value_at_cost']], $note);
        if (!$system) {
            NotificationService::toUsers($ctx->shopId, [(int) $a['created_by']], 'adjustment.approved', 'Adjustment ' . $a['adjustment_no'] . ' approved',
                $note, 'stock_adjustment', $id, '/inventory/adjustments/' . $id, 'adj_approved:' . $id);
        }
        $fraudLimit = Money::toPesewas((string) Settings::get($ctx->shopId, 'fraud_adjustment_value', '1000.00'));
        if ($fraudLimit > 0 && Money::toPesewas((string) $a['value_at_cost']) >= $fraudLimit) {
            $t->insert('fraud_alerts', [
                'rule_key' => 'large_adjustment', 'severity' => 'warning', 'location_id' => (int) $a['location_id'], 'user_id' => (int) $a['created_by'],
                'entity_type' => 'stock_adjustment', 'entity_id' => $id, 'dedupe_key' => 'large_adj:' . $id,
                'details' => Json::encode(['adjustment_no' => $a['adjustment_no'], 'value_at_cost' => $a['value_at_cost']]),
            ], true);
        }
    }

    public function approve(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $a = $this->load($req);
        $in = $this->validate($req, ['note' => 'nullable|string|max:255']);
        DB::transaction(fn () => $this->post($ctx, $t, (int) $a['id'], $in['note']));
        return $this->ok($this->redact($req, $this->present($t, $t->findOrFail('stock_adjustments', (int) $a['id']), true)), 'Adjustment approved and posted');
    }

    public function reject(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $a = $this->load($req);
        $in = $this->validate($req, ['reason' => 'required|string|min:3|max:255']);
        if ((int) $a['created_by'] === $ctx->userId) {
            throw new ForbiddenException('Cancel your own adjustment instead of rejecting it.', 'MAKER_CHECKER');
        }
        DB::transaction(function () use ($ctx, $t, $a, $in): void {
            StateMachine::transition($t, 'stock_adjustments', (int) $a['id'], 'pending', 'rejected', ['approved_by' => $ctx->userIdOrFail(), 'rejected_reason' => $in['reason']]);
            AuditService::log($ctx, 'stock.adjustment_rejected', 'stock_adjustment', (int) $a['id'], ['status' => 'pending'], ['status' => 'rejected'], $in['reason']);
            NotificationService::toUsers($ctx->shopId, [(int) $a['created_by']], 'adjustment.rejected', 'Adjustment ' . $a['adjustment_no'] . ' rejected',
                $in['reason'], 'stock_adjustment', (int) $a['id'], '/inventory/adjustments/' . $a['id'], 'adj_rejected:' . $a['id']);
        });
        return $this->ok($this->present($t, $t->findOrFail('stock_adjustments', (int) $a['id'])), 'Adjustment rejected');
    }

    public function cancel(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $a = $this->load($req);
        if ((int) $a['created_by'] !== $ctx->userId && !$ctx->can('stock.adjust_approve')) {
            throw new ForbiddenException('Only the person who created it (or an approver) can cancel this adjustment.');
        }
        DB::transaction(function () use ($ctx, $t, $a): void {
            StateMachine::transition($t, 'stock_adjustments', (int) $a['id'], 'pending', 'cancelled');
            AuditService::log($ctx, 'stock.adjustment_cancelled', 'stock_adjustment', (int) $a['id'], ['status' => 'pending'], ['status' => 'cancelled']);
        });
        return $this->ok($this->present($t, $t->findOrFail('stock_adjustments', (int) $a['id'])), 'Adjustment cancelled');
    }
}
