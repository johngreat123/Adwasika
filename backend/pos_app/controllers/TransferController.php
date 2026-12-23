<?php
/** Stock transfers between locations (spec 7). Business rules live in TransferService. */

declare(strict_types=1);

final class TransferController extends Controller
{
    private const ITEMS = ['product_id' => 'required|id', 'qty' => 'required|qty|positive'];

    public function index(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $pg = Paginator::fromRequest($req, ['created_at' => 's.id', 'status' => 's.status'], '-created_at');
        [$f1, $p1] = $ctx->locationFilter('s.from_location_id', 'fa');
        [$f2, $p2] = $ctx->locationFilter('s.to_location_id', 'fb');
        $where = "FROM stock_transfers s WHERE s.shop_id = :shop_id AND (($f1) OR ($f2))";
        $params = $p1 + $p2;
        if ($lid = $req->queryInt('location_id')) {
            $ctx->requireLocation($lid);
            $dir = $req->query('side');
            $where .= match ($dir) {
                'outgoing' => ' AND s.from_location_id = :lid',
                'incoming' => ' AND s.to_location_id = :lid',
                default    => ' AND (s.from_location_id = :lid OR s.to_location_id = :lid2)',
            };
            $params['lid'] = $lid;
            if (!in_array($dir, ['outgoing', 'incoming'], true)) {
                $params['lid2'] = $lid;
            }
        }
        $status = $req->query('status');
        if ($status === 'open') {
            $where .= " AND s.status IN ('draft','pending','approved','partially_approved','in_transit')";
        } elseif (is_string($status) && isset(StateMachine::MAPS['stock_transfers'][$status])) {
            $where .= ' AND s.status = :st';
            $params['st'] = $status;
        }
        if ($req->query('needs_action') === '1') {
            // Things waiting on me: approvals at my sources, receipts at my destinations.
            [$f3, $p3] = $ctx->locationFilter('s.from_location_id', 'fc');
            [$f3b, $p3b] = $ctx->locationFilter('s.from_location_id', 'fe');
            [$f4, $p4] = $ctx->locationFilter('s.to_location_id', 'fd');
            $where .= " AND ((s.status = 'pending' AND s.created_by <> :me AND $f3) OR (s.status IN ('approved','partially_approved') AND $f3b) OR (s.status = 'in_transit' AND $f4))";
            $params += $p3 + $p4 + $p3b + ['me' => (int) $ctx->userId];
        }
        if (($like = $pg->like()) !== null) {
            $where .= ' AND (s.transfer_no LIKE :q OR s.notes LIKE :q2)';
            $params += ['q' => $like, 'q2' => $like];
        }
        [$rows, $total] = $pg->run($t, 's.*', $where, $params);
        $counts = [];
        foreach ($t->all("SELECT s.status, COUNT(*) n FROM stock_transfers s WHERE s.shop_id = :shop_id AND (($f1) OR ($f2)) GROUP BY s.status", $p1 + $p2) as $c) {
            $counts[$c['status']] = (int) $c['n'];
        }
        return $pg->response($this->redact($req, array_map(fn (array $s): array => TransferService::present($ctx, $s), $rows)), $total, ['counts' => $counts]);
    }

    public function show(Request $req): Response
    {
        $ctx = $this->ctx($req);
        return $this->ok($this->redact($req, TransferService::present($ctx, TransferService::load($ctx, $req->paramInt('id')), true)));
    }

    public function store(Request $req): Response
    {
        $in = $this->validate($req, [
            'from_location_id' => 'required|id',
            'to_location_id'   => 'required|id',
            'direction'        => 'nullable|string|in:pull,push',
            'reason'           => 'nullable|string|in:replenishment,return_damaged,return_excess,rebalance',
            'notes'            => 'nullable|string|max:500',
            'items'            => 'required|list|min:1|max:300',
            'submit'           => 'nullable|boolean',
            'client_uuid'      => 'nullable|uuid',
        ]);
        $in['items'] = Validator::each($in['items'], self::ITEMS, 'items');
        $in['submit'] ??= true;
        $data = TransferService::create($this->ctx($req), $in);
        return $this->created($req, $this->redact($req, $data), 'stock_transfer', $data['id'],
            $data['status'] === 'draft' ? 'Draft saved' : ($data['direction'] === 'push' ? 'Transfer ready to dispatch' : 'Transfer request sent'));
    }

    public function update(Request $req): Response
    {
        $in = $this->validate($req, ['notes' => 'sometimes|nullable|string|max:500', 'items' => 'nullable|list|min:1|max:300']);
        if ($in['items'] !== null) {
            $in['items'] = Validator::each($in['items'], self::ITEMS, 'items');
        }
        return $this->ok($this->redact($req, TransferService::update($this->ctx($req), $req->paramInt('id'), $in)), 'Draft saved');
    }

    public function submit(Request $req): Response
    {
        return $this->ok($this->redact($req, TransferService::submit($this->ctx($req), $req->paramInt('id'))), 'Submitted');
    }

    /** @return array<int,string>|null */
    private function qtyMap(Request $req, string $field): ?array
    {
        $in = $this->validate($req, ['items' => 'nullable|list|max:300', 'note' => 'nullable|string|max:255']);
        if ($in['items'] === null) {
            return null;
        }
        $map = [];
        foreach (Validator::each($in['items'], ['product_id' => 'required|id', $field => 'required|qty'], 'items') as $it) {
            $map[$it['product_id']] = $it[$field];
        }
        return $map;
    }

    private function note(Request $req): ?string
    {
        return $this->validate($req, ['note' => 'nullable|string|max:255'])['note'];
    }

    public function approve(Request $req): Response
    {
        $data = TransferService::approve($this->ctx($req), $req->paramInt('id'), $this->qtyMap($req, 'qty_approved'), $this->note($req));
        return $this->ok($this->redact($req, $data), $data['status'] === 'completed' ? 'Approved and completed' : 'Approved');
    }

    public function reject(Request $req): Response
    {
        $in = $this->validate($req, ['reason' => 'required|string|min:3|max:255']);
        return $this->ok($this->redact($req, TransferService::reject($this->ctx($req), $req->paramInt('id'), $in['reason'])), 'Rejected');
    }

    public function dispatch(Request $req): Response
    {
        return $this->ok($this->redact($req, TransferService::dispatch($this->ctx($req), $req->paramInt('id'), $this->qtyMap($req, 'qty_dispatched'), $this->note($req))), 'Dispatched');
    }

    public function receive(Request $req): Response
    {
        return $this->ok($this->redact($req, TransferService::receive($this->ctx($req), $req->paramInt('id'), $this->qtyMap($req, 'qty_received'), $this->note($req))), 'Received');
    }

    public function cancel(Request $req): Response
    {
        $in = $this->validate($req, ['reason' => 'nullable|string|max:255']);
        return $this->ok($this->redact($req, TransferService::cancel($this->ctx($req), $req->paramInt('id'), $in['reason'])), 'Cancelled');
    }

    public function posFetch(Request $req): Response
    {
        $in = $this->validate($req, [
            'location_id' => 'nullable|id', 'items' => 'required|list|min:1|max:50',
            'client_uuid' => 'required|uuid', 'sale_client_uuid' => 'nullable|uuid',
        ]);
        $in['items'] = Validator::each($in['items'], self::ITEMS, 'items');
        $data = TransferService::posFetch($this->ctx($req), $in);
        return $this->created($req, Redactor::stripCost($data), 'stock_transfer', $data['id'],
            $data['instant'] ? 'Stock moved from the branch warehouse' : 'Request sent to the warehouse');
    }

    public function variances(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        [$f1, $p1] = $ctx->locationFilter('s.from_location_id', 'va');
        [$f2, $p2] = $ctx->locationFilter('s.to_location_id', 'vb');
        $status = $req->query('status', 'open');
        $where = in_array($status, ['open', 'resolved'], true) ? ' AND v.status = :st' : '';
        $params = $p1 + $p2 + ($where ? ['st' => $status] : []);
        $rows = $t->all("SELECT v.*, p.name, p.sku, s.transfer_no, lf.name from_name, lt.name to_name FROM transfer_variances v
                           JOIN stock_transfers s ON s.id = v.transfer_id JOIN products p ON p.id = v.product_id
                           JOIN locations lf ON lf.id = s.from_location_id JOIN locations lt ON lt.id = s.to_location_id
                          WHERE v.shop_id = :shop_id AND (($f1) OR ($f2))$where ORDER BY v.id DESC LIMIT 500", $params);
        return $this->ok($this->redact($req, array_map(static fn (array $v): array => [
            'id' => (int) $v['id'], 'transfer_id' => (int) $v['transfer_id'], 'transfer_no' => $v['transfer_no'], 'from' => $v['from_name'], 'to' => $v['to_name'],
            'product_id' => (int) $v['product_id'], 'name' => $v['name'], 'sku' => $v['sku'],
            'qty_dispatched' => Money::milliToQty(Money::qtyToMilli((string) $v['qty_dispatched'])), 'qty_received' => Money::milliToQty(Money::qtyToMilli((string) $v['qty_received'])),
            'qty_variance' => Money::milliToQty(Money::qtyToMilli((string) $v['qty_variance'])), 'value_at_cost' => Money::toPesewas((string) $v['value_at_cost']),
            'status' => $v['status'], 'resolution' => $v['resolution'], 'resolution_note' => $v['resolution_note'],
            'adjustment_id' => $v['adjustment_id'] !== null ? (int) $v['adjustment_id'] : null, 'created_at' => Clock::iso($v['created_at']),
        ], $rows)));
    }

    public function resolveVariance(Request $req): Response
    {
        $in = $this->validate($req, ['resolution' => 'required|string|in:loss,damage,found,recount', 'note' => 'nullable|string|max:255']);
        return $this->ok(TransferService::resolveVariance($this->ctx($req), $req->paramInt('id'), $in['resolution'], $in['note']), 'Variance resolved');
    }
}
