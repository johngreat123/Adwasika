<?php
/**
 * Cashier shifts: open with a float, cash movements (payout / drop / cash in / no-sale),
 * X-report (mid-shift), blind close (counted cash entered before expected is shown),
 * Z-report snapshot, and manager sign-off when over/short exceeds the threshold.
 */

declare(strict_types=1);

final class ShiftController extends Controller
{
    /** Cash figures for a shift (pesewas). */
    public static function figures(TenantRepository $t, array $s): array
    {
        $id = (int) $s['id'];
        $cashSales = Money::toPesewas((string) $t->value("SELECT COALESCE(SUM(sp.amount), 0) FROM sale_payments sp JOIN sales x ON x.id = sp.sale_id
             WHERE sp.shop_id = :shop_id AND x.shift_id = :s AND sp.method = 'cash' AND x.sale_type = 'sale'", ['s' => $id]));
        $cashRefunds = -Money::toPesewas((string) $t->value("SELECT COALESCE(SUM(sp.amount), 0) FROM sale_payments sp JOIN sales x ON x.id = sp.sale_id
             WHERE sp.shop_id = :shop_id AND x.shift_id = :s AND sp.method = 'cash' AND x.sale_type <> 'sale'", ['s' => $id]));
        $debtCash = Money::toPesewas((string) $t->value("SELECT COALESCE(SUM(amount), 0) FROM debt_payments WHERE shop_id = :shop_id AND shift_id = :s AND method = 'cash'", ['s' => $id]));
        $mov = [];
        foreach ($t->all('SELECT type, SUM(amount) a, COUNT(*) n FROM shift_cash_movements WHERE shop_id = :shop_id AND shift_id = :s GROUP BY type', ['s' => $id]) as $m) {
            $mov[$m['type']] = ['amount' => Money::toPesewas((string) $m['a']), 'count' => (int) $m['n']];
        }
        $cashIn = $debtCash + ($mov['cash_in']['amount'] ?? 0);
        $payouts = $mov['payout']['amount'] ?? 0;
        $drops = $mov['drop']['amount'] ?? 0;
        $float = Money::toPesewas((string) $s['opening_float']);
        $expected = $float + $cashSales - $cashRefunds + $cashIn - $payouts - $drops;
        $byMethod = [];
        foreach ($t->all('SELECT sp.method, SUM(sp.amount) a FROM sale_payments sp JOIN sales x ON x.id = sp.sale_id
                           WHERE sp.shop_id = :shop_id AND x.shift_id = :s GROUP BY sp.method', ['s' => $id]) as $m) {
            $byMethod[$m['method']] = Money::toPesewas((string) $m['a']);
        }
        $counts = $t->one("SELECT SUM(sale_type = 'sale') sales, SUM(sale_type = 'refund') refunds, SUM(sale_type = 'void') voids,
                                  COALESCE(SUM(total), 0) takings, COALESCE(SUM(discount_total), 0) discounts, COALESCE(SUM(tax_total), 0) tax
                             FROM sales WHERE shop_id = :shop_id AND shift_id = :s", ['s' => $id]);
        return [
            'opening_float' => $float, 'cash_sales' => $cashSales, 'cash_refunds' => $cashRefunds, 'cash_in' => $cashIn,
            'debt_collected_cash' => $debtCash, 'cash_payouts' => $payouts, 'cash_drops' => $drops, 'expected_cash' => $expected,
            'no_sale_count' => $mov['no_sale']['count'] ?? 0, 'by_method' => $byMethod,
            'sales_count' => (int) $counts['sales'], 'refund_count' => (int) $counts['refunds'], 'void_count' => (int) $counts['voids'],
            'takings' => Money::toPesewas((string) $counts['takings']), 'discounts' => Money::toPesewas((string) $counts['discounts']),
            'tax' => Money::toPesewas((string) $counts['tax']),
        ];
    }

    public static function present(TenantRepository $t, array $s, bool $full = false, bool $showExpected = true): array
    {
        $name = static fn (?int $id): ?string => $id ? $t->value('SELECT name FROM users WHERE shop_id = :shop_id AND id = :id', ['id' => $id]) : null;
        $out = [
            'id' => (int) $s['id'], 'status' => $s['status'], 'location_id' => (int) $s['location_id'],
            'location' => $t->value('SELECT name FROM locations WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $s['location_id']]),
            'user' => ['id' => (int) $s['user_id'], 'name' => $name((int) $s['user_id'])], 'device_id' => $s['device_id'] !== null ? (int) $s['device_id'] : null,
            'opened_at' => Clock::iso($s['opened_at']), 'closed_at' => Clock::iso($s['closed_at']),
            'opening_float' => Money::toPesewas((string) $s['opening_float']),
            'counted_cash' => $s['counted_cash'] !== null ? Money::toPesewas((string) $s['counted_cash']) : null,
            'expected_cash' => $s['expected_cash'] !== null && $showExpected ? Money::toPesewas((string) $s['expected_cash']) : null,
            'over_short' => $s['over_short'] !== null && $showExpected ? Money::toPesewas((string) $s['over_short']) : null,
            'signoff_required' => (bool) (int) $s['signoff_required'],
            'signed_off_by' => $s['signed_off_by'] !== null ? ['id' => (int) $s['signed_off_by'], 'name' => $name((int) $s['signed_off_by'])] : null,
            'signed_off_at' => Clock::iso($s['signed_off_at']), 'notes' => $s['notes'], 'row_version' => (int) $s['row_version'],
            'schedule' => ShiftSchedule::state($t->shopId, $s),
        ];
        if ($full) {
            $out['figures'] = $s['status'] === 'closed' && $s['z_report'] !== null ? Json::decode((string) $s['z_report']) : self::figures($t, $s);
            if (!$showExpected) {
                unset($out['figures']['expected_cash']);
            }
            $out['movements'] = array_map(static fn (array $m): array => ['id' => (int) $m['id'], 'type' => $m['type'], 'amount' => Money::toPesewas((string) $m['amount']),
                'reason' => $m['reason'], 'user' => $name((int) $m['user_id']), 'approved_by' => $name($m['approved_by'] !== null ? (int) $m['approved_by'] : null),
                'created_at' => Clock::iso($m['created_at'])],
                $t->all('SELECT * FROM shift_cash_movements WHERE shop_id = :shop_id AND shift_id = :s ORDER BY id', ['s' => (int) $s['id']]));
        }
        return $out;
    }

    private function load(Request $req): array
    {
        $ctx = $this->ctx($req);
        $s = $this->tenant($req)->findOrFail('shifts', $req->paramInt('id'), 'Shift');
        $ctx->requireLocation((int) $s['location_id']);
        if ((int) $s['user_id'] !== $ctx->userId && !$ctx->can('shift.view_all') && !$ctx->can('shift.signoff')) {
            throw new ForbiddenException('This is someone else\'s shift.');
        }
        return $s;
    }

    public function index(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $pg = Paginator::fromRequest($req, ['opened_at' => 's.id'], '-opened_at');
        [$frag, $params] = $ctx->locationFilter('s.location_id');
        $where = "FROM shifts s WHERE s.shop_id = :shop_id AND $frag";
        if (!$ctx->can('shift.view_all')) {
            $where .= ' AND s.user_id = :me';
            $params['me'] = $ctx->userIdOrFail();
        }
        if ($lid = $req->queryInt('location_id')) {
            $where .= ' AND s.location_id = :lid';
            $params['lid'] = $lid;
        }
        if (($st = $req->query('status')) && in_array($st, ['open', 'closed'], true)) {
            $where .= ' AND s.status = :st';
            $params['st'] = $st;
        }
        if ($req->query('needs_signoff') === '1') {
            $where .= ' AND s.signoff_required = 1 AND s.signed_off_at IS NULL';
        }
        [$rows, $total] = $pg->run($t, 's.*', $where, $params);
        return $pg->response(array_map(static fn (array $s): array => self::present($t, $s), $rows), $total);
    }

    public function current(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $lid = $req->queryInt('location_id') ?? $ctx->pinnedLocationId ?? $ctx->deviceLocationId;
        $s = null;
        if ($lid !== null) {
            $s = SaleService::openShift($ctx, $t, $lid);
        } else {
            $s = $t->one("SELECT * FROM shifts WHERE shop_id = :shop_id AND user_id = :u AND status = 'open' ORDER BY id DESC LIMIT 1", ['u' => $ctx->userIdOrFail()]);
        }
        return $this->ok($s !== null ? self::present($t, $s, true, $ctx->can('shift.view_all')) : null);
    }

    public function show(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $s = $this->load($req);
        return $this->ok(self::present($this->tenant($req), $s, true, $s['status'] === 'closed' || $ctx->can('shift.view_all')));
    }

    public function open(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $in = $this->validate($req, ['location_id' => 'required|id', 'opening_float' => 'required|money', 'client_uuid' => 'required|uuid', 'notes' => 'nullable|string|max:500',
            'shift_template' => 'nullable|string|max:32']);
        $loc = $t->findOrFail('locations', $in['location_id'], 'Location');
        if ($loc['type'] !== 'branch') {
            throw new UnprocessableException('Shifts are opened at a branch.', 'NOT_A_BRANCH');
        }
        $id = DB::transaction(function () use ($ctx, $t, $in): int {
            if (($e = $t->value('SELECT id FROM shifts WHERE shop_id = :shop_id AND client_uuid = :u', ['u' => $in['client_uuid']])) !== null) {
                return (int) $e;
            }
            $sched = ShiftSchedule::forOpening($ctx, $in['shift_template'] ?? null);
            $open = $t->one("SELECT id, location_id FROM shifts WHERE shop_id = :shop_id AND user_id = :u AND status = 'open' LIMIT 1", ['u' => $ctx->userIdOrFail()]);
            if ($open !== null) {
                throw new ConflictException('You already have an open shift. Close it first.', 'SHIFT_ALREADY_OPEN', ['shift_id' => (int) $open['id']]);
            }
            try {
                $id = $t->insert('shifts', ['location_id' => $in['location_id'], 'device_id' => $ctx->deviceId, 'user_id' => $ctx->userIdOrFail(),
                    'client_uuid' => $in['client_uuid'], 'status' => 'open', 'open_marker' => 1, 'opening_float' => $in['opening_float'], 'notes' => $in['notes']] + $sched);
            } catch (PDOException $e) {
                if (DB::isDuplicateKey($e, 'uq_shifts_open_device')) {
                    throw new ConflictException('This till already has an open shift.', 'SHIFT_ALREADY_OPEN');
                }
                throw $e;
            }
            AuditService::log($ctx, 'shift.opened', 'shift', $id, null, ['location_id' => $in['location_id'], 'opening_float' => $in['opening_float'],
                'shift' => $sched['shift_name'], 'scheduled_start' => $sched['scheduled_start'], 'scheduled_end' => $sched['scheduled_end']]);
            return $id;
        });
        return $this->created($req, self::present($t, $t->findOrFail('shifts', $id), true, false), 'shift', $id, 'Shift opened');
    }

    public function cashMovement(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $s = $this->load($req);
        $in = $this->validate($req, ['type' => 'required|string|in:payout,drop,cash_in,no_sale', 'amount' => 'nullable|money',
            'reason' => 'required|string|min:3|max:255', 'client_uuid' => 'required|uuid']);
        if ($s['status'] !== 'open') {
            throw new ConflictException('This shift is closed.', 'SHIFT_CLOSED');
        }
        if ((int) $s['user_id'] !== $ctx->userId) {
            throw new ForbiddenException('Only the cashier on this shift can move its cash.');
        }
        $amount = $in['type'] === 'no_sale' ? '0.00' : ($in['amount'] ?? '0.00');
        if ($in['type'] !== 'no_sale' && Money::toPesewas($amount) <= 0) {
            throw ValidationException::field('amount', 'Enter the amount.');
        }
        $id = DB::transaction(function () use ($ctx, $t, $s, $in, $amount, $req): int {
            if (($e = $t->value('SELECT id FROM shift_cash_movements WHERE shop_id = :shop_id AND client_uuid = :u', ['u' => $in['client_uuid']])) !== null) {
                return (int) $e;
            }
            $approver = null;
            $needs = match ($in['type']) { 'payout' => 'shift.payout', 'no_sale' => 'pos.no_sale', default => null };
            $perm = match ($in['type']) { 'payout', 'no_sale' => 'pos.no_sale', default => null };
            if ($needs !== null && !$ctx->can((string) $perm)) {
                $o = OverrideService::consume($ctx, $req->attributes['override_token'] ?? null, $needs, ['shift_id' => (int) $s['id'], 'amount' => $amount]);
                $approver = $o['approver_user_id'];
            }
            if ($in['type'] !== 'cash_in' && $in['type'] !== 'no_sale') {
                $fig = self::figures($t, $s);
                if (Money::toPesewas($amount) > $fig['expected_cash']) {
                    throw ValidationException::field('amount', 'There is only ₵' . Money::format($fig['expected_cash']) . ' expected in the drawer.');
                }
            }
            $id = $t->insert('shift_cash_movements', ['shift_id' => (int) $s['id'], 'type' => $in['type'], 'amount' => $amount, 'reason' => $in['reason'],
                'user_id' => $ctx->userIdOrFail(), 'approved_by' => $approver, 'client_uuid' => $in['client_uuid']]);
            AuditService::log($ctx, 'shift.cash_' . $in['type'], 'shift', (int) $s['id'], null, ['amount' => $amount, 'approved_by' => $approver], $in['reason']);
            if ($in['type'] === 'no_sale') {
                $n = (int) $t->value("SELECT COUNT(*) FROM shift_cash_movements WHERE shop_id = :shop_id AND shift_id = :s AND type = 'no_sale'", ['s' => (int) $s['id']]);
                if ($n >= 3) {
                    $t->insert('fraud_alerts', ['rule_key' => 'no_sale_open', 'severity' => 'warning', 'user_id' => $ctx->userId, 'location_id' => (int) $s['location_id'],
                        'device_id' => $ctx->deviceId, 'entity_type' => 'shift', 'entity_id' => (int) $s['id'], 'dedupe_key' => 'nosale:' . $s['id'],
                        'details' => Json::encode(['count' => $n])], true);
                }
            }
            return $id;
        });
        $this->resource($req, 'shift_cash_movement', $id);
        return $this->ok(self::present($t, $t->findOrFail('shifts', (int) $s['id']), true, $ctx->can('shift.view_all')), 'Recorded');
    }

    public function xReport(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $s = $this->load($req);
        $out = self::present($this->tenant($req), $s, true, $ctx->can('shift.view_all') || $s['status'] === 'closed');
        $out['report'] = 'X';
        $out['generated_at'] = Clock::iso(Clock::now());
        return $this->ok($out);
    }

    public function close(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $s = $this->load($req);
        $in = $this->validate($req, ['counted_cash' => 'required|money', 'counted_breakdown' => 'nullable|array', 'notes' => 'nullable|string|max:500']);
        if ($s['status'] !== 'open') {
            throw new ConflictException('This shift is already closed.', 'SHIFT_CLOSED');
        }
        if ((int) $s['user_id'] !== $ctx->userId && !$ctx->can('shift.view_all')) {
            throw new ForbiddenException('Only the cashier or a manager can close this shift.');
        }
        DB::transaction(function () use ($ctx, $t, $s, $in): void {
            $fig = self::figures($t, $s);
            $counted = Money::toPesewas($in['counted_cash']);
            $over = $counted - $fig['expected_cash'];
            $threshold = Money::toPesewas((string) Settings::get($ctx->shopId(), 'shift_over_short_threshold', '20.00'));
            $needsSignoff = abs($over) > $threshold;
            $z = $fig + ['counted_cash' => $counted, 'over_short' => $over, 'closed_at' => Clock::now()];
            $n = $t->exec("UPDATE shifts SET status = 'closed', open_marker = NULL, closed_at = :now, closed_by = :u, counted_cash = :c, counted_breakdown = :cb,
                               expected_cash = :e, over_short = :o, cash_sales = :cs, cash_refunds = :cr, cash_in = :ci, cash_payouts = :cp, cash_drops = :cd,
                               signoff_required = :sr, z_report = :z, notes = COALESCE(:notes, notes), row_version = row_version + 1
                           WHERE shop_id = :shop_id AND id = :id AND status = 'open'", [
                'now' => Clock::now(), 'u' => $ctx->userIdOrFail(), 'c' => $in['counted_cash'],
                'cb' => $in['counted_breakdown'] !== null ? Json::encode($in['counted_breakdown']) : null,
                'e' => Money::format($fig['expected_cash']), 'o' => Money::format($over), 'cs' => Money::format($fig['cash_sales']),
                'cr' => Money::format($fig['cash_refunds']), 'ci' => Money::format($fig['cash_in']), 'cp' => Money::format($fig['cash_payouts']),
                'cd' => Money::format($fig['cash_drops']), 'sr' => $needsSignoff ? 1 : 0, 'z' => Json::encode($z), 'notes' => $in['notes'], 'id' => (int) $s['id'],
            ]);
            if ($n !== 1) {
                throw new ConflictException('This shift was closed by someone else.', 'SHIFT_CLOSED');
            }
            AuditService::log($ctx, 'shift.closed', 'shift', (int) $s['id'], ['status' => 'open'],
                ['status' => 'closed', 'expected' => Money::format($fig['expected_cash']), 'counted' => $in['counted_cash'], 'over_short' => Money::format($over)]);
            if ($needsSignoff) {
                $user = (string) $t->value('SELECT name FROM users WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $s['user_id']]);
                NotificationService::toPermission($ctx->shopId(), 'shift.signoff', (int) $s['location_id'], 'shift.signoff',
                    'Shift needs sign-off: ' . $user, ($over < 0 ? 'Short ' : 'Over ') . '₵' . Money::format(abs($over)), 'shift', (int) $s['id'],
                    '/shifts?id=' . $s['id'], 'shift_signoff:' . $s['id'], [$ctx->userIdOrFail()]);
                $t->insert('fraud_alerts', ['rule_key' => 'cash_over_short', 'severity' => abs($over) > $threshold * 5 ? 'critical' : 'warning',
                    'user_id' => (int) $s['user_id'], 'location_id' => (int) $s['location_id'], 'entity_type' => 'shift', 'entity_id' => (int) $s['id'],
                    'dedupe_key' => 'overshort:' . $s['id'], 'details' => Json::encode(['over_short' => Money::format($over)])], true);
            }
        });
        $out = self::present($t, $t->findOrFail('shifts', (int) $s['id']), true, true);
        $out['report'] = 'Z';
        return $this->ok($out, 'Shift closed');
    }

    public function signoff(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $s = $this->load($req);
        $in = $this->validate($req, ['note' => 'required|string|min:3|max:500']);
        if ($s['status'] !== 'closed') {
            throw new ConflictException('Close the shift before signing it off.', 'SHIFT_OPEN');
        }
        if ($s['signed_off_at'] !== null) {
            throw new ConflictException('This shift is already signed off.', 'ALREADY_SIGNED_OFF');
        }
        if ((int) $s['user_id'] === $ctx->userId) {
            throw new ForbiddenException('Someone else must sign off your shift.', 'MAKER_CHECKER');
        }
        DB::transaction(function () use ($ctx, $t, $s, $in): void {
            $t->exec('UPDATE shifts SET signed_off_by = :u, signed_off_at = :now, notes = CONCAT(COALESCE(notes, \'\'), :n), row_version = row_version + 1
                       WHERE shop_id = :shop_id AND id = :id AND signed_off_at IS NULL',
                ['u' => $ctx->userIdOrFail(), 'now' => Clock::now(), 'n' => ' [Sign-off] ' . $in['note'], 'id' => (int) $s['id']]);
            AuditService::log($ctx, 'shift.signed_off', 'shift', (int) $s['id'], null, ['over_short' => $s['over_short']], $in['note']);
        });
        return $this->ok(self::present($t, $t->findOrFail('shifts', (int) $s['id']), true, true), 'Shift signed off');
    }

    /**
     * Extend a running shift. A manager (shift.view_all) extends directly; a cashier needs a
     * manager to approve on the till (override "shift.extend"). The countdown restarts from the
     * later of the old end and now.
     */
    public function extend(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $s = $this->load($req);
        $in = $this->validate($req, ['minutes' => 'required|integer|in:15,30,45,60,90,120,180,240', 'reason' => 'nullable|string|max:255']);
        if ($s['status'] !== 'open') {
            throw new ConflictException('This shift is closed.', 'SHIFT_CLOSED');
        }
        if (empty($s['scheduled_end'])) {
            throw new UnprocessableException('This shift has no fixed time to extend.', 'NO_SHIFT_TIME');
        }
        $minutes = (int) $in['minutes'];
        DB::transaction(function () use ($ctx, $t, $s, $in, $minutes, $req): void {
            $approver = null;
            if (!$ctx->can('shift.view_all')) {
                $o = OverrideService::consume($ctx, $req->attributes['override_token'] ?? null, 'shift.extend', ['shift_id' => (int) $s['id'], 'minutes' => $minutes]);
                $approver = $o['approver_user_id'];
            }
            $from = max((int) Clock::toTs((string) $s['scheduled_end']), Clock::ts());
            $newEnd = gmdate('Y-m-d H:i:s', $from + $minutes * 60);
            $n = $t->exec("UPDATE shifts SET scheduled_end = :e, extended_minutes = extended_minutes + :m, time_up_at = NULL, row_version = row_version + 1
                            WHERE shop_id = :shop_id AND id = :id AND status = 'open'", ['e' => $newEnd, 'm' => $minutes, 'id' => (int) $s['id']]);
            if ($n !== 1) {
                throw new ConflictException('This shift was closed by someone else.', 'SHIFT_CLOSED');
            }
            AuditService::log($ctx, 'shift.extended', 'shift', (int) $s['id'], ['scheduled_end' => $s['scheduled_end']],
                ['scheduled_end' => $newEnd, 'minutes' => $minutes, 'approved_by' => $approver ?? $ctx->userId], $in['reason'] ?? null);
        });
        return $this->ok(self::present($t, $t->findOrFail('shifts', (int) $s['id']), true, $ctx->can('shift.view_all')), "Shift extended by $minutes minutes");
    }

    /**
     * The till reports that the countdown reached zero and the cashier was signed out.
     * Recorded once; managers are told the shift is still open and the drawer must be counted.
     */
    public function timeUp(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $s = $this->load($req);
        if ($s['status'] !== 'open' || empty($s['scheduled_end'])) {
            return $this->ok(self::present($t, $s), 'Nothing to record');
        }
        if (Clock::ts() + 120 < (int) Clock::toTs((string) $s['scheduled_end'])) {
            throw new ConflictException('This shift still has time left.', 'SHIFT_NOT_OVER');
        }
        if ($s['time_up_at'] === null) {
            DB::transaction(function () use ($ctx, $t, $s): void {
                $n = $t->exec('UPDATE shifts SET time_up_at = :now WHERE shop_id = :shop_id AND id = :id AND time_up_at IS NULL', ['now' => Clock::now(), 'id' => (int) $s['id']]);
                if ($n !== 1) {
                    return;
                }
                AuditService::log($ctx, 'shift.time_up', 'shift', (int) $s['id'], null, ['scheduled_end' => $s['scheduled_end'], 'signed_out' => true]);
                $user = (string) $t->value('SELECT name FROM users WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $s['user_id']]);
                NotificationService::toPermission($ctx->shopId(), 'shift.view_all', (int) $s['location_id'], 'shift.time_up',
                    'Shift time over: ' . $user,
                    ($s['shift_name'] ? $s['shift_name'] . ' shift ended. ' : 'Shift ended. ') . 'The cashier was signed out; count the drawer and close the shift.',
                    'shift', (int) $s['id'], '/shifts?id=' . $s['id'], 'shift_time_up:' . $s['id'], [$ctx->userIdOrFail()]);
            });
        }
        return $this->ok(self::present($t, $t->findOrFail('shifts', (int) $s['id'])), 'Recorded');
    }
}
