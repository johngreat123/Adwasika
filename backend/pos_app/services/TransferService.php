<?php
/**
 * Stock transfers (spec 7). Pull requests (branch asks the warehouse), push sends (warehouse sends
 * without a request), returns, branch↔branch and POS "fetch from warehouse".
 *
 *  draft → pending → approved | partially_approved | rejected → in_transit → completed
 *  one-step mode (setting transfer_mode = one_step): approve = dispatch + receive at once.
 *
 * Stock is checked at approve / dispatch time, never at request time. Every change is a guarded
 * status UPDATE (StateMachine) + a stock_transfer_events row; stock moves through StockService.
 */

declare(strict_types=1);

final class TransferService
{
    public const OPEN = ['draft', 'pending', 'approved', 'partially_approved', 'in_transit'];

    public static function load(AuthContext $ctx, int $id): array
    {
        $tr = $ctx->tenant()->findOrFail('stock_transfers', $id, 'Transfer');
        if (!$ctx->canAccessLocation((int) $tr['from_location_id']) && !$ctx->canAccessLocation((int) $tr['to_location_id'])) {
            throw new ForbiddenException('This transfer is between locations outside your scope.', 'LOCATION_SCOPE_DENIED');
        }
        return $tr;
    }

    public static function present(AuthContext $ctx, array $tr, bool $detail = false): array
    {
        $t = $ctx->tenant();
        $id = (int) $tr['id'];
        $loc = static fn (int $lid): array => ($r = $t->one('SELECT id, name, code, type FROM locations WHERE shop_id = :shop_id AND id = :id', ['id' => $lid]))
            ? ['id' => (int) $r['id'], 'name' => $r['name'], 'code' => $r['code'], 'type' => $r['type']] : ['id' => $lid, 'name' => null, 'code' => null, 'type' => null];
        $user = static fn ($uid): ?array => $uid === null ? null
            : (($r = $t->one('SELECT id, name FROM users WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $uid])) ? ['id' => (int) $r['id'], 'name' => $r['name']] : null);
        $agg = $t->one('SELECT COUNT(*) n, COALESCE(SUM(qty_requested),0) req, COALESCE(SUM(COALESCE(qty_approved,0)),0) appr,
                               COALESCE(SUM(COALESCE(qty_dispatched,0)),0) disp, COALESCE(SUM(COALESCE(qty_received,0)),0) rec
                          FROM transfer_items WHERE shop_id = :shop_id AND transfer_id = :t', ['t' => $id]);
        $from = (int) $tr['from_location_id'];
        $to = (int) $tr['to_location_id'];
        $uid = $ctx->userId;
        $status = $tr['status'];
        $out = [
            'id' => $id, 'transfer_no' => $tr['transfer_no'], 'status' => $status, 'mode' => $tr['mode'], 'direction' => $tr['direction'],
            'reason' => $tr['reason'], 'notes' => $tr['notes'], 'rejection_reason' => $tr['rejection_reason'],
            'from' => $loc($from), 'to' => $loc($to),
            'line_count' => (int) $agg['n'],
            'totals' => [
                'requested' => Money::milliToQty(Money::qtyToMilli((string) $agg['req'])), 'approved' => Money::milliToQty(Money::qtyToMilli((string) $agg['appr'])),
                'dispatched' => Money::milliToQty(Money::qtyToMilli((string) $agg['disp'])), 'received' => Money::milliToQty(Money::qtyToMilli((string) $agg['rec'])),
            ],
            'created_by' => $user($tr['created_by']), 'approved_by' => $user($tr['approved_by']), 'dispatched_by' => $user($tr['dispatched_by']),
            'received_by' => $user($tr['received_by']), 'cancelled_by' => $user($tr['cancelled_by']),
            'created_at' => Clock::iso($tr['created_at']), 'approved_at' => Clock::iso($tr['approved_at']), 'dispatched_at' => Clock::iso($tr['dispatched_at']),
            'received_at' => Clock::iso($tr['received_at']), 'cancelled_at' => Clock::iso($tr['cancelled_at']),
            'can' => [
                'edit'     => $status === 'draft' && (int) $tr['created_by'] === $uid,
                'submit'   => $status === 'draft' && (int) $tr['created_by'] === $uid,
                'approve'  => $status === 'pending' && $ctx->can('transfer.approve') && $ctx->canAccessLocation($from) && (int) $tr['created_by'] !== $uid,
                'reject'   => $status === 'pending' && $ctx->can('transfer.approve') && $ctx->canAccessLocation($from) && (int) $tr['created_by'] !== $uid,
                'dispatch' => in_array($status, ['approved', 'partially_approved'], true) && ($ctx->can('transfer.dispatch') || $ctx->can('transfer.approve')) && $ctx->canAccessLocation($from),
                'receive'  => $status === 'in_transit' && $ctx->can('transfer.receive') && $ctx->canAccessLocation($to),
                'cancel'   => in_array($status, ['draft', 'pending', 'approved', 'partially_approved'], true)
                              && ((int) $tr['created_by'] === $uid || $ctx->can('transfer.cancel') || ($ctx->can('transfer.approve') && $ctx->canAccessLocation($from))),
            ],
        ];
        if ($detail) {
            $out['items'] = array_map(static fn (array $i): array => [
                'id' => (int) $i['id'], 'product_id' => (int) $i['product_id'], 'name' => $i['name'], 'sku' => $i['sku'], 'barcode' => $i['barcode'], 'unit' => $i['unit'],
                'qty_requested' => Money::milliToQty(Money::qtyToMilli((string) $i['qty_requested'])),
                'qty_approved' => $i['qty_approved'] !== null ? Money::milliToQty(Money::qtyToMilli((string) $i['qty_approved'])) : null,
                'qty_dispatched' => $i['qty_dispatched'] !== null ? Money::milliToQty(Money::qtyToMilli((string) $i['qty_dispatched'])) : null,
                'qty_received' => $i['qty_received'] !== null ? Money::milliToQty(Money::qtyToMilli((string) $i['qty_received'])) : null,
                'available_at_source' => Money::milliToQty(Money::qtyToMilli((string) ($i['src_qty'] ?? '0'))),
                'available_at_destination' => Money::milliToQty(Money::qtyToMilli((string) ($i['dst_qty'] ?? '0'))),
                'unit_cost' => $i['unit_cost'] !== null ? Money::toPesewas((string) $i['unit_cost']) : null, 'note' => $i['note'],
            ], $t->all('SELECT i.*, p.name, p.sku, p.barcode, p.unit, s.qty src_qty, d.qty dst_qty FROM transfer_items i JOIN products p ON p.id = i.product_id
                          LEFT JOIN product_stock s ON s.shop_id = i.shop_id AND s.product_id = i.product_id AND s.location_id = :f
                          LEFT JOIN product_stock d ON d.shop_id = i.shop_id AND d.product_id = i.product_id AND d.location_id = :tt
                         WHERE i.shop_id = :shop_id AND i.transfer_id = :t ORDER BY p.name', ['t' => $id, 'f' => $from, 'tt' => $to]));
            $out['events'] = array_map(static fn (array $e): array => [
                'from_status' => $e['from_status'], 'to_status' => $e['to_status'], 'user' => $e['uname'], 'reason' => $e['reason'], 'at' => Clock::iso($e['created_at']),
            ], $t->all('SELECT e.*, u.name uname FROM stock_transfer_events e LEFT JOIN users u ON u.id = e.user_id WHERE e.shop_id = :shop_id AND e.transfer_id = :t ORDER BY e.id', ['t' => $id]));
            $out['variances'] = array_map(static fn (array $v): array => [
                'id' => (int) $v['id'], 'product_id' => (int) $v['product_id'], 'name' => $v['name'],
                'qty_dispatched' => Money::milliToQty(Money::qtyToMilli((string) $v['qty_dispatched'])), 'qty_received' => Money::milliToQty(Money::qtyToMilli((string) $v['qty_received'])),
                'qty_variance' => Money::milliToQty(Money::qtyToMilli((string) $v['qty_variance'])), 'value_at_cost' => Money::toPesewas((string) $v['value_at_cost']),
                'status' => $v['status'], 'resolution' => $v['resolution'], 'resolution_note' => $v['resolution_note'],
            ], $t->all('SELECT v.*, p.name FROM transfer_variances v JOIN products p ON p.id = v.product_id WHERE v.shop_id = :shop_id AND v.transfer_id = :t', ['t' => $id]));
        }
        return $out;
    }

    private static function event(TenantRepository $t, int $id, ?string $from, string $to, int $userId, ?string $reason, ?array $details = null): void
    {
        $t->insert('stock_transfer_events', ['transfer_id' => $id, 'from_status' => $from, 'to_status' => $to, 'user_id' => $userId,
            'reason' => $reason !== null ? mb_substr($reason, 0, 255) : null, 'details' => $details !== null ? Json::encode($details) : null]);
    }

    private static function locations(TenantRepository $t, int $from, int $to): array
    {
        if ($from === $to) {
            throw ValidationException::field('to_location_id', 'Source and destination must be different.');
        }
        $f = $t->one('SELECT * FROM locations WHERE shop_id = :shop_id AND id = :id AND deleted_at IS NULL AND is_active = 1', ['id' => $from]);
        $d = $t->one('SELECT * FROM locations WHERE shop_id = :shop_id AND id = :id AND deleted_at IS NULL AND is_active = 1', ['id' => $to]);
        if ($f === null) {
            throw ValidationException::field('from_location_id', 'Pick an active location.');
        }
        if ($d === null) {
            throw ValidationException::field('to_location_id', 'Pick an active location.');
        }
        return [$f, $d];
    }

    /** Merge duplicate products; validate they exist and are active. @return array<int,int> product_id => qty milli */
    private static function itemMap(TenantRepository $t, array $items): array
    {
        $map = [];
        foreach ($items as $i => $it) {
            $p = $t->one('SELECT id, status FROM products WHERE shop_id = :shop_id AND id = :id AND deleted_at IS NULL', ['id' => (int) $it['product_id']]);
            if ($p === null) {
                throw ValidationException::field("items.$i.product_id", 'Product not found.');
            }
            $map[(int) $it['product_id']] = ($map[(int) $it['product_id']] ?? 0) + Money::qtyToMilli($it['qty']);
        }
        return $map;
    }

    private static function writeItems(TenantRepository $t, int $id, array $map): void
    {
        $t->exec('DELETE FROM transfer_items WHERE shop_id = :shop_id AND transfer_id = :t', ['t' => $id]);
        foreach ($map as $pid => $q) {
            $cost = (string) $t->value('SELECT buy_price FROM products WHERE shop_id = :shop_id AND id = :id', ['id' => $pid]);
            $t->insert('transfer_items', ['transfer_id' => $id, 'product_id' => $pid, 'qty_requested' => Money::milliToQty($q), 'unit_cost' => $cost]);
        }
    }

    public static function create(AuthContext $ctx, array $in): array
    {
        $t = $ctx->tenant();
        [$f, $d] = self::locations($t, $in['from_location_id'], $in['to_location_id']);
        $map = self::itemMap($t, $in['items']);
        // Push = the source side sends; pull = the destination side asks.
        $push = $in['direction'] === 'push' || (!$ctx->canAccessLocation((int) $d['id']) && $ctx->canAccessLocation((int) $f['id']));
        if ($push) {
            $ctx->require('transfer.create_push');
            $ctx->requireLocation((int) $f['id']);
        } else {
            $ctx->require('transfer.request');
            $ctx->requireLocation((int) $d['id']);
        }
        $reason = $in['reason'] ?? ($push ? 'rebalance' : 'replenishment');
        if (in_array($reason, ['return_damaged', 'return_excess'], true) && $d['type'] === 'branch') {
            throw ValidationException::field('reason', 'Returns go to a warehouse.');
        }
        $id = DB::transaction(static function () use ($ctx, $t, $in, $map, $push, $reason, $f, $d): int {
            if ($in['client_uuid'] !== null && ($existing = $t->value('SELECT id FROM stock_transfers WHERE shop_id = :shop_id AND client_uuid = :u', ['u' => $in['client_uuid']])) !== null) {
                return (int) $existing;
            }
            $no = SequenceService::nextDoc($ctx->shopId, 'transfer');
            $uid = $ctx->userIdOrFail();
            $id = $t->insert('stock_transfers', [
                'transfer_no' => $no, 'from_location_id' => (int) $f['id'], 'to_location_id' => (int) $d['id'], 'status' => 'draft',
                'mode' => Settings::get($ctx->shopId, 'transfer_mode', 'two_step') === 'one_step' ? 'one_step' : 'two_step',
                'direction' => $push ? 'push' : 'pull', 'reason' => $reason, 'notes' => $in['notes'], 'client_uuid' => $in['client_uuid'], 'created_by' => $uid,
            ]);
            self::writeItems($t, $id, $map);
            self::event($t, $id, null, 'draft', $uid, 'Created');
            AuditService::log($ctx, 'transfer.created', 'stock_transfer', $id, null,
                ['transfer_no' => $no, 'from' => $f['name'], 'to' => $d['name'], 'direction' => $push ? 'push' : 'pull', 'lines' => count($map)]);
            if ($in['submit'] ?? true) {
                self::doSubmit($ctx, $t, $id);
            }
            return $id;
        });
        return self::present($ctx, $t->findOrFail('stock_transfers', $id), true);
    }

    public static function update(AuthContext $ctx, int $id, array $in): array
    {
        $t = $ctx->tenant();
        $tr = self::load($ctx, $id);
        if ($tr['status'] !== 'draft' || (int) $tr['created_by'] !== $ctx->userId) {
            throw new ConflictException('Only your own draft transfers can be edited.', 'NOT_EDITABLE');
        }
        DB::transaction(static function () use ($ctx, $t, $id, $in): void {
            if ($in['items'] !== null) {
                self::writeItems($t, $id, self::itemMap($t, $in['items']));
            }
            if (array_key_exists('notes', $in)) {
                $t->exec('UPDATE stock_transfers SET notes = :n WHERE shop_id = :shop_id AND id = :id AND status = \'draft\'', ['n' => $in['notes'], 'id' => $id]);
            }
            AuditService::log($ctx, 'transfer.updated', 'stock_transfer', $id);
        });
        return self::present($ctx, $t->findOrFail('stock_transfers', $id), true);
    }

    private static function doSubmit(AuthContext $ctx, TenantRepository $t, int $id): void
    {
        $tr = $t->findOrFail('stock_transfers', $id);
        $uid = $ctx->userIdOrFail();
        if ($tr['direction'] === 'push') {
            // The sender is the source side: no request to approve; it is ready to dispatch.
            StateMachine::transition($t, 'stock_transfers', $id, 'draft', 'pending');
            self::event($t, $id, 'draft', 'pending', $uid, 'Submitted');
            $t->exec('UPDATE transfer_items SET qty_approved = qty_requested WHERE shop_id = :shop_id AND transfer_id = :t', ['t' => $id]);
            self::assertStock($ctx, $t, $id, 'qty_approved');
            StateMachine::transition($t, 'stock_transfers', $id, 'pending', 'approved', ['approved_at' => Clock::now()]);
            self::event($t, $id, 'pending', 'approved', $uid, 'Push transfer: ready to dispatch');
            if ($tr['mode'] === 'one_step') {
                self::complete($ctx, $t, $id, 'approved');
            }
            $to = (int) $tr['to_location_id'];
            NotificationService::toPermission($ctx->shopId, 'transfer.receive', $to, 'transfer.incoming', 'Stock is being sent to you: ' . $tr['transfer_no'],
                null, 'stock_transfer', $id, '/transfers/' . $id, 'trf_incoming:' . $id, [$uid]);
            return;
        }
        StateMachine::transition($t, 'stock_transfers', $id, 'draft', 'pending');
        self::event($t, $id, 'draft', 'pending', $uid, 'Submitted for approval');
        $toName = (string) $t->value('SELECT name FROM locations WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $tr['to_location_id']]);
        NotificationService::toPermission($ctx->shopId, 'transfer.approve', (int) $tr['from_location_id'], 'transfer.requested',
            'Transfer request ' . $tr['transfer_no'] . ' from ' . $toName, $tr['notes'], 'stock_transfer', $id, '/transfers/' . $id, 'trf_req:' . $id, [$uid]);
    }

    public static function submit(AuthContext $ctx, int $id): array
    {
        $t = $ctx->tenant();
        $tr = self::load($ctx, $id);
        if ((int) $tr['created_by'] !== $ctx->userId) {
            throw new ForbiddenException('Only the person who created this draft can submit it.');
        }
        DB::transaction(static fn () => self::doSubmit($ctx, $t, $id));
        return self::present($ctx, $t->findOrFail('stock_transfers', $id), true);
    }

    /** Check source stock for the given quantity column (approve/dispatch time). */
    private static function assertStock(AuthContext $ctx, TenantRepository $t, int $id, string $col): void
    {
        if (Settings::bool($ctx->shopId, 'allow_negative_stock')) {
            return;
        }
        $tr = $t->findOrFail('stock_transfers', $id);
        $short = [];
        foreach ($t->all("SELECT i.product_id, i.$col q, p.name, COALESCE(ps.qty,0) avail FROM transfer_items i JOIN products p ON p.id = i.product_id
                            LEFT JOIN product_stock ps ON ps.shop_id = i.shop_id AND ps.product_id = i.product_id AND ps.location_id = :f
                           WHERE i.shop_id = :shop_id AND i.transfer_id = :t", ['t' => $id, 'f' => (int) $tr['from_location_id']]) as $r) {
            $q = Money::qtyToMilli((string) ($r['q'] ?? '0'));
            $a = Money::qtyToMilli((string) $r['avail']);
            if ($q > $a) {
                $short[] = ['product_id' => (int) $r['product_id'], 'name' => $r['name'], 'location_id' => (int) $tr['from_location_id'],
                            'available' => Money::milliToQty(max(0, $a)), 'requested' => Money::milliToQty($q)];
            }
        }
        if ($short) {
            throw new InsufficientStockException($short, 'Not enough stock at the source for one or more items. Approve less, or reject.');
        }
    }

    /** @param array<int,string>|null $approved product_id => qty; null = approve everything as requested */
    public static function approve(AuthContext $ctx, int $id, ?array $approved, ?string $note): array
    {
        $t = $ctx->tenant();
        $tr = self::load($ctx, $id);
        $ctx->requireLocation((int) $tr['from_location_id']);
        $uid = $ctx->userIdOrFail();
        if ((int) $tr['created_by'] === $uid) {
            throw new ForbiddenException('You requested this transfer, so someone else must approve it.', 'MAKER_CHECKER');
        }
        DB::transaction(static function () use ($ctx, $t, $id, $tr, $approved, $note, $uid): void {
            $items = $t->all('SELECT id, product_id, qty_requested FROM transfer_items WHERE shop_id = :shop_id AND transfer_id = :t', ['t' => $id]);
            $partial = false;
            $any = false;
            foreach ($items as $i) {
                $req = Money::qtyToMilli((string) $i['qty_requested']);
                $q = $approved !== null && array_key_exists((int) $i['product_id'], $approved) ? Money::qtyToMilli($approved[(int) $i['product_id']]) : $req;
                if ($q < 0 || $q > $req) {
                    throw ValidationException::field('items', 'Approved quantity must be between 0 and the requested quantity.');
                }
                $partial = $partial || $q < $req;
                $any = $any || $q > 0;
                $t->exec('UPDATE transfer_items SET qty_approved = :q WHERE shop_id = :shop_id AND id = :id', ['q' => Money::milliToQty($q), 'id' => (int) $i['id']]);
            }
            if (!$any) {
                throw ValidationException::field('items', 'Approve at least one item, or reject the request.');
            }
            self::assertStock($ctx, $t, $id, 'qty_approved');
            $to = $partial ? 'partially_approved' : 'approved';
            StateMachine::transition($t, 'stock_transfers', $id, 'pending', $to, ['approved_by' => $uid, 'approved_at' => Clock::now()],
                'created_by <> :approver', ['approver' => $uid]);
            self::event($t, $id, 'pending', $to, $uid, $note ?? ($partial ? 'Approved in part' : 'Approved in full'));
            AuditService::log($ctx, 'transfer.approved', 'stock_transfer', $id, ['status' => 'pending'], ['status' => $to], $note);
            if ($tr['mode'] === 'one_step') {
                self::complete($ctx, $t, $id, $to);
            }
            NotificationService::toUsers($ctx->shopId, [(int) $tr['created_by']], 'transfer.approved',
                'Transfer ' . $tr['transfer_no'] . ($partial ? ' approved in part' : ' approved'), $note, 'stock_transfer', $id, '/transfers/' . $id, 'trf_appr:' . $id);
        });
        return self::present($ctx, $t->findOrFail('stock_transfers', $id), true);
    }

    public static function reject(AuthContext $ctx, int $id, string $reason): array
    {
        $t = $ctx->tenant();
        $tr = self::load($ctx, $id);
        $ctx->requireLocation((int) $tr['from_location_id']);
        $uid = $ctx->userIdOrFail();
        if ((int) $tr['created_by'] === $uid) {
            throw new ForbiddenException('Cancel your own request instead of rejecting it.', 'MAKER_CHECKER');
        }
        DB::transaction(static function () use ($ctx, $t, $id, $tr, $reason, $uid): void {
            StateMachine::transition($t, 'stock_transfers', $id, 'pending', 'rejected', ['rejection_reason' => $reason, 'approved_by' => $uid, 'approved_at' => Clock::now()],
                'created_by <> :approver', ['approver' => $uid]);
            self::event($t, $id, 'pending', 'rejected', $uid, $reason);
            AuditService::log($ctx, 'transfer.rejected', 'stock_transfer', $id, ['status' => 'pending'], ['status' => 'rejected'], $reason);
            NotificationService::toUsers($ctx->shopId, [(int) $tr['created_by']], 'transfer.rejected', 'Transfer ' . $tr['transfer_no'] . ' was rejected',
                $reason, 'stock_transfer', $id, '/transfers/' . $id, 'trf_rej:' . $id);
        });
        return self::present($ctx, $t->findOrFail('stock_transfers', $id), true);
    }

    /** @param array<int,string>|null $dispatched product_id => qty; null = everything approved */
    public static function dispatch(AuthContext $ctx, int $id, ?array $dispatched, ?string $note): array
    {
        $t = $ctx->tenant();
        $tr = self::load($ctx, $id);
        $ctx->requireLocation((int) $tr['from_location_id']);
        DB::transaction(static function () use ($ctx, $t, $id, $tr, $dispatched, $note): void {
            $uid = $ctx->userIdOrFail();
            $from = $tr['status'];
            if (!in_array($from, ['approved', 'partially_approved'], true)) {
                throw new ConflictException('Only approved transfers can be dispatched.', 'INVALID_TRANSITION');
            }
            $lines = [];
            foreach ($t->all('SELECT id, product_id, qty_approved, unit_cost FROM transfer_items WHERE shop_id = :shop_id AND transfer_id = :t', ['t' => $id]) as $i) {
                $appr = Money::qtyToMilli((string) ($i['qty_approved'] ?? '0'));
                $q = $dispatched !== null && array_key_exists((int) $i['product_id'], $dispatched) ? Money::qtyToMilli($dispatched[(int) $i['product_id']]) : $appr;
                if ($q < 0 || $q > $appr) {
                    throw ValidationException::field('items', 'Dispatched quantity must be between 0 and the approved quantity.');
                }
                $t->exec('UPDATE transfer_items SET qty_dispatched = :q WHERE shop_id = :shop_id AND id = :id', ['q' => Money::milliToQty($q), 'id' => (int) $i['id']]);
                $lines[] = ['product_id' => (int) $i['product_id'], 'location_id' => (int) $tr['from_location_id'], 'qty_milli' => -$q,
                            'unit_cost' => $i['unit_cost'] !== null ? Money::toPesewas((string) $i['unit_cost']) : null];
            }
            StockService::move($ctx->shopId, $lines, 'transfer_out', 'transfer', $id, $uid, $ctx->deviceId, 'Transfer ' . $tr['transfer_no']);
            StateMachine::transition($t, 'stock_transfers', $id, $from, 'in_transit', ['dispatched_by' => $uid, 'dispatched_at' => Clock::now()]);
            self::event($t, $id, $from, 'in_transit', $uid, $note ?? 'Dispatched');
            AuditService::log($ctx, 'transfer.dispatched', 'stock_transfer', $id, ['status' => $from], ['status' => 'in_transit'], $note);
            NotificationService::toPermission($ctx->shopId, 'transfer.receive', (int) $tr['to_location_id'], 'transfer.dispatched',
                'Transfer ' . $tr['transfer_no'] . ' is on its way', $note, 'stock_transfer', $id, '/transfers/' . $id, 'trf_disp:' . $id, [$uid]);
        });
        return self::present($ctx, $t->findOrFail('stock_transfers', $id), true);
    }

    /** @param array<int,string>|null $received product_id => qty; null = exactly what was dispatched */
    public static function receive(AuthContext $ctx, int $id, ?array $received, ?string $note): array
    {
        $t = $ctx->tenant();
        $tr = self::load($ctx, $id);
        $ctx->requireLocation((int) $tr['to_location_id']);
        DB::transaction(static function () use ($ctx, $t, $id, $tr, $received, $note): void {
            $uid = $ctx->userIdOrFail();
            $lines = [];
            $variances = 0;
            foreach ($t->all('SELECT i.*, p.buy_price FROM transfer_items i JOIN products p ON p.id = i.product_id WHERE i.shop_id = :shop_id AND i.transfer_id = :t', ['t' => $id]) as $i) {
                $disp = Money::qtyToMilli((string) ($i['qty_dispatched'] ?? '0'));
                $q = $received !== null && array_key_exists((int) $i['product_id'], $received) ? Money::qtyToMilli($received[(int) $i['product_id']]) : $disp;
                if ($q < 0) {
                    throw ValidationException::field('items', 'Received quantity cannot be negative.');
                }
                $t->exec('UPDATE transfer_items SET qty_received = :q WHERE shop_id = :shop_id AND id = :id', ['q' => Money::milliToQty($q), 'id' => (int) $i['id']]);
                $cost = Money::toPesewas((string) ($i['unit_cost'] ?? $i['buy_price']));
                $lines[] = ['product_id' => (int) $i['product_id'], 'location_id' => (int) $tr['to_location_id'], 'qty_milli' => $q, 'unit_cost' => $cost];
                if ($q !== $disp) {
                    $variances++;
                    $t->insert('transfer_variances', [
                        'transfer_id' => $id, 'transfer_item_id' => (int) $i['id'], 'product_id' => (int) $i['product_id'],
                        'qty_dispatched' => Money::milliToQty($disp), 'qty_received' => Money::milliToQty($q), 'qty_variance' => Money::milliToQty($q - $disp),
                        'value_at_cost' => Money::format(Money::lineAmount($cost, abs($q - $disp))),
                    ]);
                }
            }
            StockService::move($ctx->shopId, $lines, 'transfer_in', 'transfer', $id, $uid, $ctx->deviceId, 'Transfer ' . $tr['transfer_no'], true);
            StateMachine::transition($t, 'stock_transfers', $id, 'in_transit', 'completed', ['received_by' => $uid, 'received_at' => Clock::now()]);
            self::event($t, $id, 'in_transit', 'completed', $uid, $note ?? ($variances ? "Received with $variances variance(s)" : 'Received in full'));
            AuditService::log($ctx, 'transfer.received', 'stock_transfer', $id, ['status' => 'in_transit'], ['status' => 'completed', 'variances' => $variances], $note);
            $notify = array_filter([(int) $tr['created_by'], (int) ($tr['dispatched_by'] ?? 0)]);
            NotificationService::toUsers($ctx->shopId, $notify, 'transfer.received', 'Transfer ' . $tr['transfer_no'] . ' received'
                . ($variances ? " with $variances variance(s)" : ''), $note, 'stock_transfer', $id, '/transfers/' . $id, 'trf_recv:' . $id);
            if ($variances) {
                NotificationService::toPermission($ctx->shopId, 'transfer.variance_resolve', (int) $tr['from_location_id'], 'transfer.variance',
                    "Transfer {$tr['transfer_no']}: $variances line(s) did not match", 'Resolve the variance', 'stock_transfer', $id, '/transfers/' . $id, 'trf_var:' . $id);
            }
        });
        return self::present($ctx, $t->findOrFail('stock_transfers', $id), true);
    }

    /** One-step completion: dispatch and receive exactly the approved quantities. */
    private static function complete(AuthContext $ctx, TenantRepository $t, int $id, string $from): void
    {
        $tr = $t->findOrFail('stock_transfers', $id);
        $uid = $ctx->userIdOrFail();
        $out = [];
        $in = [];
        foreach ($t->all('SELECT id, product_id, qty_approved, unit_cost FROM transfer_items WHERE shop_id = :shop_id AND transfer_id = :t', ['t' => $id]) as $i) {
            $q = Money::qtyToMilli((string) ($i['qty_approved'] ?? '0'));
            $t->exec('UPDATE transfer_items SET qty_dispatched = :q, qty_received = :q2 WHERE shop_id = :shop_id AND id = :id',
                ['q' => Money::milliToQty($q), 'q2' => Money::milliToQty($q), 'id' => (int) $i['id']]);
            $cost = $i['unit_cost'] !== null ? Money::toPesewas((string) $i['unit_cost']) : null;
            $out[] = ['product_id' => (int) $i['product_id'], 'location_id' => (int) $tr['from_location_id'], 'qty_milli' => -$q, 'unit_cost' => $cost];
            $in[] = ['product_id' => (int) $i['product_id'], 'location_id' => (int) $tr['to_location_id'], 'qty_milli' => $q, 'unit_cost' => $cost];
        }
        StockService::move($ctx->shopId, $out, 'transfer_out', 'transfer', $id, $uid, $ctx->deviceId, 'Transfer ' . $tr['transfer_no']);
        StockService::move($ctx->shopId, $in, 'transfer_in', 'transfer', $id, $uid, $ctx->deviceId, 'Transfer ' . $tr['transfer_no'], true);
        $now = Clock::now();
        StateMachine::transition($t, 'stock_transfers', $id, $from, 'completed', ['dispatched_by' => $uid, 'dispatched_at' => $now, 'received_by' => $uid, 'received_at' => $now]);
        self::event($t, $id, $from, 'completed', $uid, 'One-step transfer completed');
    }

    public static function cancel(AuthContext $ctx, int $id, ?string $reason): array
    {
        $t = $ctx->tenant();
        $tr = self::load($ctx, $id);
        $uid = $ctx->userIdOrFail();
        $mine = (int) $tr['created_by'] === $uid;
        if (!$mine && !$ctx->can('transfer.cancel') && !($ctx->can('transfer.approve') && $ctx->canAccessLocation((int) $tr['from_location_id']))) {
            throw new ForbiddenException('You cannot cancel this transfer.');
        }
        if ($tr['status'] === 'in_transit') {
            throw new ConflictException('Stock is already on its way. Receive it (record what actually arrived) instead of cancelling.', 'IN_TRANSIT');
        }
        DB::transaction(static function () use ($ctx, $t, $id, $tr, $reason, $uid): void {
            StateMachine::transition($t, 'stock_transfers', $id, $tr['status'], 'cancelled', ['cancelled_by' => $uid, 'cancelled_at' => Clock::now()]);
            self::event($t, $id, $tr['status'], 'cancelled', $uid, $reason ?? 'Cancelled');
            AuditService::log($ctx, 'transfer.cancelled', 'stock_transfer', $id, ['status' => $tr['status']], ['status' => 'cancelled'], $reason);
        });
        return self::present($ctx, $t->findOrFail('stock_transfers', $id), true);
    }

    /**
     * POS "Fetch from warehouse" (spec 8): branch warehouse → the till's branch.
     * Instant (completed in one transaction) with transfer.instant_fetch or pos_fetch_auto_approve,
     * otherwise a pending request for the warehouse manager.
     */
    public static function posFetch(AuthContext $ctx, array $in): array
    {
        $t = $ctx->tenant();
        $branchLoc = $ctx->pinnedLocationId ?? $in['location_id'];
        if ($branchLoc === null) {
            throw ValidationException::field('location_id', 'Which branch is fetching?');
        }
        $ctx->requireLocation($branchLoc);
        $branch = $t->one("SELECT b.id FROM branches b JOIN locations l ON l.id = b.location_id WHERE b.shop_id = :shop_id AND b.location_id = :l AND l.type = 'branch'", ['l' => $branchLoc]);
        if ($branch === null) {
            throw ValidationException::field('location_id', 'Fetching works from a branch till.');
        }
        $wh = $t->value("SELECT id FROM locations WHERE shop_id = :shop_id AND type = 'branch_warehouse' AND branch_id = :b AND is_active = 1 AND deleted_at IS NULL", ['b' => (int) $branch['id']]);
        if ($wh === null) {
            throw new ConflictException('This branch has no warehouse to fetch from.', 'NO_BRANCH_WAREHOUSE');
        }
        $wh = (int) $wh;
        $map = self::itemMap($t, $in['items']);
        $instant = $ctx->can('transfer.instant_fetch') || Settings::bool($ctx->shopId, 'pos_fetch_auto_approve');
        $id = DB::transaction(static function () use ($ctx, $t, $in, $map, $instant, $wh, $branchLoc): int {
            if (($existing = $t->value('SELECT id FROM stock_transfers WHERE shop_id = :shop_id AND client_uuid = :u', ['u' => $in['client_uuid']])) !== null) {
                return (int) $existing;
            }
            $uid = $ctx->userIdOrFail();
            $no = SequenceService::nextDoc($ctx->shopId, 'transfer');
            $id = $t->insert('stock_transfers', [
                'transfer_no' => $no, 'from_location_id' => $wh, 'to_location_id' => $branchLoc, 'status' => $instant ? 'pending' : 'draft',
                'mode' => 'pos_fetch', 'direction' => 'pull', 'reason' => 'pos_fetch', 'notes' => 'Fetched from the till',
                'sale_client_uuid' => $in['sale_client_uuid'], 'client_uuid' => $in['client_uuid'], 'created_by' => $uid,
            ]);
            self::writeItems($t, $id, $map);
            if ($instant) {
                self::event($t, $id, null, 'pending', $uid, 'POS fetch');
                $t->exec('UPDATE transfer_items SET qty_approved = qty_requested WHERE shop_id = :shop_id AND transfer_id = :t', ['t' => $id]);
                self::assertStock($ctx, $t, $id, 'qty_approved');
                StateMachine::transition($t, 'stock_transfers', $id, 'pending', 'approved', ['approved_by' => $uid, 'approved_at' => Clock::now()]);
                self::complete($ctx, $t, $id, 'approved');
                AuditService::log($ctx, 'transfer.pos_fetch', 'stock_transfer', $id, null, ['transfer_no' => $no, 'instant' => true]);
            } else {
                self::event($t, $id, null, 'draft', $uid, 'POS fetch request');
                self::doSubmit($ctx, $t, $id);
                AuditService::log($ctx, 'transfer.pos_fetch', 'stock_transfer', $id, null, ['transfer_no' => $no, 'instant' => false]);
            }
            return $id;
        });
        $tr = $t->findOrFail('stock_transfers', $id);
        return self::present($ctx, $tr, true) + ['instant' => $tr['status'] === 'completed'];
    }

    public static function resolveVariance(AuthContext $ctx, int $varianceId, string $resolution, ?string $note): array
    {
        $t = $ctx->tenant();
        $v = $t->findOrFail('transfer_variances', $varianceId, 'Variance');
        $tr = self::load($ctx, (int) $v['transfer_id']);
        if ($v['status'] !== 'open') {
            throw new ConflictException('This variance is already resolved.', 'STATE_CONFLICT');
        }
        return DB::transaction(static function () use ($ctx, $t, $v, $tr, $resolution, $note, $varianceId): array {
            $uid = $ctx->userIdOrFail();
            $adjId = null;
            $varMilli = Money::qtyToMilli((string) $v['qty_variance']);
            if (in_array($resolution, ['found', 'recount'], true) && $varMilli !== 0) {
                // Put the destination right through a normal (approved-by-someone-else) adjustment.
                $no = SequenceService::nextDoc($ctx->shopId, 'adjustment');
                $cost = (string) $t->value('SELECT unit_cost FROM transfer_items WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $v['transfer_item_id']]);
                $adjId = $t->insert('stock_adjustments', [
                    'adjustment_no' => $no, 'location_id' => (int) $tr['to_location_id'], 'type' => 'adjustment', 'status' => 'pending',
                    'reason' => 'Transfer ' . $tr['transfer_no'] . ' variance: ' . $resolution . ($note ? ' — ' . $note : ''),
                    'value_at_cost' => $v['value_at_cost'], 'source_type' => 'transfer_variance', 'source_id' => $varianceId, 'created_by' => $uid,
                ]);
                $t->insert('stock_adjustment_items', ['adjustment_id' => $adjId, 'product_id' => (int) $v['product_id'],
                    'qty_change' => Money::milliToQty(-$varMilli), 'unit_cost' => $cost !== '' ? $cost : '0.00', 'note' => $resolution]);
                NotificationService::toPermission($ctx->shopId, 'stock.adjust_approve', (int) $tr['to_location_id'], 'adjustment.pending',
                    "Stock adjustment $no needs approval", 'From transfer variance', 'stock_adjustment', $adjId, '/inventory/adjustments/' . $adjId, 'adj_pending:' . $adjId, [$uid]);
            }
            $n = $t->exec("UPDATE transfer_variances SET status = 'resolved', resolution = :r, resolution_note = :n, adjustment_id = :a, resolved_by = :u, resolved_at = :at
                            WHERE shop_id = :shop_id AND id = :id AND status = 'open'",
                ['r' => $resolution, 'n' => $note, 'a' => $adjId, 'u' => $uid, 'at' => Clock::now(), 'id' => $varianceId]);
            if ($n === 0) {
                throw new ConflictException('This variance is already resolved.', 'STATE_CONFLICT');
            }
            AuditService::log($ctx, 'transfer.variance_resolved', 'transfer_variance', $varianceId, ['status' => 'open'],
                ['status' => 'resolved', 'resolution' => $resolution, 'adjustment_id' => $adjId], $note);
            return ['id' => $varianceId, 'status' => 'resolved', 'resolution' => $resolution, 'adjustment_id' => $adjId];
        });
    }
}
