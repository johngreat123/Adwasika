<?php
/**
 * Branch End-of-Day (Section 11E): a day can be closed when every shift is closed, every till's sync queue is
 * empty, and reconciliations 1–3 (stock ledger, sale integrity, shift cash) have passed — or their open
 * exceptions are acknowledged by the person closing. Re-opening needs step-up and a reason.
 */

declare(strict_types=1);

final class DayCloseController extends Controller
{
    /** @return array{checks: array, blocking: int, warnings: int, figures: array} */
    private function evaluate(AuthContext $ctx, TenantRepository $t, int $locationId, string $date): array
    {
        // Fresh results for this location before deciding.
        foreach (['stock_ledger' => [], 'sale_integrity' => ['days' => 2], 'shift_cash' => ['days' => 2]] as $type => $scope) {
            ReconciliationService::run($ctx->shopId, $type, 'user', $ctx->userId, $scope);
        }
        $checks = [];
        $open = $t->all("SELECT sh.id, u.name, sh.opened_at FROM shifts sh LEFT JOIN users u ON u.id = sh.user_id
                         WHERE sh.shop_id = :shop_id AND sh.location_id = :l AND sh.status = 'open' AND DATE(sh.opened_at) <= :d", ['l' => $locationId, 'd' => $date]);
        $checks[] = ['key' => 'shifts_closed', 'label' => 'All shifts closed', 'status' => $open ? 'fail' : 'pass',
            'detail' => $open ? count($open) . ' shift(s) still open: ' . implode(', ', array_map(static fn ($s) => ($s['name'] ?? '?') . ' since ' . substr((string) $s['opened_at'], 11, 5), $open)) : null];
        $queued = $t->all("SELECT name, queue_pending FROM devices WHERE shop_id = :shop_id AND location_id = :l AND status = 'active' AND queue_pending > 0", ['l' => $locationId]);
        $checks[] = ['key' => 'tills_synced', 'label' => 'Every till has uploaded its offline sales', 'status' => $queued ? 'fail' : 'pass',
            'detail' => $queued ? implode(', ', array_map(static fn ($d) => $d['name'] . ' (' . $d['queue_pending'] . ' waiting)', $queued)) : null];
        foreach (['stock_ledger' => 'Stock ledger matches balances', 'sale_integrity' => 'Sales are internally consistent', 'shift_cash' => 'Cash counts reconciled'] as $type => $label) {
            $n = (int) $t->value("SELECT COUNT(*) FROM reconciliation_exceptions WHERE shop_id = :shop_id AND type = :t AND status IN ('open','investigating')
                                  AND (location_id = :l OR location_id IS NULL)", ['t' => $type, 'l' => $locationId]);
            $checks[] = ['key' => $type, 'label' => $label, 'status' => $n > 0 ? 'warn' : 'pass', 'detail' => $n > 0 ? "$n open exception(s) — acknowledge to close" : null];
        }
        $signoff = (int) $t->value('SELECT COUNT(*) FROM shifts WHERE shop_id = :shop_id AND location_id = :l AND signoff_required = 1 AND signed_off_at IS NULL AND DATE(closed_at) = :d',
            ['l' => $locationId, 'd' => $date]);
        $checks[] = ['key' => 'shift_signoff', 'label' => 'Over/short shifts signed off', 'status' => $signoff > 0 ? 'warn' : 'pass',
            'detail' => $signoff > 0 ? "$signoff shift(s) waiting for a manager's sign-off" : null];
        $fig = $t->one("SELECT SUM(sale_type = 'sale') receipts, COALESCE(SUM(CASE WHEN sale_type = 'sale' THEN total ELSE -ABS(total) END), 0) takings
                        FROM sales WHERE shop_id = :shop_id AND location_id = :l AND business_date = :d", ['l' => $locationId, 'd' => $date]);
        $cash = $t->one("SELECT COALESCE(SUM(sp.amount), 0) a FROM sale_payments sp JOIN sales s ON s.id = sp.sale_id WHERE sp.shop_id = :shop_id AND s.location_id = :l AND s.business_date = :d AND sp.method = 'cash'",
            ['l' => $locationId, 'd' => $date]);
        $os = $t->one("SELECT COALESCE(SUM(over_short), 0) os, COUNT(*) n FROM shifts WHERE shop_id = :shop_id AND location_id = :l AND status = 'closed' AND DATE(closed_at) = :d", ['l' => $locationId, 'd' => $date]);
        return [
            'checks' => $checks,
            'blocking' => count(array_filter($checks, static fn ($c) => $c['status'] === 'fail')),
            'warnings' => count(array_filter($checks, static fn ($c) => $c['status'] === 'warn')),
            'figures' => ['receipts' => (int) ($fig['receipts'] ?? 0), 'takings' => Money::toPesewas((string) $fig['takings']), 'cash' => Money::toPesewas((string) $cash['a']),
                'shifts_closed' => (int) $os['n'], 'over_short' => Money::toPesewas((string) $os['os'])],
        ];
    }

    private function input(Request $req): array
    {
        $in = $this->validate($req, ['location_id' => 'required|id', 'business_date' => 'nullable|date', 'notes' => 'nullable|string|max:500', 'acknowledge' => 'nullable|boolean']);
        $in['business_date'] ??= Clock::today();
        if ($in['business_date'] > Clock::today()) {
            throw ValidationException::field('business_date', 'You cannot close a day in the future.');
        }
        $this->ctx($req)->requireLocation($in['location_id']);
        $this->tenant($req)->findOrFail('locations', $in['location_id'], 'Location');
        return $in;
    }

    private function present(TenantRepository $t, array $d): array
    {
        return ['id' => (int) $d['id'], 'location_id' => (int) $d['location_id'], 'location' => PurchasingService::locationName($t, (int) $d['location_id']),
            'business_date' => $d['business_date'], 'status' => $d['status'], 'checks' => Json::tryDecode($d['checks'], null),
            'closed_by' => PurchasingService::userName($t, $d['closed_by'] !== null ? (int) $d['closed_by'] : null), 'closed_at' => Clock::iso($d['closed_at']), 'notes' => $d['notes']];
    }

    public function index(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $pg = Paginator::fromRequest($req, ['business_date' => 'd.business_date'], '-business_date');
        [$frag, $params] = $ctx->locationFilter('d.location_id');
        $where = "FROM day_closures d WHERE d.shop_id = :shop_id AND $frag";
        if ($lid = $req->queryInt('location_id')) {
            $where .= ' AND d.location_id = :lid';
            $params['lid'] = $lid;
        }
        [$rows, $total] = $pg->run($t, 'd.*', $where, $params);
        // Days with sales that were never closed (last 14 days), so managers see what is outstanding.
        [$f2, $p2] = $ctx->locationFilter('s.location_id', 'u');
        $unclosed = array_map(static fn (array $r): array => ['location_id' => (int) $r['location_id'], 'location' => $r['name'], 'business_date' => $r['business_date']],
            $t->all("SELECT DISTINCT s.location_id, l.name, s.business_date FROM sales s JOIN locations l ON l.id = s.location_id
                     WHERE s.shop_id = :shop_id AND $f2 AND s.business_date >= :d AND s.business_date < :today
                     AND NOT EXISTS (SELECT 1 FROM day_closures c WHERE c.shop_id = s.shop_id AND c.location_id = s.location_id AND c.business_date = s.business_date AND c.status = 'closed')
                     ORDER BY s.business_date DESC, l.name LIMIT 100", $p2 + ['d' => date('Y-m-d', strtotime(Clock::today() . ' -14 days')), 'today' => Clock::today()]));
        return $pg->response(array_map(fn (array $d): array => $this->present($t, $d), $rows), $total, ['unclosed' => $unclosed]);
    }

    public function check(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $in = $this->input($req);
        $t = $this->tenant($req);
        $existing = $t->one('SELECT * FROM day_closures WHERE shop_id = :shop_id AND location_id = :l AND business_date = :d', ['l' => $in['location_id'], 'd' => $in['business_date']]);
        return $this->ok($this->evaluate($ctx, $t, $in['location_id'], $in['business_date']) + ['location_id' => $in['location_id'], 'business_date' => $in['business_date'],
            'status' => $existing['status'] ?? 'open']);
    }

    public function close(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $in = $this->input($req);
        $t = $this->tenant($req);
        PeriodLockMiddleware::assertOpen($ctx->shopId, $in['business_date']);
        $ev = $this->evaluate($ctx, $t, $in['location_id'], $in['business_date']);
        if ($ev['blocking'] > 0) {
            throw new UnprocessableException('The day cannot be closed yet — fix the failed checks first.', 'DAY_CLOSE_BLOCKED', $ev);
        }
        if ($ev['warnings'] > 0 && !($in['acknowledge'] ?? false)) {
            throw new UnprocessableException('Some checks need your acknowledgement before closing.', 'ACKNOWLEDGE_REQUIRED', $ev);
        }
        $id = DB::transaction(function () use ($ctx, $t, $in, $ev): int {
            $row = $t->one('SELECT * FROM day_closures WHERE shop_id = :shop_id AND location_id = :l AND business_date = :d FOR UPDATE', ['l' => $in['location_id'], 'd' => $in['business_date']]);
            $data = ['checks' => Json::encode(['items' => $ev['checks'], 'figures' => $ev['figures'], 'acknowledged' => $ev['warnings'] > 0]), 'closed_by' => $ctx->userIdOrFail(),
                'closed_at' => Clock::now(), 'notes' => $in['notes']];
            if ($row === null) {
                $id = $t->insert('day_closures', ['location_id' => $in['location_id'], 'business_date' => $in['business_date'], 'status' => 'closed'] + $data);
            } else {
                if ($row['status'] === 'closed') {
                    throw new ConflictException('This day is already closed.', 'ALREADY_CLOSED');
                }
                StateMachine::transition($t, 'day_closures', (int) $row['id'], (string) $row['status'], 'closed', $data);
                $id = (int) $row['id'];
            }
            AuditService::log($ctx, 'day.closed', 'day_closure', $id, null, ['location_id' => $in['location_id'], 'business_date' => $in['business_date'],
                'warnings_acknowledged' => $ev['warnings'], 'takings' => Money::format($ev['figures']['takings'])], $in['notes']);
            return $id;
        });
        return $this->created($req, $this->present($t, $t->findOrFail('day_closures', $id)) + ['figures' => $ev['figures']], 'day_closure', $id, 'Day closed');
    }

    public function reopen(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $d = $t->findOrFail('day_closures', $req->paramInt('id'), 'Day closure');
        $ctx->requireLocation((int) $d['location_id']);
        $in = $this->validate($req, ['reason' => 'required|string|min:5|max:255']);
        PeriodLockMiddleware::assertOpen($ctx->shopId, (string) $d['business_date']);
        DB::transaction(function () use ($ctx, $t, $d, $in): void {
            StateMachine::transition($t, 'day_closures', (int) $d['id'], 'closed', 'reopened',
                ['notes' => mb_substr(trim(($d['notes'] ? $d['notes'] . ' · ' : '') . 'Reopened: ' . $in['reason']), 0, 500)]);
            AuditService::log($ctx, 'day.reopened', 'day_closure', (int) $d['id'], ['status' => 'closed'], ['status' => 'reopened'], $in['reason']);
        });
        return $this->ok($this->present($t, $t->findOrFail('day_closures', (int) $d['id'])), 'Day reopened');
    }
}
