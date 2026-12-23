<?php
/**
 * Loss-prevention rules (Section 11F-9). Some alerts are raised inline at the moment of the event
 * (discount above threshold, excess voids/refunds, no-sale opens, cash over/short, large adjustments);
 * scan() runs every 15 minutes from cron and catches the rest by looking back over recent activity.
 * Every alert is de-duplicated by (shop_id, dedupe_key), so re-scanning never repeats an alert.
 */

declare(strict_types=1);

final class FraudService
{
    public const RULES = [
        'excess_voids' => 'Too many voids in one shift',
        'excess_refunds' => 'Too many refunds in one shift',
        'refund_no_original' => 'Refund with no original sale',
        'discount_threshold' => 'Discount above the threshold',
        'price_override' => 'Price changed at the till',
        'no_sale_open' => '"No sale" drawer openings',
        'after_hours_sale' => 'Sale outside opening hours',
        'credit_over_limit' => 'Customer credit above the limit',
        'revoked_device_sale' => 'Sale from a revoked till',
        'large_adjustment' => 'Large stock adjustment',
        'large_audit_variance' => 'Large stock-count variance',
        'cash_over_short' => 'Cash over / short at shift close',
        'refresh_reuse' => 'Sign-in token reused (possible theft)',
        'pin_bruteforce' => 'Repeated wrong PINs',
        'login_bruteforce' => 'Repeated failed sign-ins',
        'new_device' => 'Sign-in from a new device',
        'bad_device_proof' => 'Request with an invalid device proof',
    ];

    private static function alert(int $shopId, string $rule, string $severity, string $dedupe, array $details, ?int $userId = null, ?int $locationId = null,
                                  ?int $deviceId = null, ?string $entityType = null, ?int $entityId = null): int
    {
        return DB::insert('fraud_alerts', ['shop_id' => $shopId, 'rule_key' => $rule, 'severity' => $severity, 'user_id' => $userId, 'location_id' => $locationId,
            'device_id' => $deviceId, 'entity_type' => $entityType, 'entity_id' => $entityId, 'details' => Json::encode($details), 'dedupe_key' => mb_substr($dedupe, 0, 191)], true);
    }

    /** @return array<string,int> new alerts per rule */
    public static function scan(int $shopId, int $lookbackHours = 26): array
    {
        $since = Clock::plus(-$lookbackHours * 3600);
        $p = ['s' => $shopId, 'd' => $since];
        $new = array_fill_keys(array_keys(self::RULES), 0);
        $add = static function (string $rule, int $id) use (&$new): void {
            if ($id > 0) {
                $new[$rule]++;
            }
        };

        // Voids / refunds per shift.
        foreach (['void' => ['excess_voids', 'void_alert_per_shift'], 'refund' => ['excess_refunds', 'refund_alert_per_shift']] as $type => [$rule, $setting]) {
            $max = (int) Settings::get($shopId, $setting, 3);
            foreach (DB::all("SELECT shift_id, cashier_user_id, location_id, COUNT(*) n FROM sales WHERE shop_id = :s AND sale_type = '$type' AND created_at >= :d AND shift_id IS NOT NULL
                              GROUP BY shift_id, cashier_user_id, location_id HAVING n > :m", $p + ['m' => $max]) as $r) {
                $add($rule, self::alert($shopId, $rule, 'warning', "excess_{$type}s:" . $r['shift_id'], ['count' => (int) $r['n'], 'limit' => $max],
                    (int) $r['cashier_user_id'], (int) $r['location_id'], null, 'shift', (int) $r['shift_id']));
            }
        }
        foreach (DB::all("SELECT id, sale_no, cashier_user_id, location_id, total FROM sales WHERE shop_id = :s AND sale_type = 'refund' AND original_sale_id IS NULL AND created_at >= :d", $p) as $r) {
            $add('refund_no_original', self::alert($shopId, 'refund_no_original', 'critical', 'refund_no_orig:' . $r['id'], ['sale_no' => $r['sale_no'], 'total' => $r['total']],
                (int) $r['cashier_user_id'], (int) $r['location_id'], null, 'sale', (int) $r['id']));
        }
        $pct = (float) Settings::get($shopId, 'discount_threshold_pct', 10);
        foreach (DB::all("SELECT id, sale_no, cashier_user_id, approved_by_user_id, location_id, subtotal, discount_total FROM sales
                          WHERE shop_id = :s AND sale_type = 'sale' AND created_at >= :d AND discount_total > 0 AND discount_total * 100 > subtotal * :pct", $p + ['pct' => $pct]) as $r) {
            $add('discount_threshold', self::alert($shopId, 'discount_threshold', $r['approved_by_user_id'] ? 'info' : 'warning', 'discount:' . $r['id'],
                ['sale_no' => $r['sale_no'], 'subtotal' => $r['subtotal'], 'discount' => $r['discount_total'], 'threshold_pct' => $pct, 'approved_by_manager' => $r['approved_by_user_id'] !== null],
                (int) $r['cashier_user_id'], (int) $r['location_id'], null, 'sale', (int) $r['id']));
        }
        foreach (DB::all("SELECT i.sale_id, s.sale_no, s.cashier_user_id, s.location_id, i.name, i.unit_price, i.list_price FROM sale_items i JOIN sales s ON s.id = i.sale_id
                          WHERE i.shop_id = :s AND s.sale_type = 'sale' AND s.created_at >= :d AND i.list_price > 0 AND i.unit_price < i.list_price", $p) as $r) {
            $add('price_override', self::alert($shopId, 'price_override', 'warning', 'price_override:' . $r['sale_id'] . ':' . md5((string) $r['name']),
                ['sale_no' => $r['sale_no'], 'product' => $r['name'], 'list_price' => $r['list_price'], 'sold_at' => $r['unit_price']],
                (int) $r['cashier_user_id'], (int) $r['location_id'], null, 'sale', (int) $r['sale_id']));
        }
        if ((bool) Settings::get($shopId, 'opening_hours_alert', true)) {
            foreach (DB::all("SELECT s.id, s.sale_no, s.cashier_user_id, s.location_id, s.created_at, b.opening_time, b.closing_time FROM sales s JOIN branches b ON b.location_id = s.location_id
                              WHERE s.shop_id = :s AND s.sale_type = 'sale' AND s.created_at >= :d AND b.opening_time IS NOT NULL AND b.closing_time IS NOT NULL
                              AND (TIME(COALESCE(s.offline_created_at, s.created_at)) < SUBTIME(b.opening_time, '00:30:00') OR TIME(COALESCE(s.offline_created_at, s.created_at)) > ADDTIME(b.closing_time, '00:30:00'))", $p) as $r) {
                $add('after_hours_sale', self::alert($shopId, 'after_hours_sale', 'info', 'after_hours:' . $r['id'],
                    ['sale_no' => $r['sale_no'], 'at' => $r['created_at'], 'hours' => substr((string) $r['opening_time'], 0, 5) . '–' . substr((string) $r['closing_time'], 0, 5)],
                    (int) $r['cashier_user_id'], (int) $r['location_id'], null, 'sale', (int) $r['id']));
            }
        }
        foreach (DB::all('SELECT id, name, credit_limit, debt_balance FROM customers WHERE shop_id = :s AND credit_limit > 0 AND debt_balance > credit_limit', ['s' => $shopId]) as $r) {
            $add('credit_over_limit', self::alert($shopId, 'credit_over_limit', 'warning', 'credit_over:' . $r['id'] . ':' . $r['debt_balance'],
                ['customer' => $r['name'], 'limit' => $r['credit_limit'], 'balance' => $r['debt_balance']], null, null, null, 'customer', (int) $r['id']));
        }
        foreach (DB::all("SELECT s.id, s.sale_no, s.cashier_user_id, s.location_id, s.device_id, d.name FROM sales s JOIN devices d ON d.id = s.device_id
                          WHERE s.shop_id = :s AND s.created_at >= :d AND d.status = 'revoked' AND d.revoked_at IS NOT NULL AND COALESCE(s.offline_created_at, s.created_at) > d.revoked_at", $p) as $r) {
            $add('revoked_device_sale', self::alert($shopId, 'revoked_device_sale', 'critical', 'revoked_dev_sale:' . $r['id'], ['sale_no' => $r['sale_no'], 'device' => $r['name']],
                (int) $r['cashier_user_id'], (int) $r['location_id'], (int) $r['device_id'], 'sale', (int) $r['id']));
        }
        // Security events → alerts the shop owner can review in one place.
        foreach (DB::all("SELECT * FROM security_events WHERE shop_id = :s AND created_at >= :d AND event_type IN ('refresh_reuse','pin_bruteforce','login_bruteforce','new_device','bad_device_proof')", $p) as $e) {
            $sev = in_array($e['event_type'], ['refresh_reuse'], true) ? 'critical' : ($e['event_type'] === 'new_device' ? 'info' : 'warning');
            $add($e['event_type'], self::alert($shopId, $e['event_type'], $sev, 'sec:' . $e['id'], ['ip' => $e['ip'], 'user_agent' => $e['user_agent'], 'at' => $e['created_at']],
                $e['user_id'] !== null ? (int) $e['user_id'] : null, null, $e['device_id'] !== null ? (int) $e['device_id'] : null, 'security_event', (int) $e['id']));
        }
        $total = array_sum($new);
        $critical = (int) DB::value("SELECT COUNT(*) FROM fraud_alerts WHERE shop_id = :s AND severity = 'critical' AND status = 'open' AND created_at >= :d", ['s' => $shopId, 'd' => Clock::plus(-1200)]);
        if ($critical > 0) {
            NotificationService::toPermission($shopId, 'fraud.view', null, 'fraud.critical', $critical . ' critical loss-prevention alert(s)', 'Open Controls → Fraud alerts to review.',
                'fraud_alert', null, '/controls?tab=fraud', 'fraud_crit:' . gmdate('YmdH'));
        }
        return array_filter($new) + ['total' => $total];
    }
}
