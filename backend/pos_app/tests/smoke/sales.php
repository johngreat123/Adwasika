<?php
/**
 * Phase 4a smoke test: shifts, quote, checkout (cash / momo / credit / loyalty), manager
 * override, refund, void, debts, held sales, customers, tax, settings.
 *
 *   php tests/smoke/sales.php [base_url]
 *
 * Run against a freshly imported database (npm run db:reset).
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap.php';
require __DIR__ . '/ApiClient.php';
require __DIR__ . '/Smoke.php';

$base = $argv[1] ?? 'http://localhost/pos/backend/public_html/api';
$shop = 'melcom-demo';

function login(string $base, string $shop, string $email): ApiClient
{
    $c = new ApiClient($base);
    $r = $c->call('POST', '/v1/auth/login', ['shop' => $shop, 'identifier' => $email, 'password' => 'Password@123', 'device' => $c->device()]);
    $d = $r['body']['data'] ?? [];
    if (in_array($d['status'] ?? '', ['mfa_enroll_required', 'mfa_required'], true)) {
        $secret = $d['secret'] ?? null;
        if ($secret === null) {
            $row = DB::one("SELECT m.secret_enc FROM mfa_secrets m JOIN users u ON u.id = m.user_id WHERE u.email = :e", ['e' => $email]);
            $secret = $row ? Crypto::decrypt($row['secret_enc']) : '';
        }
        $r = $c->call('POST', '/v1/auth/mfa', ['challenge_token' => $d['challenge_token'] ?? '', 'code' => Totp::code($secret, Totp::currentStep())]);
        $d = $r['body']['data'] ?? [];
    }
    Smoke::check("login $email", isset($d['access_token']), $r['raw'] ?? null);
    $c->token = $d['access_token'] ?? null;
    return $c;
}

$cashier = login($base, $shop, 'cashier.accra@melcomdemo.test');
$ama = login($base, $shop, 'accra.manager@melcomdemo.test');
$owner = login($base, $shop, 'owner@melcomdemo.test');
$L = 2; // BR-ACC-001

$stock1 = fn (): string => (string) DB::value('SELECT qty FROM product_stock WHERE shop_id = 1 AND product_id = 1 AND location_id = 2');
$before1 = $stock1();

echo "== shift\n";
$r = $cashier->call('GET', "/v1/shifts/current?location_id=$L");
Smoke::check('no open shift', $r['status'] === 200 && $r['body']['data'] === null, $r['raw']);
$sale = fn (array $extra = []): array => $extra + ['location_id' => $L, 'client_uuid' => Uuid::v4(),
    'items' => [['product_id' => 1, 'qty' => '2'], ['product_id' => 2, 'qty' => '3']], 'payments' => [['method' => 'cash', 'amount' => '150.00']]];
$r = $cashier->call('POST', '/v1/sales', $sale(), ['idem' => Uuid::v4()]);
Smoke::status('checkout without shift → 409', $r, 409, 'SHIFT_NOT_OPEN');
$r = $cashier->call('POST', '/v1/shifts/open', ['location_id' => $L, 'opening_float' => '200.00', 'client_uuid' => Uuid::v4()], ['idem' => Uuid::v4()]);
Smoke::status('open shift', $r, 201);
$shiftId = (int) ($r['body']['data']['id'] ?? 0);
Smoke::check('expected cash hidden from cashier', !isset($r['body']['data']['figures']['expected_cash']), $r['raw']);
$r = $cashier->call('POST', '/v1/shifts/open', ['location_id' => $L, 'opening_float' => '100.00', 'client_uuid' => Uuid::v4()], ['idem' => Uuid::v4()]);
Smoke::status('second open shift refused', $r, 409, 'SHIFT_ALREADY_OPEN');

echo "== quote + checkout\n";
$r = $cashier->call('POST', '/v1/pos/quote', ['location_id' => $L, 'items' => [['product_id' => 1, 'qty' => '2'], ['product_id' => 2, 'qty' => '3']]]);
Smoke::check('quote total 126.00 incl. tax', $r['status'] === 200 && ($r['body']['data']['totals']['total'] ?? 0) === 12600 && ($r['body']['data']['totals']['tax_total'] ?? 0) > 0, $r['raw']);
$r = $cashier->call('POST', '/v1/sales', $sale(), ['idem' => Uuid::v4()]);
Smoke::check('cash sale 201, change 24.00', $r['status'] === 201 && ($r['body']['data']['sale']['change_given'] ?? -1) === 2400, $r['raw']);
$sale1 = (int) ($r['body']['data']['sale']['id'] ?? 0);
$sale1Items = $r['body']['data']['sale']['items'] ?? [];
Smoke::check('receipt has verify code + taxes', isset($r['body']['data']['verify_code']) && count($r['body']['data']['sale']['taxes'] ?? []) === 3, $r['raw']);
Smoke::check('cashier cannot see cost', !array_key_exists('cost_total', $r['body']['data']['sale'] ?? []), $r['raw']);
Smoke::check('stock reduced by 2', bccomp((string) ((float) $before1 - 2), (string) (float) $stock1(), 3) === 0, $stock1());

$u = Uuid::v4();
$body = $sale(['client_uuid' => $u]);
$r1 = $cashier->call('POST', '/v1/sales', $body, ['idem' => Uuid::v4()]);
$r2 = $cashier->call('POST', '/v1/sales', $body, ['idem' => Uuid::v4()]);
Smoke::check('same client_uuid → same sale', ($r1['body']['data']['sale']['id'] ?? 1) === ($r2['body']['data']['sale']['id'] ?? 2), $r2['raw']);

$r = $cashier->call('POST', '/v1/sales', $sale(['payments' => [['method' => 'cash', 'amount' => '100.00']]]), ['idem' => Uuid::v4()]);
Smoke::status('short payment → 422', $r, 422);
$r = $cashier->call('POST', '/v1/sales', $sale(['items' => [['product_id' => 1, 'qty' => '99999']], 'payments' => [['method' => 'cash', 'amount' => '9999999.00']]]), ['idem' => Uuid::v4()]);
Smoke::status('not enough stock → 409', $r, 409, 'INSUFFICIENT_STOCK');

echo "== customers + loyalty + momo\n";
$r = $owner->call('POST', '/v1/customers', ['name' => 'Abena Smoke', 'phone' => '0244123987', 'marketing_consent' => true]);
Smoke::status('owner creates customer', $r, 201);
$cust = (int) ($r['body']['data']['id'] ?? 0);
$r = $cashier->call('GET', '/v1/customers/lookup?phone=0244123987');
Smoke::check('lookup by phone', ($r['body']['data']['id'] ?? 0) === $cust, $r['raw']);
$r = $cashier->call('POST', '/v1/sales', $sale(['customer_id' => $cust, 'payments' => [['method' => 'momo', 'amount' => '126.00', 'momo_network' => 'mtn', 'reference' => 'MP' . random_int(100000, 999999)]]]), ['idem' => Uuid::v4()]);
Smoke::check('momo sale earns 12 points', $r['status'] === 201 && ($r['body']['data']['sale']['loyalty_points_earned'] ?? 0) === 12, $r['raw']);
$momoSale = (int) ($r['body']['data']['sale']['id'] ?? 0);
$r = $cashier->call('POST', '/v1/sales', $sale(['payments' => [['method' => 'credit', 'amount' => '126.00']]]), ['idem' => Uuid::v4()]);
Smoke::status('till refuses credit', $r, 422);
$r = $cashier->call('POST', '/v1/sales', $sale(['payments' => [['method' => 'card', 'amount' => '126.00']]]), ['idem' => Uuid::v4()]);
Smoke::status('till refuses card (cash/MoMo only)', $r, 422);
$r = $cashier->call('POST', '/v1/sales', $sale(['payments' => [['method' => 'momo', 'amount' => '100.00', 'momo_network' => 'telecel'], ['method' => 'cash', 'amount' => '30.00']]]), ['idem' => Uuid::v4()]);
Smoke::check('split MoMo + cash, change 4.00', $r['status'] === 201 && ($r['body']['data']['sale']['change_given'] ?? 0) === 400, $r['raw']);

echo "== discount override\n";
$u = Uuid::v4();
$disc = $sale(['client_uuid' => $u, 'cart_discount' => ['type' => 'percent', 'value' => '20']]);
$r = $cashier->call('POST', '/v1/sales', $disc, ['idem' => Uuid::v4()]);
Smoke::status('20% discount needs manager', $r, 403, 'OVERRIDE_REQUIRED');
$r = $cashier->call('POST', '/v1/auth/override', ['staff_no' => 'MEL-S002', 'pin' => '1470', 'action' => 'pos.discount', 'params' => ['client_uuid' => $u]]);
Smoke::check('manager PIN approves', $r['status'] === 200 && isset($r['body']['data']['override_token']), $r['raw']);
$tok = $r['body']['data']['override_token'] ?? '';
$r = $cashier->call('POST', '/v1/sales', $disc, ['idem' => Uuid::v4(), 'headers' => ['X-Override-Token: ' . $tok]]);
Smoke::check('discounted sale with override', $r['status'] === 201 && ($r['body']['data']['sale']['discount_total'] ?? 0) === 2520
    && ($r['body']['data']['sale']['approved_by']['id'] ?? 0) === 2, $r['raw']);
$r = $cashier->call('POST', '/v1/sales', $sale(['cart_discount' => ['type' => 'percent', 'value' => '20']]), ['idem' => Uuid::v4(), 'headers' => ['X-Override-Token: ' . $tok]]);
Smoke::check('override token single-use / bound', $r['status'] === 403, $r['raw']);

echo "== warehouse credit + debts\n";
$kofi = login($base, $shop, 'warehouse@melcomdemo.test');
$W = 1; // WH-TEMA-001
$whSale = fn (array $extra = []): array => $extra + ['location_id' => $W, 'client_uuid' => Uuid::v4(), 'customer_id' => $cust,
    'items' => [['product_id' => 1, 'qty' => '2'], ['product_id' => 2, 'qty' => '3']], 'payments' => [['method' => 'credit', 'amount' => '126.00']]];
$r = $kofi->call('POST', '/v1/sales', $whSale(), ['idem' => Uuid::v4()]);
Smoke::status('warehouse credit over limit (0) needs manager', $r, 403, 'OVERRIDE_REQUIRED');
$r = $owner->call('PATCH', "/v1/customers/$cust", ['credit_limit' => '500.00']);
Smoke::check('owner sets credit limit', $r['status'] === 200 && ($r['body']['data']['credit_limit'] ?? 0) === 50000, $r['raw']);
$r = $kofi->call('POST', '/v1/sales', $whSale(['payments' => [['method' => 'credit', 'amount' => '100.00'], ['method' => 'cash', 'amount' => '26.00']]]), ['idem' => Uuid::v4()]);
Smoke::status('warehouse part-credit sale (no shift needed)', $r, 201);
$creditSale = (int) ($r['body']['data']['sale']['id'] ?? 0);
$r = $kofi->call('GET', "/v1/customers/$cust/debts");
Smoke::check('debt balance 100.00', ($r['body']['data']['balance'] ?? 0) === 10000, $r['raw']);
$r = $owner->call('POST', "/v1/customers/$cust/debt-payments", ['amount' => '40.00', 'method' => 'cash', 'location_id' => $L, 'client_uuid' => Uuid::v4()], ['idem' => Uuid::v4()]);
Smoke::status('debt payment at a branch refused', $r, 422, 'WAREHOUSE_ONLY');
$r = $cashier->call('POST', "/v1/customers/$cust/debt-payments", ['amount' => '40.00', 'method' => 'cash', 'location_id' => $W, 'client_uuid' => Uuid::v4()], ['idem' => Uuid::v4()]);
Smoke::status('cashier cannot collect debt', $r, 403);
$r = $kofi->call('POST', "/v1/customers/$cust/debt-payments", ['amount' => '40.00', 'method' => 'momo', 'momo_network' => 'mtn', 'location_id' => $W, 'client_uuid' => Uuid::v4()], ['idem' => Uuid::v4()]);
Smoke::check('warehouse collects 40 → balance 60.00', $r['status'] === 200 && ($r['body']['data']['balance'] ?? 0) === 6000, $r['raw']);
$r = $kofi->call('POST', "/v1/customers/$cust/debt-payments", ['amount' => '100.00', 'method' => 'cash', 'location_id' => $W, 'client_uuid' => Uuid::v4()], ['idem' => Uuid::v4()]);
Smoke::status('overpay debt → 422', $r, 422);
$r = $ama->call('GET', '/v1/debts/ageing');
Smoke::check('ageing report', $r['status'] === 200 && in_array(6000, array_column($r['body']['data']['customers'] ?? [], 'total'), true), $r['raw']);

echo "== refund + void\n";
$r = $cashier->call('POST', "/v1/sales/$sale1/refund", ['reason' => 'Damaged tin', 'client_uuid' => Uuid::v4(), 'lines' => [['sale_item_id' => $sale1Items[0]['id'] ?? 0, 'qty' => '1']]], ['idem' => Uuid::v4()]);
Smoke::status('cashier refund needs manager', $r, 403, 'OVERRIDE_REQUIRED');
$r = $cashier->call('POST', '/v1/auth/override', ['staff_no' => 'MEL-S002', 'pin' => '1470', 'action' => 'sale.refund', 'params' => ['sale_id' => $sale1]]);
$tok = $r['body']['data']['override_token'] ?? '';
$r = $cashier->call('POST', "/v1/sales/$sale1/refund", ['reason' => 'Damaged tin', 'client_uuid' => Uuid::v4(), 'lines' => [['sale_item_id' => $sale1Items[0]['id'] ?? 0, 'qty' => '1']]],
    ['idem' => Uuid::v4(), 'headers' => ['X-Override-Token: ' . $tok]]);
Smoke::check('refund 1 × Milo = -45.00', $r['status'] === 201 && ($r['body']['data']['sale']['total'] ?? 0) === -4500, $r['raw']);
$r = $ama->call('GET', "/v1/sales/$sale1");
Smoke::check('remaining qty 1 on line 1', ($r['body']['data']['items'][0]['remaining_qty'] ?? '') === '1.000' && count($r['body']['data']['reversals'] ?? []) === 1, $r['raw']);
$r = $ama->call('POST', "/v1/sales/$sale1/void", ['reason' => 'Test', 'client_uuid' => Uuid::v4()], ['idem' => Uuid::v4()]);
Smoke::status('void after refund refused', $r, 409, 'ALREADY_REFUNDED');
$r = $ama->call('POST', "/v1/sales/$momoSale/void", ['reason' => 'Customer changed mind', 'client_uuid' => Uuid::v4()], ['idem' => Uuid::v4()]);
Smoke::check('manager voids momo sale', $r['status'] === 201 && ($r['body']['data']['sale']['sale_type'] ?? '') === 'void', $r['raw']);
$r = $ama->call('GET', "/v1/customers/$cust/loyalty");
Smoke::check('loyalty reversed on void (12 + 2 − 12 = 2)', $r['status'] === 200 && ($r['body']['data']['points'] ?? -1) === 2, $r['raw']);
$r = $ama->call('POST', "/v1/sales/$creditSale/void", ['reason' => 'Wrong customer', 'client_uuid' => Uuid::v4()], ['idem' => Uuid::v4()]);
Smoke::status('branch manager cannot touch warehouse sale', $r, 403);
$r = $owner->call('POST', "/v1/sales/$creditSale/void", ['reason' => 'Wrong customer', 'client_uuid' => Uuid::v4()], ['idem' => Uuid::v4()]);
Smoke::status('owner voids warehouse credit sale', $r, 201);
$r = $owner->call('GET', "/v1/customers/$cust/debts");
Smoke::check('debt cleared by void (40 paid → 0 left)', ($r['body']['data']['balance'] ?? -1) === 0, $r['raw']);

echo "== held sales\n";
$r = $cashier->call('POST', '/v1/held-sales', ['location_id' => $L, 'client_uuid' => Uuid::v4(), 'label' => 'Lady in red', 'items' => [['product_id' => 3, 'qty' => '4']], 'total_preview' => '26.00']);
Smoke::status('park sale', $r, 201);
$held = (int) ($r['body']['data']['id'] ?? 0);
$r = $cashier->call('GET', "/v1/held-sales?location_id=$L");
Smoke::check('list parked', count($r['body']['data'] ?? []) === 1, $r['raw']);
$r = $cashier->call('POST', "/v1/held-sales/$held/resume", []);
Smoke::check('resume parked', $r['status'] === 200 && ($r['body']['data']['cart']['items'][0]['product_id'] ?? 0) === 3, $r['raw']);
$r = $cashier->call('POST', "/v1/held-sales/$held/resume", []);
Smoke::status('resume twice → 409', $r, 409);

echo "== sales list / receipt / lookup\n";
$r = $cashier->call('GET', "/v1/sales?location_id=$L");
Smoke::check('cashier sees own sales', $r['status'] === 200 && ($r['body']['meta']['total'] ?? 0) >= 6, $r['raw']);
$r = $owner->call('GET', '/v1/sales?type=refund');
Smoke::check('owner filters refunds', $r['status'] === 200 && ($r['body']['meta']['total'] ?? 0) === 1 && isset($r['body']['meta']['totals']['profit']), $r['raw']);
$r = $owner->call('GET', "/v1/sales/$sale1/receipt");
Smoke::check('receipt', $r['status'] === 200 && ($r['body']['data']['shop']['name'] ?? '') !== '', $r['raw']);
$no = $r['body']['data']['sale']['sale_no'] ?? '';
$r = $cashier->call('GET', '/v1/sales/lookup?sale_no=' . urlencode($no));
Smoke::check('lookup by receipt no', ($r['body']['data']['id'] ?? 0) === $sale1, $r['raw']);
$r = $cashier->call('POST', "/v1/sales/$sale1/sms-receipt", ['phone' => '0244123987']);
Smoke::status('sms receipt queued', $r, 200);

echo "== shift close\n";
$r = $cashier->call('POST', "/v1/shifts/$shiftId/cash-movements", ['type' => 'drop', 'amount' => '100.00', 'reason' => 'Safe drop', 'client_uuid' => Uuid::v4()], ['idem' => Uuid::v4()]);
Smoke::status('cash drop', $r, 200);
$r = $cashier->call('POST', "/v1/shifts/$shiftId/cash-movements", ['type' => 'payout', 'amount' => '10.00', 'reason' => 'Water', 'client_uuid' => Uuid::v4()], ['idem' => Uuid::v4()]);
Smoke::status('payout needs manager', $r, 403, 'OVERRIDE_REQUIRED');
$r = $ama->call('GET', "/v1/shifts/$shiftId/x-report");
$expected = (int) ($r['body']['data']['figures']['expected_cash'] ?? 0);
Smoke::check('manager X-report shows expected', $r['status'] === 200 && $expected > 0, $r['raw']);
$r = $cashier->call('POST', "/v1/shifts/$shiftId/close", ['counted_cash' => Money::format($expected - 2500)], ['idem' => Uuid::v4()]);
Smoke::check('close short 25.00 → signoff required', $r['status'] === 200 && ($r['body']['data']['over_short'] ?? 0) === -2500 && ($r['body']['data']['signoff_required'] ?? false) === true, $r['raw']);
$r = $cashier->call('POST', "/v1/shifts/$shiftId/signoff", ['note' => 'self']);
Smoke::check('cashier cannot sign off', $r['status'] === 403, $r['raw']);
$r = $ama->call('POST', "/v1/shifts/$shiftId/signoff", ['note' => 'Counted twice, coins missing']);
Smoke::status('manager signs off', $r, 200);

echo "== tax + settings\n";
$r = $owner->call('GET', '/v1/tax-components');
Smoke::check('tax components', count($r['body']['data'] ?? []) === 4, $r['raw']);
$r = $owner->call('GET', '/v1/tax-classes');
Smoke::check('tax classes', count($r['body']['data'] ?? []) === 4, $r['raw']);
$r = $owner->call('GET', '/v1/settings');
Smoke::check('settings', isset($r['body']['data']['settings']['loyalty']), $r['raw']);
$r = $owner->call('PATCH', '/v1/settings', ['discount_threshold_pct' => 15, 'loyalty' => ['earn_per_amount' => '5.00']]);
Smoke::check('update settings', $r['status'] === 200 && ($r['body']['data']['settings']['discount_threshold_pct'] ?? 0) === 15
    && ($r['body']['data']['settings']['loyalty']['earn_per_amount'] ?? '') === '5.00', $r['raw']);
$r = $owner->call('PATCH', '/v1/settings', ['bogus' => 1]);
Smoke::status('unknown setting → 422', $r, 422);
$r = $owner->call('PATCH', '/v1/shop', ['tin' => 'C0001234567', 'receipt_footer' => 'Thank you for shopping!']);
Smoke::check('update shop profile', $r['status'] === 200 && ($r['body']['data']['tin'] ?? '') === 'C0001234567', $r['raw']);
$r = $cashier->call('PATCH', '/v1/settings', ['discount_threshold_pct' => 50]);
Smoke::status('cashier cannot change settings', $r, 403);

echo "== integrity\n";
$bad = (int) DB::value('SELECT COUNT(*) FROM product_stock ps WHERE ps.shop_id = 1 AND ps.qty <> (SELECT COALESCE(SUM(m.qty_change), 0) FROM stock_movements m WHERE m.shop_id = 1 AND m.product_id = ps.product_id AND m.location_id = ps.location_id)');
Smoke::check('stock ledger reconciles', $bad === 0, $bad);
$sumBad = (int) DB::value('SELECT COUNT(*) FROM sales s WHERE s.shop_id = 1 AND s.total <> (SELECT COALESCE(SUM(i.line_total), 0) FROM sale_items i WHERE i.sale_id = s.id)');
Smoke::check('sale totals = Σ lines', $sumBad === 0, $sumBad);
$payBad = (int) DB::value("SELECT COUNT(*) FROM sales s WHERE s.shop_id = 1 AND s.total <> (SELECT COALESCE(SUM(p.amount), 0) FROM sale_payments p WHERE p.sale_id = s.id)");
Smoke::check('sale totals = Σ payments', $payBad === 0, $payBad);
$r = $owner->call('GET', '/v1/dashboard');
Smoke::check('dashboard reflects sales', $r['status'] === 200, $r['raw']);

Smoke::finish();
