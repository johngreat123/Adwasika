<?php
/** Super Admin: subscription payments across all shops. (Gateway re-verification lives with the billing module.) */

declare(strict_types=1);

final class AdminPaymentsController extends Controller
{
    public function index(Request $req): Response
    {
        $page = max(1, (int) ($req->queryInt('page') ?? 1));
        $per = min(100, max(1, (int) ($req->queryInt('per_page') ?? 25)));
        $where = 'WHERE 1=1';
        $params = [];
        if (($s = $req->query('status')) && in_array($s, ['initiated', 'pending', 'paid', 'failed', 'cancelled', 'refunded'], true)) {
            $where .= ' AND p.status = :s';
            $params['s'] = $s;
        }
        if ($shop = $req->queryInt('shop_id')) {
            $where .= ' AND p.shop_id = :sh';
            $params['sh'] = $shop;
        }
        if (($q = $req->query('q')) && is_string($q)) {
            $like = '%' . addcslashes(mb_substr($q, 0, 64), '%_\\') . '%';
            $where .= ' AND (p.reference LIKE :q OR s.name LIKE :q2)';
            $params += ['q' => $like, 'q2' => $like];
        }
        $from = "FROM payments p JOIN shops s ON s.id = p.shop_id JOIN plans pl ON pl.id = p.plan_id $where";
        $total = (int) DB::value("SELECT COUNT(*) $from", $params);
        $rows = DB::all("SELECT p.*, s.name shop_name, s.slug, pl.name plan_name $from ORDER BY p.id DESC LIMIT $per OFFSET " . (($page - 1) * $per), $params);
        $sum = DB::one("SELECT COALESCE(SUM(CASE WHEN p.status = 'paid' THEN p.amount END),0) paid, COUNT(CASE WHEN p.status IN ('initiated','pending') THEN 1 END) open_n $from", $params);
        return Response::paginated(array_map(static fn (array $p): array => [
            'id' => (int) $p['id'], 'reference' => $p['reference'], 'shop_id' => (int) $p['shop_id'], 'shop' => $p['shop_name'], 'slug' => $p['slug'],
            'plan' => $p['plan_name'], 'billing_cycle' => $p['billing_cycle'], 'gateway' => $p['gateway'], 'channel' => $p['channel'],
            'momo_network' => $p['momo_network'], 'amount' => Money::toPesewas((string) $p['amount']), 'currency' => $p['currency'], 'status' => $p['status'],
            'failure_reason' => $p['failure_reason'], 'period_start' => Clock::iso($p['period_start']), 'period_end' => Clock::iso($p['period_end']),
            'paid_at' => Clock::iso($p['paid_at']), 'verified_at' => Clock::iso($p['verified_at']), 'verify_attempts' => (int) $p['verify_attempts'],
            'created_at' => Clock::iso($p['created_at']),
        ], $rows), $page, $per, $total, ['summary' => ['paid' => Money::toPesewas((string) $sum['paid']), 'open' => (int) $sum['open_n']]]);
    }

    /** POST /admin/payments/{id}/reverify — ask the gateway again and activate if it is paid. */
    public function reverify(Request $req): Response
    {
        $p = DB::one("SELECT * FROM payments WHERE id = :id", ["id" => $req->paramInt("id")]);
        if ($p === null) {
            throw new NotFoundException("Payment not found.");
        }
        $adminId = $req->auth()->adminId;
        $fresh = BillingService::verify((string) $p["reference"], "platform_admin", $adminId);
        AuditService::logAs("platform_admin", $adminId, null, "billing.reverify", "payment", (int) $p["id"], ["status" => $p["status"]], ["status" => $fresh["status"]]);
        return Response::json(BillingController::presentPayment($fresh), 200, $fresh["status"] === "paid" ? "Payment is paid and the subscription is active" : "Payment status: " . $fresh["status"]);
    }
}