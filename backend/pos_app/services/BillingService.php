<?php
/**
 * Subscription billing (Section 4): checkout → gateway → verify → activate.
 *
 * Gateways: 'mock' (built-in test checkout page, for local/staging), 'paystack' (card + MoMo).
 * Activation is guarded: payments.activated_at is set exactly once (UPDATE … WHERE activated_at
 * IS NULL), so a webhook and a manual verify racing each other can never extend twice.
 *
 * Renewal maths: a paid period starts at the later of now and the current period end (so paying
 * early never loses days) and lasts one month or twelve months.
 */

declare(strict_types=1);

final class BillingService
{
    public static function amountFor(array $plan, string $cycle): int
    {
        $m = Money::toPesewas((string) $plan['price_monthly']);
        return $cycle === 'annual' ? $m * (12 - (int) $plan['annual_free_months']) : $m;
    }

    public static function gateway(): string
    {
        $g = (string) Settings::platform('default_gateway', Config::get('payments.default_gateway', 'mock'));
        if ($g === 'mock' && !Config::get('payments.mock.enabled', false)) {
            throw new ServiceUnavailableException('Online payment is not available right now. Please contact support.', 'GATEWAY_DISABLED');
        }
        return in_array($g, ['mock', 'paystack'], true) ? $g : 'mock';
    }

    /** Start a payment. Returns [payment row, authorization_url]. */
    public static function checkout(AuthContext $ctx, int $planId, string $cycle, string $channel, ?string $network, ?string $payerPhone, ?string $email): array
    {
        $shopId = $ctx->shopId();
        $plan = DB::one('SELECT * FROM plans WHERE id = :id AND deleted_at IS NULL', ['id' => $planId]);
        if ($plan === null) {
            throw ValidationException::field('plan_id', 'Choose a plan.');
        }
        $sub = DB::one('SELECT * FROM subscriptions WHERE shop_id = :s', ['s' => $shopId]);
        if ($sub === null) {
            throw new NotFoundException('Subscription not found.');
        }
        // Downgrade guard: the shop must fit inside the new plan's limits.
        foreach (['branches' => "type = 'branch'", 'warehouses' => "type IN ('main_warehouse','branch_warehouse')"] as $k => $cond) {
            $max = $plan['max_' . $k];
            if ($max !== null) {
                $used = (int) DB::value("SELECT COUNT(*) FROM locations WHERE shop_id = :s AND is_active = 1 AND deleted_at IS NULL AND $cond", ['s' => $shopId]);
                if ($used > (int) $max) {
                    throw new UnprocessableException("The {$plan['name']} plan allows $max $k; you have $used. Deactivate some first.", 'PLAN_TOO_SMALL');
                }
            }
        }
        if ($plan['max_users'] !== null) {
            $users = (int) DB::value("SELECT COUNT(*) FROM users WHERE shop_id = :s AND status = 'active' AND deleted_at IS NULL", ['s' => $shopId]);
            if ($users > (int) $plan['max_users']) {
                throw new UnprocessableException("The {$plan['name']} plan allows {$plan['max_users']} users; you have $users. Suspend some first.", 'PLAN_TOO_SMALL');
            }
        }
        $gateway = self::gateway();
        $amount = self::amountFor($plan, $cycle);
        $reference = 'SUB-' . $shopId . '-' . strtoupper(bin2hex(random_bytes(6)));
        $pid = DB::insert('payments', [
            'shop_id' => $shopId, 'subscription_id' => (int) $sub['id'], 'plan_id' => (int) $plan['id'], 'billing_cycle' => $cycle,
            'reference' => $reference, 'gateway' => $gateway, 'channel' => $gateway === 'mock' ? 'mock' : $channel,
            'momo_network' => $channel === 'momo' ? $network : null, 'payer_phone' => $payerPhone, 'amount' => Money::format($amount),
            'currency' => 'GHS', 'status' => 'initiated', 'initiated_by' => $ctx->userId,
        ]);
        $base = rtrim((string) Config::get('app.url', ''), '/');
        if ($gateway === 'mock') {
            $url = $base . '/pay/mock/' . $reference;
        } else {
            $secret = (string) Config::get('payments.paystack.secret_key', '');
            if ($secret === '') {
                throw new ServiceUnavailableException('Card and MoMo payment is not configured yet.', 'GATEWAY_NOT_CONFIGURED');
            }
            $res = HttpClient::postJson(rtrim((string) Config::get('payments.paystack.base_url'), '/') . '/transaction/initialize', [
                'email' => $email ?? 'billing+' . $shopId . '@example.com', 'amount' => $amount, 'currency' => 'GHS', 'reference' => $reference,
                'callback_url' => $base . '/billing?reference=' . $reference, 'channels' => $channel === 'momo' ? ['mobile_money'] : ['card'],
                'metadata' => ['shop_id' => $shopId, 'plan' => $plan['code'], 'cycle' => $cycle],
            ], ['Authorization' => 'Bearer ' . $secret]);
            $url = $res['json']['data']['authorization_url'] ?? null;
            if (($res['status'] ?? 0) >= 300 || $url === null) {
                DB::exec("UPDATE payments SET status = 'failed', failure_reason = :r WHERE id = :id", ['r' => 'Gateway initialise failed', 'id' => $pid]);
                throw new ServiceUnavailableException('The payment provider did not respond. Please try again.', 'GATEWAY_ERROR');
            }
        }
        DB::exec("UPDATE payments SET status = 'pending' WHERE id = :id", ['id' => $pid]);
        DB::exec("UPDATE subscriptions SET status = CASE WHEN status IN ('expired','cancelled') THEN 'pending_payment' ELSE status END, row_version = row_version + 1 WHERE id = :id",
            ['id' => (int) $sub['id']]);
        AuditService::log($ctx, 'billing.checkout', 'payment', $pid, null, ['reference' => $reference, 'plan' => $plan['code'], 'cycle' => $cycle, 'amount' => Money::format($amount)]);
        return [DB::one('SELECT * FROM payments WHERE id = :id', ['id' => $pid]), $url];
    }

    /** Ask the gateway for the truth about a payment, then activate if paid. Returns the fresh row. */
    public static function verify(string $reference, string $actorType = 'system', ?int $actorId = null): array
    {
        $p = DB::one('SELECT * FROM payments WHERE reference = :r', ['r' => $reference]);
        if ($p === null) {
            throw new NotFoundException('Payment not found.');
        }
        DB::exec('UPDATE payments SET last_verify_at = :n, verify_attempts = verify_attempts + 1 WHERE id = :id', ['n' => Clock::now(), 'id' => (int) $p['id']]);
        if ($p['status'] === 'paid') {
            self::activate((int) $p['id'], $actorType, $actorId);
            return DB::one('SELECT * FROM payments WHERE id = :id', ['id' => (int) $p['id']]);
        }
        if ($p['gateway'] === 'paystack' && in_array($p['status'], ['initiated', 'pending'], true)) {
            $secret = (string) Config::get('payments.paystack.secret_key', '');
            $res = HttpClient::getJson(rtrim((string) Config::get('payments.paystack.base_url'), '/') . '/transaction/verify/' . rawurlencode($reference),
                ['Authorization' => 'Bearer ' . $secret]);
            $d = $res['json']['data'] ?? [];
            $st = $d['status'] ?? null;
            if ($st === 'success' && (int) ($d['amount'] ?? 0) === Money::toPesewas((string) $p['amount']) && ($d['currency'] ?? 'GHS') === 'GHS') {
                self::markPaid((int) $p['id'], (string) ($d['id'] ?? ''), ['status' => $st, 'channel' => $d['channel'] ?? null, 'paid_at' => $d['paid_at'] ?? null]);
                self::activate((int) $p['id'], $actorType, $actorId);
            } elseif (in_array($st, ['failed', 'abandoned', 'reversed'], true)) {
                DB::exec("UPDATE payments SET status = 'failed', failure_reason = :r WHERE id = :id AND status IN ('initiated','pending')", ['r' => $st, 'id' => (int) $p['id']]);
            }
        }
        return DB::one('SELECT * FROM payments WHERE id = :id', ['id' => (int) $p['id']]);
    }

    public static function markPaid(int $paymentId, string $txnId, array $response): void
    {
        DB::exec("UPDATE payments SET status = 'paid', gateway_transaction_id = :t, gateway_response = :g, paid_at = COALESCE(paid_at, :n), verified_at = :n2
                   WHERE id = :id AND status IN ('initiated','pending','failed')",
            ['t' => $txnId !== '' ? $txnId : null, 'g' => Json::encode($response), 'n' => Clock::now(), 'n2' => Clock::now(), 'id' => $paymentId]);
    }

    /** Guarded, exactly-once activation of a paid payment. Returns true if this call activated it. */
    public static function activate(int $paymentId, string $actorType = 'system', ?int $actorId = null): bool
    {
        return DB::transaction(static function () use ($paymentId, $actorType, $actorId): bool {
            $p = DB::one('SELECT * FROM payments WHERE id = :id FOR UPDATE', ['id' => $paymentId]);
            if ($p === null || $p['status'] !== 'paid' || $p['activated_at'] !== null) {
                return false;
            }
            $sub = DB::one('SELECT * FROM subscriptions WHERE id = :id FOR UPDATE', ['id' => (int) $p['subscription_id']]);
            $now = Clock::ts();
            $curEnd = $sub['current_period_end'] !== null ? (int) Clock::toTs($sub['current_period_end']) : 0;
            $startTs = in_array($sub['status'], ['active', 'grace'], true) && $curEnd > $now ? $curEnd : $now;
            $months = $p['billing_cycle'] === 'annual' ? 12 : 1;
            $start = date('Y-m-d H:i:s', $startTs);
            $end = (new DateTimeImmutable($start))->modify("+$months months")->format('Y-m-d H:i:s');
            $grace = (int) Settings::get((int) $p['shop_id'], 'grace_days', (int) Settings::platform('default_grace_days', 3));
            $graceEnd = (new DateTimeImmutable($end))->modify("+$grace days")->format('Y-m-d H:i:s');
            $n = DB::exec('UPDATE payments SET activated_at = :n, period_start = :s, period_end = :e WHERE id = :id AND activated_at IS NULL',
                ['n' => Clock::now(), 's' => $start, 'e' => $end, 'id' => $paymentId]);
            if ($n !== 1) {
                return false;
            }
            DB::exec("UPDATE subscriptions SET status = 'active', plan_id = :p, billing_cycle = :c, trial_ends_at = NULL,
                        current_period_start = CASE WHEN status IN ('active','grace') AND current_period_end > :now THEN current_period_start ELSE :s END,
                        current_period_end = :e, grace_ends_at = :g, cancelled_at = NULL, cancel_reason = NULL, row_version = row_version + 1 WHERE id = :id",
                ['p' => (int) $p['plan_id'], 'c' => $p['billing_cycle'], 'now' => Clock::now(), 's' => $start, 'e' => $end, 'g' => $graceEnd, 'id' => (int) $sub['id']]);
            DB::insert('subscription_events', ['shop_id' => (int) $p['shop_id'], 'subscription_id' => (int) $sub['id'], 'from_status' => $sub['status'],
                'to_status' => 'active', 'plan_id' => (int) $p['plan_id'], 'period_end' => $end, 'payment_id' => $paymentId,
                'reason' => 'Payment ' . $p['reference'], 'actor_type' => $actorType, 'actor_id' => $actorId]);
            AuditService::logAs($actorType === 'platform_admin' ? 'platform_admin' : 'system', $actorId, (int) $p['shop_id'], 'billing.activated', 'payment', $paymentId,
                ['status' => $sub['status'], 'period_end' => $sub['current_period_end']], ['status' => 'active', 'period_end' => $end, 'plan_id' => (int) $p['plan_id']]);
            $plan = (string) DB::value('SELECT name FROM plans WHERE id = :id', ['id' => (int) $p['plan_id']]);
            NotificationService::toPermission((int) $p['shop_id'], 'billing.manage', null, 'subscription.paid', 'Subscription active: ' . $plan,
                'Paid GHS ' . $p['amount'] . '. Next renewal ' . substr($end, 0, 10) . '.', 'payment', $paymentId, '/billing', 'paid:' . $paymentId);
            return true;
        });
    }

    /** Daily job: move subscriptions through trial → grace → expired, notify before expiry. */
    public static function sweep(): array
    {
        $now = Clock::now();
        $moved = ['to_grace' => 0, 'to_expired' => 0, 'reminders' => 0];
        foreach (DB::all("SELECT * FROM subscriptions WHERE status IN ('trial','active') AND current_period_end IS NOT NULL AND current_period_end <= :n", ['n' => $now]) as $s) {
            $to = $s['grace_ends_at'] !== null && $s['grace_ends_at'] > $now ? 'grace' : 'expired';
            if (DB::exec('UPDATE subscriptions SET status = :t, row_version = row_version + 1 WHERE id = :id AND status = :f', ['t' => $to, 'id' => (int) $s['id'], 'f' => $s['status']]) === 1) {
                DB::insert('subscription_events', ['shop_id' => (int) $s['shop_id'], 'subscription_id' => (int) $s['id'], 'from_status' => $s['status'],
                    'to_status' => $to, 'plan_id' => (int) $s['plan_id'], 'reason' => 'Period ended', 'actor_type' => 'system']);
                $moved[$to === 'grace' ? 'to_grace' : 'to_expired']++;
                NotificationService::toPermission((int) $s['shop_id'], 'billing.manage', null, 'subscription.' . $to,
                    $to === 'grace' ? 'Subscription in grace period — please renew' : 'Subscription expired — the shop is now read-only',
                    null, 'subscription', (int) $s['id'], '/billing', 'sub_' . $to . ':' . $s['id'] . ':' . substr((string) $s['current_period_end'], 0, 10));
            }
        }
        foreach (DB::all("SELECT * FROM subscriptions WHERE status = 'grace' AND grace_ends_at IS NOT NULL AND grace_ends_at <= :n", ['n' => $now]) as $s) {
            if (DB::exec("UPDATE subscriptions SET status = 'expired', row_version = row_version + 1 WHERE id = :id AND status = 'grace'", ['id' => (int) $s['id']]) === 1) {
                DB::insert('subscription_events', ['shop_id' => (int) $s['shop_id'], 'subscription_id' => (int) $s['id'], 'from_status' => 'grace',
                    'to_status' => 'expired', 'plan_id' => (int) $s['plan_id'], 'reason' => 'Grace period ended', 'actor_type' => 'system']);
                $moved['to_expired']++;
            }
        }
        foreach (DB::all("SELECT * FROM subscriptions WHERE status IN ('trial','active') AND current_period_end BETWEEN :n AND :w", ['n' => $now, 'w' => Clock::plus(3 * 86400)]) as $s) {
            NotificationService::toPermission((int) $s['shop_id'], 'billing.manage', null, 'subscription.expiring',
                ($s['status'] === 'trial' ? 'Your free trial' : 'Your subscription') . ' ends on ' . substr((string) $s['current_period_end'], 0, 10),
                'Renew under Billing to keep selling.', 'subscription', (int) $s['id'], '/billing', 'sub_expiring:' . $s['id'] . ':' . substr((string) $s['current_period_end'], 0, 10));
            $moved['reminders']++;
        }
        return $moved;
    }
}
