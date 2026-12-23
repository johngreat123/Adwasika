<?php
/** Super Admin overview: shops, subscriptions, MRR, revenue and platform health at a glance. */

declare(strict_types=1);

final class AdminDashboardController extends Controller
{
    public function index(Request $req): Response
    {
        $shops = [];
        foreach (DB::all('SELECT status, COUNT(*) n FROM shops GROUP BY status') as $r) {
            $shops[$r['status']] = (int) $r['n'];
        }
        $subs = [];
        foreach (DB::all('SELECT status, COUNT(*) n FROM subscriptions GROUP BY status') as $r) {
            $subs[$r['status']] = (int) $r['n'];
        }
        $mrr = 0;
        foreach (DB::all("SELECT s.billing_cycle, p.price_monthly, p.annual_free_months FROM subscriptions s JOIN plans p ON p.id = s.plan_id
                           JOIN shops sh ON sh.id = s.shop_id WHERE s.status IN ('active','grace') AND sh.status = 'active'") as $r) {
            $monthly = Money::toPesewas((string) $r['price_monthly']);
            $mrr += $r['billing_cycle'] === 'annual' ? intdiv($monthly * (12 - (int) $r['annual_free_months']), 12) : $monthly;
        }
        $rev30 = Money::toPesewas((string) DB::value("SELECT COALESCE(SUM(amount),0) FROM payments WHERE status = 'paid' AND paid_at >= :d", ['d' => Clock::plus(-30 * 86400)]));
        $revPrev = Money::toPesewas((string) DB::value("SELECT COALESCE(SUM(amount),0) FROM payments WHERE status = 'paid' AND paid_at >= :a AND paid_at < :b",
            ['a' => Clock::plus(-60 * 86400), 'b' => Clock::plus(-30 * 86400)]));
        $byPlan = array_map(static fn (array $r): array => ['plan' => $r['name'], 'code' => $r['code'], 'shops' => (int) $r['n']],
            DB::all("SELECT p.name, p.code, COUNT(s.id) n FROM plans p LEFT JOIN subscriptions s ON s.plan_id = p.id AND s.status IN ('trial','active','grace')
                      WHERE p.deleted_at IS NULL GROUP BY p.id, p.name, p.code, p.sort_order ORDER BY p.sort_order"));
        $rows = DB::all('SELECT DATE(created_at) d, COUNT(*) n FROM shops WHERE created_at >= :d GROUP BY DATE(created_at)',
            ['d' => gmdate('Y-m-d', Clock::ts() - 29 * 86400) . ' 00:00:00']);
        $byDay = array_column($rows, 'n', 'd');
        $signups = [];
        for ($i = 29; $i >= 0; $i--) {
            $d = gmdate('Y-m-d', Clock::ts() - $i * 86400);
            $signups[] = ['date' => $d, 'count' => (int) ($byDay[$d] ?? 0)];
        }
        $expiring = array_map(static fn (array $r): array => [
            'shop_id' => (int) $r['shop_id'], 'shop' => $r['name'], 'slug' => $r['slug'], 'status' => $r['status'], 'plan' => $r['plan'],
            'ends_at' => Clock::iso($r['ends']),
        ], DB::all("SELECT * FROM (SELECT s.shop_id, sh.name, sh.slug, s.status, p.name plan,
                                          CASE WHEN s.status = 'trial' THEN s.trial_ends_at WHEN s.status = 'grace' THEN s.grace_ends_at ELSE s.current_period_end END ends
                                     FROM subscriptions s JOIN shops sh ON sh.id = s.shop_id JOIN plans p ON p.id = s.plan_id
                                    WHERE s.status IN ('trial','active','grace')) x
                     WHERE x.ends IS NOT NULL AND x.ends <= :d ORDER BY x.ends LIMIT 10", ['d' => Clock::plus(7 * 86400)]));
        $lastCron = DB::value("SELECT MAX(finished_at) FROM jobs WHERE status IN ('succeeded','skipped')");
        $gmv = Money::toPesewas((string) DB::value("SELECT COALESCE(SUM(CASE WHEN sale_type = 'sale' THEN total ELSE -ABS(total) END),0) FROM sales WHERE created_at >= :d",
            ['d' => Clock::plus(-30 * 86400)]));
        return $this->ok([
            'shops'            => ['total' => array_sum($shops), 'by_status' => $shops],
            'subscriptions'    => $subs,
            'mrr'              => $mrr,
            'revenue_30d'      => ['amount' => $rev30, 'previous' => $revPrev, 'change_pct' => $revPrev > 0 ? round(($rev30 - $revPrev) * 100 / $revPrev, 1) : null],
            'gmv_30d'          => $gmv,
            'by_plan'          => $byPlan,
            'signups_30d'      => $signups,
            'expiring_soon'    => $expiring,
            'pending_approval' => (int) ($shops['pending'] ?? 0),
            'users_total'      => (int) DB::value("SELECT COUNT(*) FROM users WHERE deleted_at IS NULL AND status = 'active'"),
            'health'           => [
                'cron_last_success_at'  => $lastCron ? Clock::iso((string) $lastCron) : null,
                'outbox_dead_letter'    => (int) DB::value("SELECT COUNT(*) FROM outbox WHERE status = 'dead_letter'"),
                'outbox_due'            => (int) DB::value("SELECT COUNT(*) FROM outbox WHERE status = 'pending' AND next_attempt_at <= :n", ['n' => Clock::now()]),
                'critical_security_24h' => (int) DB::value("SELECT COUNT(*) FROM security_events WHERE severity = 'critical' AND created_at >= :d", ['d' => Clock::plus(-86400)]),
                'maintenance'           => Settings::platform('maintenance_mode', false) === true,
            ],
        ]);
    }

    /** Paid subscription revenue per month (default: last 12 months). */
    public function revenue(Request $req): Response
    {
        $months = max(1, min(36, (int) ($req->queryInt('months') ?? 12)));
        $start = gmdate('Y-m-01', strtotime('-' . ($months - 1) . ' months', strtotime(gmdate('Y-m-01', Clock::ts()))));
        $rows = DB::all("SELECT DATE_FORMAT(paid_at, '%Y-%m') m, COALESCE(SUM(amount),0) amt, COUNT(*) n FROM payments
                          WHERE status = 'paid' AND paid_at >= :s GROUP BY m", ['s' => $start . ' 00:00:00']);
        $by = [];
        foreach ($rows as $r) {
            $by[$r['m']] = ['amount' => Money::toPesewas((string) $r['amt']), 'payments' => (int) $r['n']];
        }
        $out = [];
        for ($i = 0; $i < $months; $i++) {
            $m = gmdate('Y-m', strtotime("$start +$i months"));
            $out[] = ['month' => $m] + ($by[$m] ?? ['amount' => 0, 'payments' => 0]);
        }
        return $this->ok($out);
    }
}
