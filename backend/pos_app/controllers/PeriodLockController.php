<?php
/**
 * Period locks (Section 11E): an owner/accountant locks a finished month. Nothing dated inside a locked month
 * can be written (sales sync, adjustments, expenses, supplier invoices/payments) — corrections are dated in the
 * current period. Unlocking needs step-up and a reason, and is audited.
 */

declare(strict_types=1);

final class PeriodLockController extends Controller
{
    public function index(Request $req): Response
    {
        $t = $this->tenant($req);
        $locks = [];
        foreach ($t->all('SELECT p.*, a.name locker, b.name unlocker FROM period_locks p LEFT JOIN users a ON a.id = p.locked_by LEFT JOIN users b ON b.id = p.unlocked_by
                          WHERE p.shop_id = :shop_id ORDER BY p.period DESC') as $p) {
            $locks[$p['period']] = $p;
        }
        $months = [];
        $cur = substr(Clock::today(), 0, 7);
        for ($i = 0; $i < 13; $i++) {
            $period = date('Y-m', strtotime($cur . '-01 -' . $i . ' month'));
            $l = $locks[$period] ?? null;
            $from = $period . '-01';
            $to = date('Y-m-t', strtotime($from));
            $sales = $t->one("SELECT COUNT(*) n, COALESCE(SUM(CASE WHEN sale_type = 'sale' THEN total ELSE -ABS(total) END), 0) amt FROM sales WHERE shop_id = :shop_id AND business_date BETWEEN :f AND :t",
                ['f' => $from, 't' => $to]);
            $openDays = (int) $t->value("SELECT COUNT(*) FROM (SELECT DISTINCT location_id, business_date FROM sales s WHERE s.shop_id = :shop_id AND s.business_date BETWEEN :f AND :t
                                          AND NOT EXISTS (SELECT 1 FROM day_closures c WHERE c.shop_id = s.shop_id AND c.location_id = s.location_id AND c.business_date = s.business_date AND c.status = 'closed')) x",
                ['f' => $from, 't' => $to]);
            $months[] = ['period' => $period, 'is_current' => $period === $cur, 'status' => $l['status'] ?? 'open',
                'locked_by' => $l['locker'] ?? null, 'locked_at' => Clock::iso($l['locked_at'] ?? null), 'unlocked_by' => $l['unlocker'] ?? null,
                'unlocked_at' => Clock::iso($l['unlocked_at'] ?? null), 'unlock_reason' => $l['unlock_reason'] ?? null,
                'sales_count' => (int) $sales['n'], 'takings' => Money::toPesewas((string) $sales['amt']), 'unclosed_days' => $openDays];
        }
        return $this->ok($months);
    }

    public function lock(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $in = $this->validate($req, ['period' => 'required|period']);
        if ($in['period'] >= substr(Clock::today(), 0, 7)) {
            throw ValidationException::field('period', 'Only a finished month can be locked.');
        }
        DB::transaction(function () use ($ctx, $t, $in): void {
            $row = $t->one('SELECT * FROM period_locks WHERE shop_id = :shop_id AND period = :p FOR UPDATE', ['p' => $in['period']]);
            if ($row !== null && $row['status'] === 'locked') {
                throw new ConflictException('This month is already locked.', 'ALREADY_LOCKED');
            }
            if ($row === null) {
                $t->insert('period_locks', ['period' => $in['period'], 'status' => 'locked', 'locked_by' => $ctx->userIdOrFail(), 'locked_at' => Clock::now()]);
            } else {
                $t->exec("UPDATE period_locks SET status = 'locked', locked_by = :u, locked_at = :n, row_version = row_version + 1 WHERE shop_id = :shop_id AND id = :id AND status = 'unlocked'",
                    ['u' => $ctx->userIdOrFail(), 'n' => Clock::now(), 'id' => (int) $row['id']]);
            }
            AuditService::log($ctx, 'period.locked', 'period_lock', null, null, ['period' => $in['period']]);
        });
        return $this->ok(['period' => $in['period'], 'status' => 'locked'], 'Month ' . $in['period'] . ' locked');
    }

    public function unlock(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $period = $req->param('period');
        if (!preg_match('/^\d{4}-\d{2}$/', $period)) {
            throw new NotFoundException('Unknown period');
        }
        $in = $this->validate($req, ['reason' => 'required|string|min:5|max:255']);
        DB::transaction(function () use ($ctx, $t, $period, $in): void {
            $n = $t->exec("UPDATE period_locks SET status = 'unlocked', unlocked_by = :u, unlocked_at = :n, unlock_reason = :r, row_version = row_version + 1
                           WHERE shop_id = :shop_id AND period = :p AND status = 'locked'", ['u' => $ctx->userIdOrFail(), 'n' => Clock::now(), 'r' => $in['reason'], 'p' => $period]);
            if ($n !== 1) {
                throw new ConflictException('This month is not locked.', 'NOT_LOCKED');
            }
            AuditService::log($ctx, 'period.unlocked', 'period_lock', null, ['status' => 'locked'], ['period' => $period, 'status' => 'unlocked'], $in['reason']);
            $owner = (int) DB::value('SELECT owner_user_id FROM shops WHERE id = :s', ['s' => $ctx->shopId]);
            NotificationService::toUsers($ctx->shopId, [$owner], 'period.unlocked', "Month $period was unlocked", $in['reason'], 'period_lock', null, '/controls?tab=close',
                'period_unlock:' . $period . ':' . Clock::ts());
        });
        return $this->ok(['period' => $period, 'status' => 'unlocked'], "Month $period unlocked");
    }
}
