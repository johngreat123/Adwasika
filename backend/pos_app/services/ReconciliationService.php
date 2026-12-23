<?php
/**
 * The 13 reconciliations of Section 11E. Each one DETECTS and REPORTS; none silently fixes business data.
 * The only auto-fix is #10 (daily summaries are derived data and are rebuilt, with a log entry).
 *
 *   run($shopId, $type, 'cron'|'user', $userId) → writes reconciliation_runs + reconciliation_exceptions.
 *
 * Exceptions are de-duplicated by a fingerprint (one OPEN exception per issue; the unique key is
 * (fingerprint, open_marker) and open_marker becomes NULL once resolved/ignored). After a full run of a type,
 * open exceptions of that type that were not seen again are marked resolved "no longer detected" — that only
 * closes the alert, it never changes the underlying records.
 */

declare(strict_types=1);

final class ReconciliationService
{
    /** type => [#, label, schedule, shop-level?] */
    public const TYPES = [
        'stock_ledger'          => [1, 'Stock ledger vs balance', 'nightly'],
        'sale_integrity'        => [2, 'Sale internal integrity', 'nightly'],
        'shift_cash'            => [3, 'Cash / shift reconciliation', 'nightly'],
        'settlement'            => [4, 'MoMo / card settlement', 'daily'],
        'subscription_payments' => [5, 'Subscription payments', '15min'],
        'transfers_in_transit'  => [6, 'Transfers in transit', 'hourly'],
        'debt_ledger'           => [7, 'Customer debt ledger', 'nightly'],
        'offline_sync'          => [8, 'Offline device sync', 'daily'],
        'price_drift'           => [9, 'Price drift on offline sales', 'daily'],
        'daily_summaries'       => [10, 'Daily summaries vs raw sales', 'nightly'],
        'purchase_match'        => [11, 'Purchase 3-way match', 'daily'],
        'outbox_sms'            => [12, 'Outbox / SMS delivery', 'hourly'],
        'audit_chain'           => [13, 'Audit-log hash chain', 'nightly'],
    ];

    private int $runId = 0;
    private int $checked = 0;
    private int $found = 0;
    private array $seen = [];

    private function __construct(private ?int $shopId, private string $type)
    {
    }

    /** @return array{run_id:int, status:string, checked:int, exceptions:int} */
    public static function run(?int $shopId, string $type, string $trigger = 'cron', ?int $userId = null, array $scope = []): array
    {
        if (!isset(self::TYPES[$type])) {
            throw new InvalidArgumentException('Unknown reconciliation ' . $type);
        }
        $r = new self($shopId, $type);
        $r->runId = DB::insert('reconciliation_runs', ['shop_id' => $shopId, 'type' => $type, 'scope' => $scope ? Json::encode($scope) : null,
            'status' => 'running', 'triggered_by' => $trigger, 'triggered_user_id' => $userId]);
        try {
            $r->{$type}($scope);
            $r->closeCleared();
            $status = $r->found > 0 ? 'exceptions' : 'passed';
            DB::exec('UPDATE reconciliation_runs SET status = :s, finished_at = :f, checked_count = :c, exception_count = :e WHERE id = :id',
                ['s' => $status, 'f' => Clock::now(), 'c' => $r->checked, 'e' => $r->found, 'id' => $r->runId]);
        } catch (Throwable $e) {
            $status = 'failed';
            DB::exec("UPDATE reconciliation_runs SET status = 'failed', finished_at = :f, checked_count = :c, exception_count = :e, error = :err WHERE id = :id",
                ['f' => Clock::now(), 'c' => $r->checked, 'e' => $r->found, 'err' => mb_substr($e->getMessage(), 0, 1000), 'id' => $r->runId]);
            Logger::exception($e, ['where' => 'reconciliation', 'type' => $type, 'shop_id' => $shopId]);
        }
        return ['run_id' => $r->runId, 'status' => $status, 'checked' => $r->checked, 'exceptions' => $r->found];
    }

    /** Run every shop-level reconciliation whose schedule matches. */
    public static function runSchedule(string $schedule): array
    {
        $out = [];
        $shops = array_map('intval', DB::column("SELECT id FROM shops WHERE status IN ('active','suspended') ORDER BY id"));
        foreach (self::TYPES as $type => [, , $sched]) {
            if ($sched !== $schedule) {
                continue;
            }
            if ($type === 'subscription_payments') {
                $out[$type] = self::run(null, $type);
                continue;
            }
            if ($type === 'audit_chain') {
                $out[$type . ':platform'] = self::run(null, $type);
            }
            foreach ($shops as $sid) {
                $out[$type . ':' . $sid] = self::run($sid, $type);
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ plumbing

    private function flag(string $severity, string $entityType, ?int $entityId, ?int $locationId, ?string $expected, ?string $actual, ?string $difference,
                          array $details = [], string $extraKey = '', ?int $shopId = null): void
    {
        $shopId ??= $this->shopId;
        $fp = hash('sha256', ($shopId ?? 'p') . '|' . $this->type . '|' . $entityType . '|' . ($entityId ?? '') . '|' . ($locationId ?? '') . '|' . $extraKey);
        $this->seen[] = $fp;
        $this->found++;
        DB::exec('INSERT INTO reconciliation_exceptions (run_id, shop_id, type, severity, entity_type, entity_id, location_id, expected, actual, difference, details, fingerprint, open_marker, status)
                  VALUES (:run, :shop, :type, :sev, :et, :eid, :loc, :exp, :act, :diff, :det, :fp, 1, \'open\')
                  ON DUPLICATE KEY UPDATE run_id = VALUES(run_id), severity = VALUES(severity), expected = VALUES(expected), actual = VALUES(actual),
                      difference = VALUES(difference), details = VALUES(details), last_seen_at = CURRENT_TIMESTAMP',
            ['run' => $this->runId, 'shop' => $shopId, 'type' => $this->type, 'sev' => $severity, 'et' => $entityType, 'eid' => $entityId, 'loc' => $locationId,
             'exp' => $expected, 'act' => $actual, 'diff' => $difference, 'det' => $details ? Json::encode($details) : null, 'fp' => $fp]);
        if ($severity === 'critical' && $shopId !== null) {
            NotificationService::toPermission($shopId, 'recon.view', null, 'recon.critical', 'Critical reconciliation exception: ' . self::TYPES[$this->type][1],
                ($expected !== null ? "Expected $expected, found $actual." : '') . ' Open Controls → Reconciliation.', 'reconciliation_exception', null, '/controls?tab=exceptions',
                'recon_crit:' . substr($fp, 0, 32));
        }
    }

    private function closeCleared(): void
    {
        $params = ['type' => $this->type, 'run' => $this->runId, 'n' => Clock::now(), 'note' => 'No longer detected (run #' . $this->runId . ')'];
        $sql = "UPDATE reconciliation_exceptions SET status = 'resolved', open_marker = NULL, resolved_at = :n, resolution_note = :note
                WHERE type = :type AND status IN ('open','investigating') AND run_id <> :run AND ";
        if ($this->shopId === null) {
            $sql .= 'shop_id IS NULL';
        } else {
            $sql .= 'shop_id = :shop';
            $params['shop'] = $this->shopId;
        }
        DB::exec($sql, $params);
    }

    private function m(mixed $v): int
    {
        return Money::toPesewas((string) ($v ?? '0'));
    }

    private function since(array $scope, int $defaultDays): string
    {
        $days = max(1, min(400, (int) ($scope['days'] ?? $defaultDays)));
        return date('Y-m-d', strtotime(Clock::today() . " -$days days"));
    }

    // ------------------------------------------------------------------ 1. stock ledger

    private function stock_ledger(array $scope): void
    {
        $allowNeg = (bool) Settings::get((int) $this->shopId, 'allow_negative_stock', false);
        $this->checked = (int) DB::value('SELECT COUNT(*) FROM product_stock WHERE shop_id = :s', ['s' => $this->shopId]);
        $rows = DB::all('SELECT ps.product_id, ps.location_id, ps.qty, COALESCE(m.total, 0) ledger, p.name
                         FROM product_stock ps JOIN products p ON p.id = ps.product_id
                         LEFT JOIN (SELECT product_id, location_id, SUM(qty_change) total FROM stock_movements WHERE shop_id = :s1 GROUP BY product_id, location_id) m
                                ON m.product_id = ps.product_id AND m.location_id = ps.location_id
                         WHERE ps.shop_id = :s2 AND (ps.qty <> COALESCE(m.total, 0)' . ($allowNeg ? '' : ' OR ps.qty < 0') . ')', ['s1' => $this->shopId, 's2' => $this->shopId]);
        foreach ($rows as $r) {
            $bal = Money::qtyToMilli((string) $r['qty']);
            $led = Money::qtyToMilli((string) $r['ledger']);
            if ($bal !== $led) {
                $this->flag('critical', 'product_stock', (int) $r['product_id'], (int) $r['location_id'], Money::milliToQty($led), Money::milliToQty($bal),
                    Money::milliToQty($bal - $led), ['product' => $r['name'], 'hint' => 'The stock balance differs from the movement ledger. Investigate, then post an approved adjustment.']);
            } else {
                $this->flag('warning', 'product_stock', (int) $r['product_id'], (int) $r['location_id'], '≥ 0', Money::milliToQty($bal), null,
                    ['product' => $r['name'], 'hint' => 'Negative stock while negative stock is not allowed.'], 'negative');
            }
        }
    }

    // ------------------------------------------------------------------ 2. sale integrity

    private function sale_integrity(array $scope): void
    {
        $since = $this->since($scope, 3);
        $sales = DB::all("SELECT s.id, s.sale_no, s.sale_type, s.location_id, s.total, s.net_total, s.tax_total, s.restock,
                                 (SELECT COALESCE(SUM(i.line_total), 0) FROM sale_items i WHERE i.sale_id = s.id) items_total,
                                 (SELECT COUNT(*) FROM sale_items i WHERE i.sale_id = s.id) item_count,
                                 (SELECT COUNT(*) FROM sale_items i WHERE i.sale_id = s.id AND i.unit_cost IS NULL) no_cost,
                                 (SELECT COALESCE(SUM(p.amount), 0) FROM sale_payments p WHERE p.sale_id = s.id) paid,
                                 (SELECT COUNT(DISTINCT m.product_id) FROM stock_movements m WHERE m.shop_id = s.shop_id AND m.reference_id = s.id
                                     AND m.reference_type IN ('sale','sale_void','refund')) moved,
                                 (SELECT COUNT(DISTINCT i.product_id) FROM sale_items i WHERE i.sale_id = s.id) products
                          FROM sales s WHERE s.shop_id = :s AND s.business_date >= :d", ['s' => $this->shopId, 'd' => $since]);
        $this->checked = count($sales);
        foreach ($sales as $s) {
            $total = $this->m($s['total']);
            $problems = [];
            if ($this->m($s['items_total']) !== $total) {
                $problems[] = ['check' => 'items_total', 'expected' => Money::format($total), 'actual' => Money::format($this->m($s['items_total']))];
            }
            if ($this->m($s['paid']) !== $total) {
                $problems[] = ['check' => 'payments_total', 'expected' => Money::format($total), 'actual' => Money::format($this->m($s['paid']))];
            }
            if ($this->m($s['net_total']) + $this->m($s['tax_total']) !== $total) {
                $problems[] = ['check' => 'net_plus_tax', 'expected' => Money::format($total), 'actual' => Money::format($this->m($s['net_total']) + $this->m($s['tax_total']))];
            }
            if ((int) $s['no_cost'] > 0) {
                $problems[] = ['check' => 'cost_snapshot_missing', 'lines' => (int) $s['no_cost']];
            }
            if ((int) $s['item_count'] === 0) {
                $problems[] = ['check' => 'no_items'];
            }
            $needsStock = $s['sale_type'] === 'sale' || (int) $s['restock'] === 1;
            if ($needsStock && (int) $s['moved'] < (int) $s['products']) {
                $problems[] = ['check' => 'stock_movement_missing', 'expected' => (int) $s['products'], 'actual' => (int) $s['moved']];
            }
            if ($problems) {
                $this->flag('critical', 'sale', (int) $s['id'], (int) $s['location_id'], $problems[0]['expected'] ?? null, isset($problems[0]['actual']) ? (string) $problems[0]['actual'] : null,
                    null, ['sale_no' => $s['sale_no'], 'problems' => $problems]);
            }
        }
    }

    // ------------------------------------------------------------------ 3. shift cash

    private function shift_cash(array $scope): void
    {
        $since = $this->since($scope, 7);
        $shifts = DB::all("SELECT sh.*, u.name cashier FROM shifts sh LEFT JOIN users u ON u.id = sh.user_id
                           WHERE sh.shop_id = :s AND sh.status = 'closed' AND sh.closed_at >= :d", ['s' => $this->shopId, 'd' => $since . ' 00:00:00']);
        $this->checked = count($shifts);
        $threshold = Money::toPesewas((string) Settings::get((int) $this->shopId, 'shift_over_short_threshold', '20.00'));
        $shortByCashier = [];
        foreach ($shifts as $sh) {
            $os = $this->m($sh['over_short']);
            if ($os < 0) {
                $shortByCashier[(int) $sh['user_id']][] = (int) $sh['id'];
            }
            if (abs($os) > $threshold && $sh['signed_off_at'] === null) {
                $this->flag('warning', 'shift', (int) $sh['id'], (int) $sh['location_id'], Money::format($this->m($sh['expected_cash'])), Money::format($this->m($sh['counted_cash'])),
                    Money::format($os), ['cashier' => $sh['cashier'], 'hint' => 'Over/short above the threshold and not signed off by a manager.']);
            }
        }
        foreach ($shortByCashier as $uid => $ids) {
            if (count($ids) >= 3) {
                $this->flag('warning', 'user', $uid, null, '< 3 short shifts', (string) count($ids), null,
                    ['shift_ids' => $ids, 'hint' => 'Repeated cash shortages for this cashier in the period.'], 'repeat_short');
            }
        }
        // Shifts left open for more than 24 h.
        foreach (DB::all("SELECT id, location_id, opened_at FROM shifts WHERE shop_id = :s AND status = 'open' AND opened_at < :d", ['s' => $this->shopId, 'd' => Clock::plus(-86400)]) as $o) {
            $this->checked++;
            $this->flag('info', 'shift', (int) $o['id'], (int) $o['location_id'], 'closed within 24 h', 'open since ' . substr((string) $o['opened_at'], 0, 16), null, [], 'stale_open');
        }
    }

    // ------------------------------------------------------------------ 4. MoMo / card settlement

    private function settlement(array $scope): void
    {
        $since = $this->since($scope, 14);
        $statements = DB::all('SELECT * FROM provider_statements WHERE shop_id = :s AND period_to >= :d', ['s' => $this->shopId, 'd' => $since]);
        foreach ($statements as $st) {
            SettlementService::autoMatch((int) $this->shopId, (int) $st['id']);
            foreach (DB::all("SELECT * FROM provider_statement_lines WHERE shop_id = :s AND statement_id = :id AND match_status IN ('unmatched','amount_mismatch','duplicate','missing_in_pos')",
                ['s' => $this->shopId, 'id' => (int) $st['id']]) as $l) {
                $this->checked++;
                $this->flag($l['match_status'] === 'amount_mismatch' ? 'critical' : 'warning', 'provider_statement_line', (int) $l['id'], null, null, Money::format($this->m($l['amount'])), null,
                    ['reference' => $l['txn_reference'], 'status' => $l['match_status'] === 'unmatched' ? 'missing_in_pos' : $l['match_status'], 'provider' => $st['provider']]);
            }
            // POS payments inside the statement window that the provider never reported.
            $methods = in_array($st['provider'], ['card', 'paystack', 'hubtel'], true) ? "('card')" : "('momo')";
            $net = in_array($st['provider'], ['mtn', 'telecel', 'at'], true) ? ' AND sp.momo_network = :net' : '';
            $p = ['s' => $this->shopId, 'f' => $st['period_from'], 't' => $st['period_to'], 'sid' => (int) $st['id']];
            if ($net !== '') {
                $p['net'] = $st['provider'];
            }
            foreach (DB::all("SELECT sp.id, sp.amount, sp.provider_reference, s.location_id, s.sale_no FROM sale_payments sp JOIN sales s ON s.id = sp.sale_id
                              WHERE sp.shop_id = :s AND sp.method IN $methods AND sp.amount > 0 AND s.business_date BETWEEN :f AND :t $net
                              AND NOT EXISTS (SELECT 1 FROM provider_statement_lines l WHERE l.statement_id = :sid AND l.sale_payment_id = sp.id)", $p) as $sp) {
                $this->checked++;
                $this->flag('warning', 'sale_payment', (int) $sp['id'], (int) $sp['location_id'], 'on provider statement', 'missing_at_provider', Money::format($this->m($sp['amount'])),
                    ['sale_no' => $sp['sale_no'], 'reference' => $sp['provider_reference'], 'statement_id' => (int) $st['id']]);
            }
        }
    }

    // ------------------------------------------------------------------ 5. subscription payments (platform)

    private function subscription_payments(array $scope): void
    {
        foreach (DB::all("SELECT id, reference, shop_id FROM payments WHERE status IN ('initiated','pending') AND created_at < :old AND created_at > :max",
            ['old' => Clock::plus(-900), 'max' => Clock::plus(-7 * 86400)]) as $p) {
            $this->checked++;
            try {
                $res = BillingService::verify((string) $p['reference'], 'system');
                if (in_array($res['status'] ?? '', ['initiated', 'pending'], true) && Clock::toTs((string) DB::value('SELECT created_at FROM payments WHERE id = :id', ['id' => $p['id']])) < Clock::ts() - 86400) {
                    $this->flag('warning', 'payment', (int) $p['id'], null, 'paid or failed', 'pending > 24 h', null, ['reference' => $p['reference']], '', (int) $p['shop_id']);
                }
            } catch (Throwable $e) {
                $this->flag('warning', 'payment', (int) $p['id'], null, 'verified', 'verify error', null, ['reference' => $p['reference'], 'error' => mb_substr($e->getMessage(), 0, 200)], '', (int) $p['shop_id']);
            }
        }
        foreach (DB::all("SELECT s.id, s.shop_id, s.plan_id FROM subscriptions s JOIN plans pl ON pl.id = s.plan_id WHERE s.status = 'active' AND pl.price_monthly > 0
                          AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.subscription_id = s.id AND p.status = 'paid')") as $s) {
            $this->checked++;
            $this->flag('warning', 'subscription', (int) $s['id'], null, 'a paid payment', 'none', null, ['hint' => 'Active paid plan with no paid payment (manual extension?)'], '', (int) $s['shop_id']);
        }
    }

    // ------------------------------------------------------------------ 6. transfers in transit

    private function transfers_in_transit(array $scope): void
    {
        $hours = (int) Settings::get((int) $this->shopId, 'in_transit_alert_hours', 48);
        foreach (DB::all("SELECT id, transfer_no, from_location_id, to_location_id, dispatched_at FROM stock_transfers WHERE shop_id = :s AND status = 'in_transit'", ['s' => $this->shopId]) as $tr) {
            $this->checked++;
            if ($tr['dispatched_at'] !== null && Clock::toTs((string) $tr['dispatched_at']) < Clock::ts() - $hours * 3600) {
                $this->flag('warning', 'stock_transfer', (int) $tr['id'], (int) $tr['to_location_id'], "received within {$hours} h", 'in transit since ' . substr((string) $tr['dispatched_at'], 0, 16), null,
                    ['transfer_no' => $tr['transfer_no']], 'stale');
                NotificationService::toPermission((int) $this->shopId, 'transfer.receive', (int) $tr['to_location_id'], 'transfer.overdue', 'Transfer ' . $tr['transfer_no'] . ' not yet received',
                    "In transit for more than $hours hours.", 'stock_transfer', (int) $tr['id'], '/transfers?id=' . $tr['id'], 'trf_overdue:' . $tr['id']);
            }
        }
        foreach (DB::all("SELECT st.id, st.transfer_no, st.to_location_id, SUM(ti.qty_dispatched) d, SUM(ti.qty_received) r FROM stock_transfers st JOIN transfer_items ti ON ti.transfer_id = st.id
                          WHERE st.shop_id = :s AND st.status = 'completed' AND st.received_at >= :d GROUP BY st.id HAVING d <> r", ['s' => $this->shopId, 'd' => $this->since($scope, 30)]) as $v) {
            $this->checked++;
            $open = (int) DB::value("SELECT COUNT(*) FROM transfer_variances WHERE shop_id = :s AND transfer_id = :t AND status <> 'resolved'", ['s' => $this->shopId, 't' => (int) $v['id']]);
            if ($open > 0) {
                $this->flag('warning', 'stock_transfer', (int) $v['id'], (int) $v['to_location_id'], Money::milliToQty(Money::qtyToMilli((string) $v['d'])),
                    Money::milliToQty(Money::qtyToMilli((string) $v['r'])), null, ['transfer_no' => $v['transfer_no'], 'hint' => 'Dispatched ≠ received; resolve the variance.'], 'variance');
            }
        }
    }

    // ------------------------------------------------------------------ 7. debt ledger

    private function debt_ledger(array $scope): void
    {
        $rows = DB::all('SELECT c.id, c.name, c.debt_balance,
                           (SELECT COALESCE(SUM(d.amount), 0) FROM customer_debts d WHERE d.shop_id = c.shop_id AND d.customer_id = c.id) debts,
                           (SELECT COALESCE(SUM(p.amount), 0) FROM debt_payments p WHERE p.shop_id = c.shop_id AND p.customer_id = c.id) paid
                         FROM customers c WHERE c.shop_id = :s', ['s' => $this->shopId]);
        $this->checked = count($rows);
        foreach ($rows as $c) {
            $expected = $this->m($c['debts']) - $this->m($c['paid']);
            $actual = $this->m($c['debt_balance']);
            if ($expected !== $actual) {
                $this->flag('critical', 'customer', (int) $c['id'], null, Money::format($expected), Money::format($actual), Money::format($actual - $expected), ['customer' => $c['name']]);
            }
        }
        foreach (DB::all("SELECT s.id, s.sale_no, s.location_id, sp.amount FROM sale_payments sp JOIN sales s ON s.id = sp.sale_id WHERE sp.shop_id = :s AND sp.method = 'credit' AND sp.amount > 0
                          AND NOT EXISTS (SELECT 1 FROM customer_debts d WHERE d.shop_id = s.shop_id AND d.sale_id = s.id)", ['s' => $this->shopId]) as $s) {
            $this->checked++;
            $this->flag('critical', 'sale', (int) $s['id'], (int) $s['location_id'], 'debt row', 'missing', Money::format($this->m($s['amount'])), ['sale_no' => $s['sale_no']], 'credit_no_debt');
        }
    }

    // ------------------------------------------------------------------ 8. offline sync manifests

    private function offline_sync(array $scope): void
    {
        foreach (DB::all("SELECT m.*, d.name device, d.location_id FROM sync_manifests m JOIN devices d ON d.id = m.device_id WHERE m.shop_id = :s AND m.manifest_date >= :d",
            ['s' => $this->shopId, 'd' => $this->since($scope, 7)]) as $m) {
            $this->checked++;
            $server = DB::one("SELECT COUNT(*) n, COALESCE(SUM(total), 0) t FROM sales WHERE shop_id = :s AND device_id = :dev AND DATE(COALESCE(offline_created_at, created_at)) = :d AND sale_type = 'sale'",
                ['s' => $this->shopId, 'dev' => (int) $m['device_id'], 'd' => $m['manifest_date']]);
            if ((int) $server['n'] < (int) $m['sale_count'] || $this->m($server['t']) < $this->m($m['sale_total'])) {
                $this->flag('critical', 'device', (int) $m['device_id'], (int) $m['location_id'], $m['sale_count'] . ' sales / ' . Money::format($this->m($m['sale_total'])),
                    $server['n'] . ' sales / ' . Money::format($this->m($server['t'])), (string) ((int) $m['sale_count'] - (int) $server['n']),
                    ['device' => $m['device'], 'date' => $m['manifest_date'], 'hint' => 'The till reported sales the server has not received. Ask the till to re-send its queue.'], $m['manifest_date']);
            }
        }
        foreach (DB::all("SELECT id, name, location_id, queue_pending, last_sync_at FROM devices WHERE shop_id = :s AND status = 'active' AND queue_pending > 0 AND (last_sync_at IS NULL OR last_sync_at < :d)",
            ['s' => $this->shopId, 'd' => Clock::plus(-86400)]) as $d) {
            $this->checked++;
            $this->flag('warning', 'device', (int) $d['id'], (int) $d['location_id'], '0 queued', $d['queue_pending'] . ' queued', null,
                ['device' => $d['name'], 'last_sync_at' => $d['last_sync_at']], 'stale_queue');
        }
    }

    // ------------------------------------------------------------------ 9. price drift

    private function price_drift(array $scope): void
    {
        $pct = (float) Settings::get((int) $this->shopId, 'price_drift_threshold_pct', 5);
        foreach (DB::all("SELECT i.id, i.sale_id, i.name, i.unit_price, i.list_price, s.sale_no, s.location_id FROM sale_items i JOIN sales s ON s.id = i.sale_id
                          WHERE i.shop_id = :s AND s.channel = 'offline_sync' AND s.business_date >= :d", ['s' => $this->shopId, 'd' => $this->since($scope, 3)]) as $i) {
            $this->checked++;
            $sold = $this->m($i['unit_price']);
            $list = $this->m($i['list_price']);
            if ($list > 0 && abs($sold - $list) * 100 > $list * $pct) {
                $this->flag('info', 'sale', (int) $i['sale_id'], (int) $i['location_id'], Money::format($list), Money::format($sold), Money::format($sold - $list),
                    ['sale_no' => $i['sale_no'], 'product' => $i['name']], 'item' . $i['id']);
            }
        }
    }

    // ------------------------------------------------------------------ 10. daily summaries (the only auto-fix)

    private function daily_summaries(array $scope): void
    {
        $since = $this->since($scope, 3);
        $raw = DB::all("SELECT location_id, business_date, SUM(CASE WHEN sale_type = 'sale' THEN total ELSE -ABS(total) END) gross, SUM(sale_type = 'sale') n
                        FROM sales WHERE shop_id = :s AND business_date >= :d GROUP BY location_id, business_date", ['s' => $this->shopId, 'd' => $since]);
        foreach ($raw as $r) {
            $this->checked++;
            $sum = DB::one('SELECT gross, txn_count FROM daily_sales_summary WHERE shop_id = :s AND location_id = :l AND summary_date = :d',
                ['s' => $this->shopId, 'l' => (int) $r['location_id'], 'd' => $r['business_date']]);
            $have = $sum !== null ? $this->m($sum['gross']) : null;
            if ($sum === null || $have !== $this->m($r['gross']) || (int) $sum['txn_count'] !== (int) $r['n']) {
                SaleService::rebuildSummary((int) $this->shopId, (int) $r['location_id'], (string) $r['business_date']);
                Logger::info('daily_summary_rebuilt', ['shop_id' => $this->shopId, 'location_id' => (int) $r['location_id'], 'date' => $r['business_date'],
                    'was' => $have !== null ? Money::format($have) : null, 'now' => Money::format($this->m($r['gross']))]);
                $this->flag('info', 'daily_sales_summary', null, (int) $r['location_id'], Money::format($this->m($r['gross'])), $have !== null ? Money::format($have) : 'missing', null,
                    ['date' => $r['business_date'], 'action' => 'Summary rebuilt from raw sales (derived data).'], (string) $r['business_date']);
            }
        }
    }

    // ------------------------------------------------------------------ 11. purchase 3-way match

    private function purchase_match(array $scope): void
    {
        $t = new TenantRepository((int) $this->shopId);
        foreach ($t->all("SELECT * FROM supplier_invoices WHERE shop_id = :shop_id AND status = 'open' AND match_status IN ('pending','mismatch')") as $inv) {
            $this->checked++;
            $m = PurchasingService::match($t, $inv);
            if ($m['status'] !== $inv['match_status']) {
                $t->exec('UPDATE supplier_invoices SET match_status = :m, match_details = :d WHERE shop_id = :shop_id AND id = :id', ['m' => $m['status'], 'd' => Json::encode($m['details']), 'id' => (int) $inv['id']]);
            }
            if ($m['status'] !== 'matched') {
                $this->flag('warning', 'supplier_invoice', (int) $inv['id'], null, 'matched', $m['status'], null, ['invoice_no' => $inv['invoice_no'], 'hint' => 'Payment blocked until corrected or overridden.']);
            }
        }
    }

    // ------------------------------------------------------------------ 12. outbox / SMS

    private function outbox_sms(array $scope): void
    {
        $where = $this->shopId === null ? 'shop_id IS NULL' : 'shop_id = :s';
        $p = $this->shopId === null ? [] : ['s' => $this->shopId];
        $this->checked = (int) DB::value("SELECT COUNT(*) FROM outbox WHERE $where AND created_at >= :d", $p + ['d' => Clock::plus(-86400)]);
        foreach (DB::all("SELECT id, topic, last_error FROM outbox WHERE $where AND status = 'dead_letter'", $p) as $o) {
            $this->flag('warning', 'outbox', (int) $o['id'], null, 'sent', 'dead letter', null, ['topic' => $o['topic'], 'error' => $o['last_error']]);
        }
        foreach (DB::all("SELECT id, purpose, last_error, delivery_status FROM sms_queue WHERE $where AND (status = 'dead_letter' OR delivery_status IN ('failed','expired')) AND created_at >= :d",
            $p + ['d' => Clock::plus(-7 * 86400)]) as $s) {
            $this->checked++;
            $this->flag('info', 'sms', (int) $s['id'], null, 'delivered', $s['delivery_status'] !== 'unknown' ? $s['delivery_status'] : 'dead letter', null,
                ['purpose' => $s['purpose'], 'error' => $s['last_error']]);
        }
    }

    // ------------------------------------------------------------------ 13. audit chain

    private function audit_chain(array $scope): void
    {
        $key = $this->shopId === null ? 'platform' : 'shop:' . $this->shopId;
        $res = AuditService::verify($key);
        $this->checked = $res['checked'];
        if (!$res['ok']) {
            $this->flag('critical', 'audit_chain', null, null, 'intact chain', $res['reason'], 'broken at #' . $res['broken_at'], $res);
            SecurityEventService::record('audit_chain_broken', 'critical', ['shop_id' => $this->shopId], $res);
        }
    }
}
