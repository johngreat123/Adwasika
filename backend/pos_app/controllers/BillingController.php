<?php
/**
 * Shop billing (owner / billing.manage): current plan, usage, plans to choose from, payment
 * history, checkout, verify, cancel auto-renew. Also the public mock checkout page used in
 * development and staging (payments.mock.enabled).
 */

declare(strict_types=1);

final class BillingController extends Controller
{
    public static function presentPayment(array $p): array
    {
        return [
            'id' => (int) $p['id'], 'reference' => $p['reference'], 'gateway' => $p['gateway'], 'channel' => $p['channel'],
            'momo_network' => $p['momo_network'], 'amount' => Money::toPesewas((string) $p['amount']), 'currency' => $p['currency'],
            'status' => $p['status'], 'billing_cycle' => $p['billing_cycle'],
            'plan' => DB::value('SELECT name FROM plans WHERE id = :id', ['id' => (int) $p['plan_id']]), 'plan_id' => (int) $p['plan_id'],
            'period_start' => Clock::iso($p['period_start']), 'period_end' => Clock::iso($p['period_end']),
            'paid_at' => Clock::iso($p['paid_at']), 'activated' => $p['activated_at'] !== null, 'failure_reason' => $p['failure_reason'],
            'created_at' => Clock::iso($p['created_at']),
        ];
    }

    public function index(Request $req): Response
    {
        $shopId = $this->ctx($req)->shopId();
        $sub = DB::one('SELECT * FROM subscriptions WHERE shop_id = :s', ['s' => $shopId]);
        $plan = DB::one('SELECT * FROM plans WHERE id = :id', ['id' => (int) $sub['plan_id']]);
        $feat = [];
        foreach (DB::all('SELECT plan_id, feature_key, enabled, limit_value FROM plan_features WHERE enabled = 1') as $f) {
            $feat[(int) $f['plan_id']][$f['feature_key']] = $f['limit_value'] === null ? true : (int) $f['limit_value'];
        }
        $plans = array_map(static fn (array $p): array => PublicController::presentPlan($p, $feat[(int) $p['id']] ?? []),
            DB::all('SELECT * FROM plans WHERE (is_public = 1 OR id = :cur) AND deleted_at IS NULL ORDER BY sort_order', ['cur' => (int) $sub['plan_id']]));
        $usage = [
            'branches' => (int) DB::value("SELECT COUNT(*) FROM locations WHERE shop_id = :s AND type = 'branch' AND is_active = 1 AND deleted_at IS NULL", ['s' => $shopId]),
            'warehouses' => (int) DB::value("SELECT COUNT(*) FROM locations WHERE shop_id = :s AND type IN ('main_warehouse','branch_warehouse') AND is_active = 1 AND deleted_at IS NULL", ['s' => $shopId]),
            'users' => (int) DB::value("SELECT COUNT(*) FROM users WHERE shop_id = :s AND status = 'active' AND deleted_at IS NULL", ['s' => $shopId]),
        ];
        return $this->ok([
            'subscription' => [
                'status' => SubscriptionState::effective($sub), 'stored_status' => $sub['status'], 'billing_cycle' => $sub['billing_cycle'],
                'trial_ends_at' => Clock::iso($sub['trial_ends_at']), 'current_period_start' => Clock::iso($sub['current_period_start']),
                'current_period_end' => Clock::iso($sub['current_period_end']), 'grace_ends_at' => Clock::iso($sub['grace_ends_at']),
                'days_left' => SubscriptionState::daysLeft($sub), 'auto_renew' => (bool) (int) $sub['auto_renew'],
                'cancelled_at' => Clock::iso($sub['cancelled_at']), 'usable' => SubscriptionState::isUsable($sub),
            ],
            'plan' => PublicController::presentPlan($plan, $feat[(int) $plan['id']] ?? []),
            'plans' => $plans,
            'usage' => $usage,
            'gateway' => (string) Settings::platform('default_gateway', Config::get('payments.default_gateway', 'mock')),
            'recent_payments' => array_map([self::class, 'presentPayment'],
                DB::all('SELECT * FROM payments WHERE shop_id = :s ORDER BY id DESC LIMIT 5', ['s' => $shopId])),
        ]);
    }

    public function payments(Request $req): Response
    {
        $rows = DB::all('SELECT * FROM payments WHERE shop_id = :s ORDER BY id DESC LIMIT 100', ['s' => $this->ctx($req)->shopId()]);
        return $this->ok(array_map([self::class, 'presentPayment'], $rows));
    }

    public function checkout(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $in = $this->validate($req, ['plan_id' => 'required|id', 'billing_cycle' => 'required|string|in:monthly,annual',
            'channel' => 'required|string|in:momo,card', 'momo_network' => 'nullable|string|in:mtn,telecel,at', 'payer_phone' => 'nullable|phone']);
        if ($in['channel'] === 'momo' && ($in['momo_network'] === null || $in['payer_phone'] === null)) {
            throw ValidationException::field('payer_phone', 'Enter the MoMo number and network.');
        }
        $email = DB::value('SELECT email FROM users WHERE id = :id', ['id' => $ctx->userIdOrFail()]);
        [$p, $url] = BillingService::checkout($ctx, (int) $in['plan_id'], $in['billing_cycle'], $in['channel'], $in['momo_network'], $in['payer_phone'], $email !== null ? (string) $email : null);
        $this->resource($req, 'payment', (int) $p['id']);
        return $this->created($req, self::presentPayment($p) + ['authorization_url' => $url], 'payment', (int) $p['id'], 'Continue to payment');
    }

    public function verify(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $p = DB::one('SELECT * FROM payments WHERE reference = :r AND shop_id = :s', ['r' => $req->param('reference'), 's' => $ctx->shopId()]);
        if ($p === null) {
            throw new NotFoundException('Payment not found.');
        }
        $fresh = BillingService::verify((string) $p['reference'], 'user', $ctx->userId);
        $msg = match ($fresh['status']) { 'paid' => 'Payment confirmed. Your subscription is active.', 'failed' => 'The payment failed.', default => 'Still waiting for the payment.' };
        return $this->ok(self::presentPayment($fresh), $msg);
    }

    public function cancel(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $in = $this->validate($req, ['reason' => 'required|string|min:3|max:255']);
        $sub = DB::one('SELECT * FROM subscriptions WHERE shop_id = :s', ['s' => $ctx->shopId()]);
        DB::exec('UPDATE subscriptions SET auto_renew = 0, cancelled_at = :n, cancel_reason = :r, row_version = row_version + 1 WHERE id = :id',
            ['n' => Clock::now(), 'r' => $in['reason'], 'id' => (int) $sub['id']]);
        DB::insert('subscription_events', ['shop_id' => $ctx->shopId(), 'subscription_id' => (int) $sub['id'], 'from_status' => $sub['status'], 'to_status' => $sub['status'],
            'plan_id' => (int) $sub['plan_id'], 'reason' => 'Cancelled at period end: ' . $in['reason'], 'actor_type' => 'user', 'actor_id' => $ctx->userId]);
        AuditService::log($ctx, 'billing.cancelled', 'subscription', (int) $sub['id'], null, ['ends' => $sub['current_period_end']], $in['reason']);
        return $this->ok(['ends_at' => Clock::iso($sub['current_period_end'])], 'Your plan will not renew. You can keep using it until the period ends.');
    }

    // ---------------------------------------------------------------- mock gateway (dev / staging)

    private static function mockPayment(Request $req): array
    {
        if (!Config::get('payments.mock.enabled', false)) {
            throw new NotFoundException('Not found');
        }
        $p = DB::one("SELECT * FROM payments WHERE reference = :r AND gateway = 'mock'", ['r' => $req->param('reference')]);
        if ($p === null) {
            throw new NotFoundException('Payment not found.');
        }
        return $p;
    }

    public function mockCheckoutInfo(Request $req): Response
    {
        $p = self::mockPayment($req);
        $shop = DB::value('SELECT name FROM shops WHERE id = :id', ['id' => (int) $p['shop_id']]);
        return Response::json(['reference' => $p['reference'], 'shop' => $shop, 'amount' => Money::toPesewas((string) $p['amount']), 'currency' => 'GHS',
            'status' => $p['status'], 'plan' => DB::value('SELECT name FROM plans WHERE id = :id', ['id' => (int) $p['plan_id']]),
            'billing_cycle' => $p['billing_cycle'], 'test_mode' => true]);
    }

    public function mockCheckoutPay(Request $req): Response
    {
        $p = self::mockPayment($req);
        $in = Validator::make($req->json(), ['outcome' => 'required|string|in:success,fail']);
        if (!in_array($p['status'], ['initiated', 'pending'], true)) {
            return Response::json(['status' => $p['status']], 200, 'Already processed');
        }
        if ($in['outcome'] === 'fail') {
            DB::exec("UPDATE payments SET status = 'failed', failure_reason = 'Declined (test)' WHERE id = :id", ['id' => (int) $p['id']]);
            return Response::json(['status' => 'failed'], 200, 'Payment declined');
        }
        BillingService::markPaid((int) $p['id'], 'MOCKTXN-' . strtoupper(bin2hex(random_bytes(5))), ['status' => 'success', 'test' => true]);
        BillingService::activate((int) $p['id']);
        return Response::json(['status' => 'paid'], 200, 'Payment successful');
    }
}
