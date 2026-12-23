<?php
/**
 * Sales engine (spec Section 8): quote, checkout, void, refund.
 *
 * - Prices always come from the server (products.sell_price); a different unit_price is a
 *   price override and needs pos.price_override or a manager override token.
 * - Discounts above the shop threshold (discount_threshold_pct) need pos.discount_override
 *   or a manager override token bound to this sale's client_uuid.
 * - Tax is computed with TaxCalculator (identical to the JS calculator).
 * - Payments must cover the total exactly; cash may be over-tendered (change is given).
 * - Credit sales create a customer_debts row; loyalty earn/redeem is written to the ledger.
 * - Stock leaves through StockService::move only.
 * - Replays with the same client_uuid return the existing sale (natural idempotency key).
 */

declare(strict_types=1);

final class SaleService
{
    public const METHODS = ['cash', 'momo', 'card', 'credit', 'loyalty', 'bank'];
    /** What a branch till accepts (counter sale: scan, total, pay). */
    public const BRANCH_METHODS = ['cash', 'momo'];
    /** What the warehouse accepts (wholesale / credit customers). */
    public const WAREHOUSE_METHODS = ['cash', 'momo', 'bank', 'credit'];

    /** Tax components for every tax class of the shop: class_id => [treatment, code, components[]]. */
    public static function taxClasses(TenantRepository $t): array
    {
        $comps = [];
        foreach ($t->all('SELECT * FROM tax_components WHERE shop_id = :shop_id AND is_active = 1 AND deleted_at IS NULL') as $c) {
            $comps[(int) $c['id']] = [
                'id' => (int) $c['id'], 'code' => $c['code'], 'name' => $c['name'], 'rate' => $c['rate'],
                'rate_ppm' => Money::percentToPpm((string) $c['rate']), 'calc_base' => $c['calc_base'],
                'compound_on_id' => $c['compound_on_id'] !== null ? (int) $c['compound_on_id'] : null, 'sort_order' => (int) $c['sort_order'],
            ];
        }
        $out = [];
        foreach ($t->all('SELECT * FROM tax_classes WHERE shop_id = :shop_id AND deleted_at IS NULL') as $cl) {
            $out[(int) $cl['id']] = ['code' => $cl['code'], 'treatment' => $cl['treatment'], 'components' => []];
        }
        foreach ($t->all('SELECT tax_class_id, tax_component_id FROM tax_class_components WHERE shop_id = :shop_id') as $r) {
            if (isset($out[(int) $r['tax_class_id']], $comps[(int) $r['tax_component_id']])) {
                $out[(int) $r['tax_class_id']]['components'][] = $comps[(int) $r['tax_component_id']];
            }
        }
        return $out;
    }

    /** Parse {type, value} discount input into the calculator form. */
    private static function discount(?array $d, string $field): ?array
    {
        if ($d === null || !isset($d['type']) || ($d['value'] ?? '') === '' || $d['value'] === null) {
            return null;
        }
        if ($d['type'] === 'percent') {
            $v = Validator::make(['v' => $d['value']], ['v' => 'required|percent'])['v'];
            $ppm = Money::percentToPpm($v);
            return $ppm > 0 ? ['type' => 'percent', 'ppm' => $ppm, 'raw' => $v] : null;
        }
        if ($d['type'] === 'amount') {
            $v = Validator::make(['v' => $d['value']], ['v' => 'required|money'])['v'];
            $p = Money::toPesewas($v);
            return $p > 0 ? ['type' => 'amount', 'value' => $p, 'raw' => $v] : null;
        }
        throw ValidationException::field($field . '.type', 'Discount type must be amount or percent.');
    }

    /**
     * Price a cart. Returns calculator output plus product snapshots and the list of approvals needed.
     * @param array $items [{product_id, qty, unit_price?, discount?}]
     */
    public static function price(AuthContext $ctx, TenantRepository $t, int $locationId, array $items, ?array $cartDiscount, bool $checkStock = false): array
    {
        $shopId = $ctx->shopId();
        $classes = self::taxClasses($t);
        $inclusive = Settings::bool($shopId, 'prices_include_tax');
        $lines = [];
        $snap = [];
        $needs = [];
        foreach (array_values($items) as $i => $it) {
            $p = $t->one('SELECT * FROM products WHERE shop_id = :shop_id AND id = :id AND deleted_at IS NULL', ['id' => (int) $it['product_id']]);
            if ($p === null) {
                throw ValidationException::field("items.$i.product_id", 'Product not found.');
            }
            if ($p['status'] !== 'active') {
                throw ValidationException::field("items.$i.product_id", $p['name'] . ' is not active for sale.');
            }
            $qm = Money::qtyToMilli($it['qty']);
            if ($qm <= 0) {
                throw ValidationException::field("items.$i.qty", 'Quantity must be greater than zero.');
            }
            if (!(int) $p['is_weighed'] && $qm % 1000 !== 0) {
                throw ValidationException::field("items.$i.qty", $p['name'] . ' is sold in whole units.');
            }
            $list = Money::toPesewas((string) $p['sell_price']);
            $unit = $list;
            $overridden = false;
            if (isset($it['unit_price']) && $it['unit_price'] !== null && $it['unit_price'] !== '') {
                $unit = Money::toPesewas(Validator::make(['v' => $it['unit_price']], ['v' => 'required|money'])['v']);
                if ($unit !== $list) {
                    $overridden = true;
                    if (!$ctx->can('pos.price_override')) {
                        $needs['pos.price_override'] = true;
                    }
                }
            }
            $ld = self::discount($it['discount'] ?? null, "items.$i.discount");
            if ($ld !== null && !(int) $p['allow_discount']) {
                throw ValidationException::field("items.$i.discount", $p['name'] . ' cannot be discounted.');
            }
            $class = $classes[(int) $p['tax_class_id']] ?? ['code' => 'standard', 'treatment' => 'exempt', 'components' => []];
            $lines[$i] = [
                'unit_price' => $unit, 'qty_milli' => $qm, 'line_discount' => $ld, 'allow_discount' => (bool) (int) $p['allow_discount'],
                'treatment' => $class['treatment'], 'components' => $class['components'],
            ];
            $snap[$i] = ['product' => $p, 'list_price' => $list, 'unit_price' => $unit, 'overridden' => $overridden, 'qty_milli' => $qm,
                'class_code' => $class['code'], 'treatment' => $class['treatment'], 'discount' => $ld];
        }
        $cd = self::discount($cartDiscount, 'cart_discount');
        $calc = TaxCalculator::calculate($lines, $cd, $inclusive);

        if ($calc['totals']['discount_total'] > 0) {
            if (!$ctx->can('pos.discount') && !$ctx->can('pos.discount_override')) {
                $needs['pos.discount'] = true;
            }
            $threshold = Money::percentToPpm((string) Settings::get($shopId, 'discount_threshold_pct', 10));
            $base = max(1, $calc['totals']['subtotal']);
            $pct = Money::mulDiv($calc['totals']['discount_total'], Money::PPM, $base);
            if ($pct > $threshold && !$ctx->can('pos.discount_override')) {
                $needs['pos.discount'] = true;
            }
        }
        $stock = [];
        foreach ($snap as $i => $s) {
            $pid = (int) $s['product']['id'];
            $stock[$pid] = ($stock[$pid] ?? 0) + $s['qty_milli'];
        }
        $short = [];
        if ($checkStock && !Settings::bool($shopId, 'allow_negative_stock')) {
            foreach ($stock as $pid => $need) {
                $have = StockService::onHand($shopId, $pid, $locationId);
                if ($have < $need) {
                    $name = '';
                    foreach ($snap as $s) {
                        if ((int) $s['product']['id'] === $pid) {
                            $name = $s['product']['name'];
                        }
                    }
                    $short[] = ['product_id' => $pid, 'name' => $name, 'available' => Money::milliToQty(max(0, $have)), 'requested' => Money::milliToQty($need)];
                }
            }
        }
        return ['calc' => $calc, 'snap' => $snap, 'cart_discount' => $cd, 'inclusive' => $inclusive, 'needs' => array_keys($needs), 'short' => $short];
    }

    /** Present the result of price() for the POS screen (pesewas integers). */
    public static function presentQuote(array $q): array
    {
        $lines = [];
        foreach ($q['snap'] as $i => $s) {
            $c = $q['calc']['lines'][$i];
            $lines[] = [
                'product_id' => (int) $s['product']['id'], 'name' => $s['product']['name'], 'sku' => $s['product']['sku'], 'unit' => $s['product']['unit'],
                'qty' => Money::milliToQty($s['qty_milli']), 'unit_price' => $s['unit_price'], 'list_price' => $s['list_price'],
                'price_overridden' => $s['overridden'], 'gross' => $c['gross'], 'line_discount' => $c['line_discount'],
                'cart_discount_alloc' => $c['cart_discount_alloc'], 'net' => $c['net'], 'tax' => $c['tax'], 'total' => $c['total'],
                'tax_treatment' => $s['treatment'],
            ];
        }
        return [
            'lines' => $lines,
            'totals' => $q['calc']['totals'],
            'taxes' => array_map(static fn (array $x): array => ['code' => $x['code'], 'name' => $x['name'], 'rate' => Money::milliToQty(intdiv($x['rate_ppm'], 10)),
                'taxable' => $x['taxable'], 'tax' => $x['tax']], $q['calc']['taxes']),
            'prices_include_tax' => $q['inclusive'],
            'approvals_needed' => $q['needs'],
            'short_stock' => $q['short'],
        ];
    }

    /** Open shift for this user/till at the location, or null. */
    public static function openShift(AuthContext $ctx, TenantRepository $t, int $locationId): ?array
    {
        if ($ctx->deviceId !== null) {
            $s = $t->one("SELECT * FROM shifts WHERE shop_id = :shop_id AND device_id = :d AND status = 'open'", ['d' => $ctx->deviceId]);
            if ($s !== null && (int) $s['location_id'] === $locationId) {
                return $s;
            }
        }
        return $t->one("SELECT * FROM shifts WHERE shop_id = :shop_id AND user_id = :u AND location_id = :l AND status = 'open' ORDER BY id DESC LIMIT 1",
            ['u' => $ctx->userIdOrFail(), 'l' => $locationId]);
    }

    /**
     * Checkout. $in is the validated body. Returns the sale id.
     */
    public static function checkout(AuthContext $ctx, array $in, ?string $overrideToken, string $channel = 'online'): int
    {
        $t = $ctx->tenant();
        $shopId = $ctx->shopId();
        $userId = $ctx->userIdOrFail();
        $locationId = (int) $in['location_id'];

        if (($existing = $t->value('SELECT id FROM sales WHERE shop_id = :shop_id AND client_uuid = :u', ['u' => $in['client_uuid']])) !== null) {
            return (int) $existing;
        }
        $loc = $t->findOrFail('locations', $locationId, 'Location');
        if (!(int) $loc['is_active']) {
            throw new UnprocessableException('This location is deactivated.', 'LOCATION_INACTIVE');
        }
        $isBranch = $loc['type'] === 'branch';
        // Branch tills take cash or MoMo only. Credit (pay later) is handled by the warehouse.
        $allowed = $isBranch ? self::BRANCH_METHODS : self::WAREHOUSE_METHODS;
        foreach ($in['payments'] as $i => $p) {
            if (!in_array($p['method'], $allowed, true)) {
                throw ValidationException::field("payments.$i.method", $isBranch
                    ? 'The till takes cash or MoMo only. Credit customers are served by the warehouse.'
                    : 'The warehouse takes cash, MoMo, bank transfer or credit.');
            }
        }
        if ($isBranch && (int) ($in['loyalty_redeem_points'] ?? 0) > 0) {
            throw ValidationException::field('loyalty_redeem_points', 'Points cannot be used at the till.');
        }

        $offline = $channel === 'offline_sync';
        $shift = self::openShift($ctx, $t, $locationId);
        if ($offline && $shift === null && !empty($in['shift_id'])) {
            $shift = $t->one('SELECT * FROM shifts WHERE shop_id = :shop_id AND id = :id AND location_id = :l', ['id' => (int) $in['shift_id'], 'l' => $locationId]);
        }
        // Offline sales already happened at the counter: never refuse them for a missing shift.
        if ($shift === null && $isBranch && !$offline && $ctx->can('shift.open')) {
            throw new ConflictException('Open a shift (count your opening float) before selling.', 'SHIFT_NOT_OPEN');
        }
        // Shift time over: the till signs the cashier out at zero; the server refuses online sales after the grace period.
        if ($shift !== null && !$offline && $isBranch && ShiftSchedule::isPastGrace($shopId, $shift)) {
            throw new ConflictException('Your shift time is over. Close the shift, or ask a manager to extend it.', 'SHIFT_TIME_OVER',
                ['shift_id' => (int) $shift['id'], 'ended_at' => Clock::iso((string) $shift['scheduled_end'])]);
        }

        $q = self::price($ctx, $t, $locationId, $in['items'], $in['cart_discount'] ?? null);
        $tot = $q['calc']['totals'];
        $total = $tot['total'];

        // ---------- customer, loyalty, credit
        $customer = null;
        if (!empty($in['customer_id'])) {
            $customer = $t->one('SELECT * FROM customers WHERE shop_id = :shop_id AND id = :id AND deleted_at IS NULL FOR UPDATE', ['id' => (int) $in['customer_id']]);
            if ($customer === null) {
                throw ValidationException::field('customer_id', 'Customer not found.');
            }
        }
        $loyalty = Settings::get($shopId, 'loyalty', Settings::DEFAULTS['loyalty']);
        $redeemPts = (int) ($in['loyalty_redeem_points'] ?? 0);
        $redeemValue = 0;
        if ($redeemPts > 0) {
            if ($customer === null) {
                throw ValidationException::field('loyalty_redeem_points', 'Choose a customer to redeem points.');
            }
            if (empty($loyalty['enabled'])) {
                throw ValidationException::field('loyalty_redeem_points', 'Loyalty is switched off for this shop.');
            }
            if (!$ctx->can('pos.loyalty_redeem')) {
                throw new ForbiddenException('You cannot redeem loyalty points.', 'PERMISSION_DENIED', ['permission' => 'pos.loyalty_redeem']);
            }
            if ($redeemPts > (int) $customer['loyalty_points']) {
                throw ValidationException::field('loyalty_redeem_points', 'The customer only has ' . $customer['loyalty_points'] . ' points.');
            }
            $redeemValue = Money::lineAmount(Money::toPesewas((string) $loyalty['redeem_point_value']), $redeemPts * 1000);
            if ($redeemValue > $total) {
                throw ValidationException::field('loyalty_redeem_points', 'Points are worth more than the bill. Redeem fewer points.');
            }
        }

        // ---------- payments
        $payments = [];
        $nonCash = $redeemValue;
        $cashTendered = 0;
        $hasCash = false;
        $credit = 0;
        foreach ($in['payments'] as $i => $p) {
            $amt = Money::toPesewas($p['amount']);
            if ($p['method'] === 'loyalty') {
                throw ValidationException::field("payments.$i.method", 'Use loyalty_redeem_points to pay with points.');
            }
            if ($p['method'] === 'cash') {
                $hasCash = true;
                $cashTendered += $amt;
                continue;
            }
            if ($p['method'] === 'momo' && empty($p['momo_network'])) {
                throw ValidationException::field("payments.$i.momo_network", 'Choose the MoMo network.');
            }
            if ($p['method'] === 'credit') {
                $credit += $amt;
            }
            $nonCash += $amt;
            $payments[] = $p + ['applied' => $amt];
        }
        if ($nonCash > $total) {
            throw ValidationException::field('payments', 'Card, MoMo and credit payments add up to more than the bill.');
        }
        $cashDue = $total - $nonCash;
        if ($cashDue > 0 && $cashTendered < $cashDue) {
            throw ValidationException::field('payments', 'Payment is short by ₵' . Money::format($cashDue - $cashTendered) . '.');
        }
        if (!$hasCash && $cashDue !== 0) {
            throw ValidationException::field('payments', 'Payments do not add up to the bill.');
        }
        $change = $hasCash ? $cashTendered - $cashDue : 0;
        if ($hasCash && $cashDue === 0 && $cashTendered > 0) {
            throw ValidationException::field('payments', 'No cash is due on this bill.');
        }

        $needs = $q['needs'];
        if ($credit > 0) {
            if ($customer === null) {
                throw ValidationException::field('customer_id', 'Choose a customer for a credit (pay later) sale.');
            }
            if (!$ctx->can('pos.credit_sale')) {
                throw new ForbiddenException('You cannot make credit sales.', 'PERMISSION_DENIED', ['permission' => 'pos.credit_sale']);
            }
            $limit = Money::toPesewas((string) $customer['credit_limit']);
            $balance = Money::toPesewas((string) $customer['debt_balance']);
            if ($balance + $credit > $limit) {
                $needs[] = 'pos.credit_limit';
            }
        }

        $override = null;
        $offlineFlags = [];
        if ($needs && $offline && $overrideToken === null) {
            // The till enforced the same limits; anything above them is recorded and flagged, not refused.
            $offlineFlags[] = 'unapproved:' . implode(',', $needs);
            $needs = [];
        }
        if ($needs) {
            $action = in_array('pos.price_override', $needs, true) ? 'pos.price_override' : (in_array('pos.discount', $needs, true) ? 'pos.discount' : 'pos.credit_limit');
            if ($overrideToken === null) {
                throw new ForbiddenException('A manager must approve this sale (' . implode(', ', $needs) . ').', 'OVERRIDE_REQUIRED',
                    ['action' => $action, 'params' => ['client_uuid' => $in['client_uuid']], 'needs' => $needs]);
            }
            $override = OverrideService::consume($ctx, $overrideToken, $action, ['client_uuid' => $in['client_uuid']]);
        }

        // ---------- cost, profit, loyalty earn
        $costTotal = 0;
        foreach ($q['snap'] as $s) {
            $costTotal += Money::lineAmount(Money::toPesewas((string) $s['product']['buy_price']), $s['qty_milli']);
        }
        $earn = 0;
        if ($customer !== null && !empty($loyalty['enabled'])) {
            $per = Money::toPesewas((string) $loyalty['earn_per_amount']);
            $base = ($loyalty['earn_on'] ?? 'total') === 'net' ? $tot['net_total'] : $total;
            $base = max(0, $base - $redeemValue - $credit);
            if ($per > 0) {
                $earn = intdiv($base, $per) * (int) ($loyalty['points_per_earn'] ?? 1);
            }
        }

        $saleNo = SequenceService::nextSaleNo($shopId);
        $offlineAt = null;
        if ($offline && !empty($in['offline_created_at'])) {
            $ts = strtotime((string) $in['offline_created_at']);
            // Accept device clocks up to offline_max_hours in the past and 10 minutes ahead.
            $maxAge = 3600 * max(1, (int) Settings::get($shopId, 'offline_max_hours', 72));
            if ($ts !== false && $ts <= Clock::ts() + 600 && $ts >= Clock::ts() - $maxAge) {
                $offlineAt = date('Y-m-d H:i:s', min($ts, Clock::ts()));
            }
        }
        $bizDate = $offlineAt !== null ? substr($offlineAt, 0, 10) : Clock::today();
        $now = Clock::now();
        $saleId = $t->insert('sales', [
            'sale_no' => $saleNo, 'sale_type' => 'sale', 'location_id' => $locationId, 'device_id' => $ctx->deviceId,
            'shift_id' => $shift !== null ? (int) $shift['id'] : null, 'cashier_user_id' => $userId,
            'approved_by_user_id' => $override['approver_user_id'] ?? null, 'override_token_id' => $override['token_id'] ?? null,
            'customer_id' => $customer !== null ? (int) $customer['id'] : null, 'client_uuid' => $in['client_uuid'],
            'client_ref' => $in['client_ref'] ?? null, 'channel' => $channel,
            'offline_created_at' => $offlineAt, 'device_signature' => $in['device_signature'] ?? null,
            'prices_include_tax' => $q['inclusive'] ? 1 : 0,
            'subtotal' => Money::format($tot['subtotal']), 'line_discount_total' => Money::format($tot['line_discount_total']),
            'cart_discount_type' => $q['cart_discount']['type'] ?? null, 'cart_discount_value' => $q['cart_discount']['raw'] ?? null,
            'cart_discount_total' => Money::format($tot['cart_discount_total']), 'discount_total' => Money::format($tot['discount_total']),
            'net_total' => Money::format($tot['net_total']), 'tax_total' => Money::format($tot['tax_total']), 'total' => Money::format($total),
            'amount_paid' => Money::format($total + $change), 'change_given' => Money::format($change),
            'cost_total' => Money::format($costTotal), 'profit_total' => Money::format($tot['net_total'] - $costTotal),
            'loyalty_points_earned' => $earn, 'loyalty_points_redeemed' => $redeemPts,
            'notes' => $in['notes'] ?? null, 'verify_key_id' => Crypto::currentReceiptKeyId(), 'public_token' => bin2hex(random_bytes(16)),
            'public_token_expires_at' => date('Y-m-d H:i:s', Clock::ts() + 180 * 86400),
            'business_date' => $bizDate, 'created_at' => $offline && $offlineAt !== null ? $offlineAt : $now, 'synced_at' => $channel === 'offline_sync' ? $now : null,
        ]);

        $stockLines = [];
        foreach ($q['snap'] as $i => $s) {
            $c = $q['calc']['lines'][$i];
            $p = $s['product'];
            $unitCost = Money::toPesewas((string) $p['buy_price']);
            $breakdown = [];
            foreach ($q['calc']['lines'][$i]['taxes'] as $cid => $amt) {
                foreach ($q['calc']['taxes'] as $tx) {
                    if ($tx['component_id'] === $cid) {
                        $breakdown[] = ['code' => $tx['code'], 'rate' => Money::milliToQty(intdiv($tx['rate_ppm'], 10)), 'amount' => Money::format($amt)];
                    }
                }
            }
            $t->insert('sale_items', [
                'sale_id' => $saleId, 'line_no' => $i + 1, 'product_id' => (int) $p['id'], 'sku' => $p['sku'], 'barcode' => $p['barcode'],
                'name' => $p['name'], 'unit' => $p['unit'], 'qty' => Money::milliToQty($s['qty_milli']),
                'unit_price' => Money::format($s['unit_price']), 'list_price' => Money::format($s['list_price']), 'price_overridden' => $s['overridden'] ? 1 : 0,
                'line_gross' => Money::format($c['gross']), 'line_discount_type' => $s['discount']['type'] ?? null, 'line_discount_value' => $s['discount']['raw'] ?? null,
                'line_discount' => Money::format($c['line_discount']), 'cart_discount_alloc' => Money::format($c['cart_discount_alloc']),
                'net_amount' => Money::format($c['net']), 'tax_amount' => Money::format($c['tax']), 'line_total' => Money::format($c['total']),
                'unit_cost' => Money::format($unitCost), 'cost_total' => Money::format(Money::lineAmount($unitCost, $s['qty_milli'])),
                'tax_class_code' => $s['class_code'], 'tax_treatment' => $s['treatment'], 'tax_breakdown' => $breakdown ? Json::encode($breakdown) : null,
            ]);
            $stockLines[] = ['product_id' => (int) $p['id'], 'location_id' => $locationId, 'qty_milli' => -$s['qty_milli'], 'unit_cost' => $unitCost];
        }
        foreach ($q['calc']['taxes'] as $tx) {
            $t->insert('sale_taxes', [
                'sale_id' => $saleId, 'tax_component_id' => $tx['component_id'], 'code' => $tx['code'], 'name' => $tx['name'],
                'rate' => number_format($tx['rate_ppm'] / 10000, 4, '.', ''), 'taxable_amount' => Money::format($tx['taxable']), 'tax_amount' => Money::format($tx['tax']),
            ]);
        }
        if ($hasCash && $cashDue > 0) {
            $t->insert('sale_payments', ['sale_id' => $saleId, 'client_payment_uuid' => Uuid::v4(), 'method' => 'cash',
                'amount' => Money::format($cashDue), 'tendered' => Money::format($cashTendered), 'change_given' => Money::format($change)]);
        }
        foreach ($payments as $p) {
            $t->insert('sale_payments', [
                'sale_id' => $saleId, 'client_payment_uuid' => $p['client_payment_uuid'] ?? Uuid::v4(), 'method' => $p['method'],
                'amount' => Money::format($p['applied']), 'momo_network' => $p['momo_network'] ?? null,
                'payer_phone' => isset($p['payer_phone']) ? Phone::normalize($p['payer_phone']) : null,
                'provider_reference' => ($p['reference'] ?? '') !== '' ? $p['reference'] : null,
            ]);
        }
        if ($redeemValue > 0) {
            $t->insert('sale_payments', ['sale_id' => $saleId, 'client_payment_uuid' => Uuid::v4(), 'method' => 'loyalty', 'amount' => Money::format($redeemValue)]);
        }

        if ($offline) {
            // Goods have left the shop already; record the movement even if the ledger goes negative.
            $short = [];
            foreach ($stockLines as $l) {
                if (StockService::onHand($shopId, $l['product_id'], $locationId) < -$l['qty_milli']) {
                    $short[] = $l['product_id'];
                }
            }
            if ($short) {
                $offlineFlags[] = 'negative_stock:' . implode(',', array_unique($short));
            }
        }
        StockService::move($shopId, $stockLines, 'sale', 'sale', $saleId, $userId, $ctx->deviceId, 'Sale ' . $saleNo, $offline ? true : null);
        if ($offline && $shift !== null && ShiftSchedule::isPastGrace($shopId, $shift, Clock::toTs($offlineAt ?? Clock::now()))) {
            $offlineFlags[] = 'after_shift_time:' . Clock::iso((string) $shift['scheduled_end']);
        }
        if ($offlineFlags) {
            $t->insert('fraud_alerts', [
                'rule_key' => 'offline_exception', 'severity' => 'warning', 'user_id' => $userId, 'location_id' => $locationId, 'device_id' => $ctx->deviceId,
                'entity_type' => 'sale', 'entity_id' => $saleId, 'dedupe_key' => 'offline:' . $saleId,
                'details' => Json::encode(['sale_no' => $saleNo, 'client_ref' => $in['client_ref'] ?? null, 'flags' => $offlineFlags]),
            ], true);
            NotificationService::toPermission($shopId, 'fraud.view', $locationId, 'sale.offline_exception', 'Offline sale ' . $saleNo . ' needs review',
                implode('; ', $offlineFlags), 'sale', $saleId, '/sales?id=' . $saleId, 'offline_exc:' . $saleId);
        }

        if ($customer !== null) {
            $pts = (int) $customer['loyalty_points'];
            if ($redeemPts > 0) {
                $pts -= $redeemPts;
                $t->insert('loyalty_transactions', ['customer_id' => (int) $customer['id'], 'sale_id' => $saleId, 'type' => 'redeem', 'points' => -$redeemPts,
                    'value' => Money::format($redeemValue), 'balance_after' => $pts, 'note' => 'Redeemed on ' . $saleNo, 'created_by' => $userId]);
            }
            if ($earn > 0) {
                $pts += $earn;
                $t->insert('loyalty_transactions', ['customer_id' => (int) $customer['id'], 'sale_id' => $saleId, 'type' => 'earn', 'points' => $earn,
                    'balance_after' => $pts, 'note' => 'Earned on ' . $saleNo, 'created_by' => $userId]);
            }
            if ($credit > 0) {
                $due = date('Y-m-d', Clock::ts() + 86400 * max(1, (int) ($in['credit_due_days'] ?? Settings::get($shopId, 'credit_default_due_days', 30))));
                $t->insert('customer_debts', ['customer_id' => (int) $customer['id'], 'sale_id' => $saleId, 'location_id' => $locationId,
                    'amount' => Money::format($credit), 'due_date' => $due, 'note' => 'Credit sale ' . $saleNo, 'created_by' => $userId]);
            }
            $t->exec('UPDATE customers SET loyalty_points = :p, debt_balance = debt_balance + :c, row_version = row_version + 1 WHERE shop_id = :shop_id AND id = :id',
                ['p' => $pts, 'c' => Money::format($credit), 'id' => (int) $customer['id']]);
        }

        AuditService::log($ctx, 'sale.completed', 'sale', $saleId, null, [
            'sale_no' => $saleNo, 'total' => Money::format($total), 'location_id' => $locationId, 'discount_total' => Money::format($tot['discount_total']),
            'override' => $override !== null ? $needs : null,
        ]);
        if ($tot['discount_total'] > 0 && $override !== null) {
            $t->insert('fraud_alerts', [
                'rule_key' => 'discount_threshold', 'severity' => 'info', 'user_id' => $userId, 'location_id' => $locationId, 'device_id' => $ctx->deviceId,
                'entity_type' => 'sale', 'entity_id' => $saleId, 'dedupe_key' => 'disc:' . $saleId,
                'details' => Json::encode(['sale_no' => $saleNo, 'discount' => Money::format($tot['discount_total']), 'approved_by' => $override['approver_user_id']]),
            ], true);
        }
        self::rebuildSummary($shopId, $locationId, $bizDate);
        return $saleId;
    }

    /** Remaining (not yet reversed) quantity per original sale item. */
    public static function remaining(TenantRepository $t, int $saleId): array
    {
        $out = [];
        foreach ($t->all('SELECT id, qty FROM sale_items WHERE shop_id = :shop_id AND sale_id = :s', ['s' => $saleId]) as $i) {
            $out[(int) $i['id']] = Money::qtyToMilli((string) $i['qty']);
        }
        foreach ($t->all('SELECT si.original_sale_item_id, SUM(si.qty) q FROM sale_items si JOIN sales s ON s.id = si.sale_id
                           WHERE si.shop_id = :shop_id AND s.original_sale_id = :s AND si.original_sale_item_id IS NOT NULL
                           GROUP BY si.original_sale_item_id', ['s' => $saleId]) as $r) {
            $oid = (int) $r['original_sale_item_id'];
            if (isset($out[$oid])) {
                $out[$oid] += Money::qtyToMilli((string) $r['q']); // q is negative
            }
        }
        return $out;
    }

    /**
     * Void (whole sale, same business day) or refund (some lines). Creates a reversal sale.
     * @param array|null $lines [{sale_item_id, qty}] null = everything remaining
     */
    public static function reverse(AuthContext $ctx, int $saleId, string $kind, ?array $lines, string $reason, bool $restock,
                                   string $refundMethod, ?string $overrideToken, string $clientUuid): int
    {
        $t = $ctx->tenant();
        $shopId = $ctx->shopId();
        $userId = $ctx->userIdOrFail();
        if (($existing = $t->value('SELECT id FROM sales WHERE shop_id = :shop_id AND client_uuid = :u', ['u' => $clientUuid])) !== null) {
            return (int) $existing;
        }
        $sale = $t->one('SELECT * FROM sales WHERE shop_id = :shop_id AND id = :id FOR UPDATE', ['id' => $saleId]);
        if ($sale === null) {
            throw new NotFoundException('Sale not found.');
        }
        $ctx->requireLocation((int) $sale['location_id']);
        if ($sale['sale_type'] !== 'sale') {
            throw new UnprocessableException('Only an original sale can be voided or refunded.', 'NOT_AN_ORIGINAL_SALE');
        }
        $remaining = self::remaining($t, $saleId);
        if (array_sum($remaining) <= 0) {
            throw new ConflictException('This sale has already been fully reversed.', 'ALREADY_REVERSED');
        }
        $items = [];
        foreach ($t->all('SELECT * FROM sale_items WHERE shop_id = :shop_id AND sale_id = :s ORDER BY line_no', ['s' => $saleId]) as $i) {
            $items[(int) $i['id']] = $i;
        }

        if ($kind === 'void') {
            if ($sale['business_date'] !== Clock::today()) {
                throw new UnprocessableException('A sale can only be voided on the same day. Use a refund instead.', 'VOID_WINDOW_CLOSED');
            }
            $hasReversal = (int) $t->value('SELECT COUNT(*) FROM sales WHERE shop_id = :shop_id AND original_sale_id = :s', ['s' => $saleId]);
            if ($hasReversal > 0) {
                throw new ConflictException('This sale already has a refund. Refund the rest instead of voiding.', 'ALREADY_REFUNDED');
            }
            $lines = null;
            $restock = true;
        }
        $take = [];
        if ($lines === null) {
            foreach ($remaining as $iid => $q) {
                if ($q > 0) {
                    $take[$iid] = $q;
                }
            }
        } else {
            foreach ($lines as $k => $l) {
                $iid = (int) $l['sale_item_id'];
                if (!isset($items[$iid])) {
                    throw ValidationException::field("lines.$k.sale_item_id", 'That line is not on this sale.');
                }
                $q = Money::qtyToMilli($l['qty']);
                if ($q <= 0 || $q > ($remaining[$iid] ?? 0)) {
                    throw ValidationException::field("lines.$k.qty", 'You can return at most ' . Money::milliToQty(max(0, $remaining[$iid] ?? 0)) . ' of ' . $items[$iid]['name'] . '.');
                }
                $take[$iid] = ($take[$iid] ?? 0) + $q;
            }
        }
        if (!$take) {
            throw ValidationException::field('lines', 'Choose at least one item to return.');
        }

        // Amounts: proportional share of each original line.
        $rev = [];
        $sum = ['subtotal' => 0, 'line_discount' => 0, 'cart' => 0, 'net' => 0, 'tax' => 0, 'total' => 0, 'cost' => 0];
        $taxByCode = [];
        foreach ($take as $iid => $q) {
            $it = $items[$iid];
            $oq = Money::qtyToMilli((string) $it['qty']);
            $share = static fn (string $v): int => $q === $oq ? Money::toPesewas($v) : Money::mulDiv(Money::toPesewas($v), $q, $oq);
            $r = ['gross' => $share((string) $it['line_gross']), 'line_discount' => $share((string) $it['line_discount']),
                'cart' => $share((string) $it['cart_discount_alloc']), 'net' => $share((string) $it['net_amount']),
                'tax' => $share((string) $it['tax_amount']), 'total' => $share((string) $it['line_total']), 'cost' => $share((string) $it['cost_total']), 'qty' => $q];
            $rev[$iid] = $r;
            $sum['subtotal'] += $r['gross'];
            $sum['line_discount'] += $r['line_discount'];
            $sum['cart'] += $r['cart'];
            $sum['net'] += $r['net'];
            $sum['tax'] += $r['tax'];
            $sum['total'] += $r['total'];
            $sum['cost'] += $r['cost'];
        }
        $isFull = true;
        foreach ($remaining as $iid => $q) {
            if ($q > 0 && ($take[$iid] ?? 0) !== $q) {
                $isFull = false;
            }
        }

        // Permission / override
        $perm = $kind === 'void' ? 'pos.void' : 'pos.refund';
        $action = $kind === 'void' ? 'sale.void' : 'sale.refund';
        $needOverride = !$ctx->can($perm);
        if ($kind === 'refund' && !$needOverride && $sum['total'] > Money::toPesewas((string) Settings::get($shopId, 'refund_override_limit', '200.00'))
            && !$ctx->can('pos.override_approve')) {
            $needOverride = true;
        }
        $override = null;
        if ($needOverride) {
            if ($overrideToken === null) {
                throw new ForbiddenException('A manager must approve this ' . $kind . '.', 'OVERRIDE_REQUIRED', ['action' => $action, 'params' => ['sale_id' => $saleId]]);
            }
            $override = OverrideService::consume($ctx, $overrideToken, $action, ['sale_id' => $saleId]);
        }

        // Payment reversal plan: credit first (reduce debt), loyalty, then the chosen refund method.
        $origPay = [];
        foreach ($t->all('SELECT method, SUM(amount) a FROM sale_payments WHERE shop_id = :shop_id AND sale_id = :s GROUP BY method', ['s' => $saleId]) as $p) {
            $origPay[$p['method']] = Money::toPesewas((string) $p['a']);
        }
        foreach ($t->all('SELECT sp.method, SUM(sp.amount) a FROM sale_payments sp JOIN sales s ON s.id = sp.sale_id
                           WHERE sp.shop_id = :shop_id AND s.original_sale_id = :s GROUP BY sp.method', ['s' => $saleId]) as $p) {
            $origPay[$p['method']] = ($origPay[$p['method']] ?? 0) + Money::toPesewas((string) $p['a']);
        }
        $left = $sum['total'];
        $refunds = [];
        foreach (['credit', 'loyalty'] as $m) {
            if ($left > 0 && ($origPay[$m] ?? 0) > 0) {
                $a = min($left, $origPay[$m]);
                $refunds[$m] = $a;
                $left -= $a;
            }
        }
        if ($kind === 'void') {
            foreach (['momo', 'card', 'bank', 'cash'] as $m) {
                if ($left > 0 && ($origPay[$m] ?? 0) > 0) {
                    $a = min($left, $origPay[$m]);
                    $refunds[$m] = ($refunds[$m] ?? 0) + $a;
                    $left -= $a;
                }
            }
        }
        if ($left > 0) {
            $refunds[$refundMethod] = ($refunds[$refundMethod] ?? 0) + $left;
        }

        $shift = self::openShift($ctx, $t, (int) $sale['location_id']);
        $atBranch = $t->value('SELECT type FROM locations WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $sale['location_id']]) === 'branch';
        if (($refunds['cash'] ?? 0) > 0 && $shift === null && $atBranch && $ctx->can('shift.open')) {
            throw new ConflictException('Open a shift before giving a cash refund.', 'SHIFT_NOT_OPEN');
        }

        $no = SequenceService::nextSaleNo($shopId);
        $pointsBack = 0;
        if ((int) $sale['loyalty_points_earned'] > 0 && $sale['customer_id'] !== null) {
            $pointsBack = $isFull && $kind === 'void' ? (int) $sale['loyalty_points_earned']
                : Money::mulDiv((int) $sale['loyalty_points_earned'], $sum['total'], max(1, Money::toPesewas((string) $sale['total'])));
            $already = (int) $t->value("SELECT COALESCE(-SUM(points), 0) FROM loyalty_transactions WHERE shop_id = :shop_id AND type = 'reverse'
                                         AND sale_id IN (SELECT id FROM sales WHERE shop_id = :shop_id AND original_sale_id = :s)", ['s' => $saleId]);
            $pointsBack = max(0, min($pointsBack, (int) $sale['loyalty_points_earned'] - $already));
        }
        $revId = $t->insert('sales', [
            'sale_no' => $no, 'sale_type' => $kind, 'original_sale_id' => $saleId, 'location_id' => (int) $sale['location_id'],
            'device_id' => $ctx->deviceId, 'shift_id' => $shift !== null ? (int) $shift['id'] : null, 'cashier_user_id' => $userId,
            'approved_by_user_id' => $override['approver_user_id'] ?? null, 'override_token_id' => $override['token_id'] ?? null,
            'customer_id' => $sale['customer_id'], 'client_uuid' => $clientUuid, 'channel' => 'online',
            'prices_include_tax' => (int) $sale['prices_include_tax'],
            'subtotal' => Money::format(-$sum['subtotal']), 'line_discount_total' => Money::format(-$sum['line_discount']),
            'cart_discount_total' => Money::format(-$sum['cart']), 'discount_total' => Money::format(-($sum['line_discount'] + $sum['cart'])),
            'net_total' => Money::format(-$sum['net']), 'tax_total' => Money::format(-$sum['tax']), 'total' => Money::format(-$sum['total']),
            'amount_paid' => Money::format(-$sum['total']), 'change_given' => '0.00',
            'cost_total' => Money::format(-$sum['cost']), 'profit_total' => Money::format(-($sum['net'] - $sum['cost'])),
            'loyalty_points_earned' => -$pointsBack, 'loyalty_points_redeemed' => 0,
            'restock' => $restock ? 1 : 0, 'reversal_reason' => $reason,
            'verify_key_id' => Crypto::currentReceiptKeyId(), 'public_token' => bin2hex(random_bytes(16)),
            'public_token_expires_at' => date('Y-m-d H:i:s', Clock::ts() + 180 * 86400), 'business_date' => Clock::today(),
        ]);
        $lineNo = 0;
        $stock = [];
        foreach ($rev as $iid => $r) {
            $it = $items[$iid];
            $t->insert('sale_items', [
                'sale_id' => $revId, 'line_no' => ++$lineNo, 'product_id' => (int) $it['product_id'], 'original_sale_item_id' => $iid,
                'sku' => $it['sku'], 'barcode' => $it['barcode'], 'name' => $it['name'], 'unit' => $it['unit'], 'qty' => Money::milliToQty(-$r['qty']),
                'unit_price' => $it['unit_price'], 'list_price' => $it['list_price'], 'price_overridden' => (int) $it['price_overridden'],
                'line_gross' => Money::format(-$r['gross']), 'line_discount' => Money::format(-$r['line_discount']),
                'cart_discount_alloc' => Money::format(-$r['cart']), 'net_amount' => Money::format(-$r['net']), 'tax_amount' => Money::format(-$r['tax']),
                'line_total' => Money::format(-$r['total']), 'unit_cost' => $it['unit_cost'], 'cost_total' => Money::format(-$r['cost']),
                'tax_class_code' => $it['tax_class_code'], 'tax_treatment' => $it['tax_treatment'],
            ]);
            if ($restock) {
                $stock[] = ['product_id' => (int) $it['product_id'], 'location_id' => (int) $sale['location_id'], 'qty_milli' => $r['qty'],
                    'unit_cost' => Money::toPesewas((string) $it['unit_cost'])];
            }
        }
        // Taxes reversed proportionally to the reversed tax amount.
        $origTax = Money::toPesewas((string) $sale['tax_total']);
        $taxRows = $t->all('SELECT * FROM sale_taxes WHERE shop_id = :shop_id AND sale_id = :s ORDER BY id', ['s' => $saleId]);
        if ($taxRows && $origTax > 0 && $sum['tax'] > 0) {
            $split = Money::allocate($sum['tax'], array_map(static fn (array $x): int => Money::toPesewas((string) $x['tax_amount']), $taxRows));
            $origNet = max(1, Money::toPesewas((string) $sale['net_total']));
            foreach ($taxRows as $k => $x) {
                $t->insert('sale_taxes', ['sale_id' => $revId, 'tax_component_id' => (int) $x['tax_component_id'], 'code' => $x['code'], 'name' => $x['name'],
                    'rate' => $x['rate'], 'taxable_amount' => Money::format(-Money::mulDiv(Money::toPesewas((string) $x['taxable_amount']), $sum['net'], $origNet)),
                    'tax_amount' => Money::format(-$split[$k])]);
            }
        }
        foreach ($refunds as $m => $a) {
            if ($a > 0) {
                $t->insert('sale_payments', ['sale_id' => $revId, 'client_payment_uuid' => Uuid::v4(), 'method' => $m, 'amount' => Money::format(-$a)]);
            }
        }
        if ($stock) {
            StockService::move($shopId, $stock, $kind === 'void' ? 'sale_void' : 'refund', 'sale', $revId, $userId, $ctx->deviceId, ucfirst($kind) . ' ' . $no . ' of ' . $sale['sale_no']);
        }

        if ($sale['customer_id'] !== null) {
            $cust = $t->one('SELECT * FROM customers WHERE shop_id = :shop_id AND id = :id FOR UPDATE', ['id' => (int) $sale['customer_id']]);
            $pts = (int) $cust['loyalty_points'];
            if ($pointsBack > 0) {
                $pts -= $pointsBack;
                $t->insert('loyalty_transactions', ['customer_id' => (int) $cust['id'], 'sale_id' => $revId, 'type' => 'reverse', 'points' => -$pointsBack,
                    'balance_after' => $pts, 'note' => ucfirst($kind) . ' of ' . $sale['sale_no'], 'created_by' => $userId]);
            }
            if (($refunds['loyalty'] ?? 0) > 0) {
                $ptValue = Money::toPesewas((string) (Settings::get($shopId, 'loyalty', Settings::DEFAULTS['loyalty'])['redeem_point_value'] ?? '0.10'));
                $back = $ptValue > 0 ? intdiv($refunds['loyalty'], $ptValue) : 0;
                if ($back > 0) {
                    $pts += $back;
                    $t->insert('loyalty_transactions', ['customer_id' => (int) $cust['id'], 'sale_id' => $revId, 'type' => 'adjust', 'points' => $back,
                        'value' => Money::format($refunds['loyalty']), 'balance_after' => $pts, 'note' => 'Points returned: ' . $kind . ' of ' . $sale['sale_no'], 'created_by' => $userId]);
                }
            }
            $creditBack = $refunds['credit'] ?? 0;
            if ($creditBack > 0) {
                DebtService::reduceForReversal($ctx, (int) $cust['id'], $saleId, $creditBack, $revId);
            }
            $t->exec('UPDATE customers SET loyalty_points = :p, row_version = row_version + 1 WHERE shop_id = :shop_id AND id = :id', ['p' => $pts, 'id' => (int) $cust['id']]);
        }

        AuditService::log($ctx, 'sale.' . $kind, 'sale', $revId, null, ['original' => $sale['sale_no'], 'sale_no' => $no, 'total' => Money::format($sum['total']),
            'restock' => $restock, 'approved_by' => $override['approver_user_id'] ?? null], $reason);
        if ($shift !== null) {
            $countKey = $kind === 'void' ? 'void_alert_per_shift' : 'refund_alert_per_shift';
            $n = (int) $t->value('SELECT COUNT(*) FROM sales WHERE shop_id = :shop_id AND shift_id = :sh AND sale_type = :k', ['sh' => (int) $shift['id'], 'k' => $kind]);
            if ($n >= (int) Settings::get($shopId, $countKey, 3)) {
                $t->insert('fraud_alerts', ['rule_key' => 'excess_' . $kind . 's', 'severity' => 'warning', 'user_id' => $userId,
                    'location_id' => (int) $sale['location_id'], 'device_id' => $ctx->deviceId, 'entity_type' => 'shift', 'entity_id' => (int) $shift['id'],
                    'dedupe_key' => 'excess_' . $kind . ':' . $shift['id'], 'details' => Json::encode(['count' => $n])], true);
            }
        }
        self::rebuildSummary($shopId, (int) $sale['location_id'], Clock::today());
        return $revId;
    }

    /** Recompute daily_sales_summary for one branch/day from the sales tables. */
    public static function rebuildSummary(int $shopId, int $locationId, string $date): void
    {
        $t = new TenantRepository($shopId);
        $p = ['l' => $locationId, 'd' => $date];
        $s = $t->one("SELECT
                COALESCE(SUM(CASE WHEN sale_type = 'sale' THEN total END), 0) gross,
                COALESCE(SUM(discount_total), 0) disc, COALESCE(SUM(tax_total), 0) tax, COALESCE(SUM(net_total), 0) net,
                COALESCE(SUM(cost_total), 0) cost, COALESCE(SUM(profit_total), 0) profit,
                COALESCE(-SUM(CASE WHEN sale_type <> 'sale' THEN total END), 0) refunds,
                SUM(sale_type = 'sale') n, SUM(sale_type <> 'sale') rn
              FROM sales WHERE shop_id = :shop_id AND location_id = :l AND business_date = :d", $p);
        $items = (string) $t->value('SELECT COALESCE(SUM(i.qty), 0) FROM sale_items i JOIN sales s ON s.id = i.sale_id
                                     WHERE i.shop_id = :shop_id AND s.location_id = :l AND s.business_date = :d', $p);
        $by = [];
        foreach ($t->all('SELECT sp.method, SUM(sp.amount) a FROM sale_payments sp JOIN sales s ON s.id = sp.sale_id
                          WHERE sp.shop_id = :shop_id AND s.location_id = :l AND s.business_date = :d GROUP BY sp.method', $p) as $m) {
            $by[$m['method']] = Money::format(Money::toPesewas((string) $m['a']));
        }
        DB::exec('INSERT INTO daily_sales_summary (shop_id, location_id, summary_date, gross, discounts, tax, net, cost, profit, refunds, txn_count, refund_count, items_sold, by_payment_method, rebuilt_at)
                  VALUES (:sid, :l, :d, :g, :di, :t, :n, :c, :p, :r, :tc, :rc, :it, :by, :now)
                  ON DUPLICATE KEY UPDATE gross = VALUES(gross), discounts = VALUES(discounts), tax = VALUES(tax), net = VALUES(net), cost = VALUES(cost),
                    profit = VALUES(profit), refunds = VALUES(refunds), txn_count = VALUES(txn_count), refund_count = VALUES(refund_count),
                    items_sold = VALUES(items_sold), by_payment_method = VALUES(by_payment_method), rebuilt_at = VALUES(rebuilt_at)',
            $p + ['sid' => $shopId, 'g' => $s['gross'], 'di' => $s['disc'], 't' => $s['tax'], 'n' => $s['net'], 'c' => $s['cost'], 'p' => $s['profit'], 'r' => $s['refunds'],
                'tc' => (int) $s['n'], 'rc' => (int) $s['rn'], 'it' => $items, 'by' => Json::encode($by), 'now' => Clock::now()]);
    }

    /** Full presentation of a sale (with lines, payments, taxes, reversals). */
    public static function present(TenantRepository $t, array $s, bool $full = true): array
    {
        $names = static fn (?int $uid): ?string => $uid ? $t->value('SELECT name FROM users WHERE shop_id = :shop_id AND id = :id', ['id' => $uid]) : null;
        $out = [
            'id' => (int) $s['id'], 'sale_no' => $s['sale_no'], 'sale_type' => $s['sale_type'],
            'original_sale_id' => $s['original_sale_id'] !== null ? (int) $s['original_sale_id'] : null,
            'location_id' => (int) $s['location_id'],
            'location' => $t->value('SELECT name FROM locations WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $s['location_id']]),
            'cashier' => ['id' => (int) $s['cashier_user_id'], 'name' => $names((int) $s['cashier_user_id'])],
            'approved_by' => $s['approved_by_user_id'] !== null ? ['id' => (int) $s['approved_by_user_id'], 'name' => $names((int) $s['approved_by_user_id'])] : null,
            'customer' => $s['customer_id'] !== null ? $t->one('SELECT id, name, phone FROM customers WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $s['customer_id']]) : null,
            'shift_id' => $s['shift_id'] !== null ? (int) $s['shift_id'] : null, 'channel' => $s['channel'], 'client_uuid' => $s['client_uuid'],
            'prices_include_tax' => (bool) (int) $s['prices_include_tax'],
            'subtotal' => Money::toPesewas((string) $s['subtotal']), 'discount_total' => Money::toPesewas((string) $s['discount_total']),
            'net_total' => Money::toPesewas((string) $s['net_total']), 'tax_total' => Money::toPesewas((string) $s['tax_total']),
            'total' => Money::toPesewas((string) $s['total']), 'amount_paid' => Money::toPesewas((string) $s['amount_paid']),
            'change_given' => Money::toPesewas((string) $s['change_given']), 'cost_total' => Money::toPesewas((string) $s['cost_total']),
            'profit_total' => Money::toPesewas((string) $s['profit_total']),
            'loyalty_points_earned' => (int) $s['loyalty_points_earned'], 'loyalty_points_redeemed' => (int) $s['loyalty_points_redeemed'],
            'reversal_reason' => $s['reversal_reason'], 'restock' => $s['restock'] !== null ? (bool) (int) $s['restock'] : null,
            'notes' => $s['notes'], 'business_date' => $s['business_date'], 'created_at' => Clock::iso($s['created_at']),
            'public_token' => $s['public_token'],
            'methods' => array_map('strval', $t->column('SELECT DISTINCT method FROM sale_payments WHERE shop_id = :shop_id AND sale_id = :s', ['s' => (int) $s['id']])),
        ];
        if ($s['customer'] ?? null) {
            $out['customer'] = $s['customer'];
        }
        if ($out['customer'] !== null) {
            $out['customer']['id'] = (int) $out['customer']['id'];
        }
        if (!$full) {
            $out['item_count'] = (int) $t->value('SELECT COUNT(*) FROM sale_items WHERE shop_id = :shop_id AND sale_id = :s', ['s' => (int) $s['id']]);
            return $out;
        }
        $remaining = $s['sale_type'] === 'sale' ? self::remaining($t, (int) $s['id']) : [];
        $out['items'] = array_map(static fn (array $i): array => [
            'id' => (int) $i['id'], 'line_no' => (int) $i['line_no'], 'product_id' => (int) $i['product_id'], 'sku' => $i['sku'], 'barcode' => $i['barcode'],
            'name' => $i['name'], 'unit' => $i['unit'], 'qty' => Money::milliToQty(Money::qtyToMilli((string) $i['qty'])),
            'unit_price' => Money::toPesewas((string) $i['unit_price']), 'list_price' => Money::toPesewas((string) $i['list_price']),
            'price_overridden' => (bool) (int) $i['price_overridden'], 'line_gross' => Money::toPesewas((string) $i['line_gross']),
            'line_discount' => Money::toPesewas((string) $i['line_discount']) + Money::toPesewas((string) $i['cart_discount_alloc']),
            'net_amount' => Money::toPesewas((string) $i['net_amount']), 'tax_amount' => Money::toPesewas((string) $i['tax_amount']),
            'line_total' => Money::toPesewas((string) $i['line_total']), 'unit_cost' => Money::toPesewas((string) $i['unit_cost']),
            'cost_total' => Money::toPesewas((string) $i['cost_total']), 'tax_treatment' => $i['tax_treatment'],
            'remaining_qty' => isset($remaining[(int) $i['id']]) ? Money::milliToQty(max(0, $remaining[(int) $i['id']])) : null,
        ], $t->all('SELECT * FROM sale_items WHERE shop_id = :shop_id AND sale_id = :s ORDER BY line_no', ['s' => (int) $s['id']]));
        $out['payments'] = array_map(static fn (array $p): array => [
            'method' => $p['method'], 'amount' => Money::toPesewas((string) $p['amount']),
            'tendered' => $p['tendered'] !== null ? Money::toPesewas((string) $p['tendered']) : null, 'change_given' => Money::toPesewas((string) $p['change_given']),
            'momo_network' => $p['momo_network'], 'payer_phone' => $p['payer_phone'], 'reference' => $p['provider_reference'],
        ], $t->all('SELECT * FROM sale_payments WHERE shop_id = :shop_id AND sale_id = :s ORDER BY id', ['s' => (int) $s['id']]));
        $out['taxes'] = array_map(static fn (array $x): array => ['code' => $x['code'], 'name' => $x['name'], 'rate' => $x['rate'],
            'taxable_amount' => Money::toPesewas((string) $x['taxable_amount']), 'tax_amount' => Money::toPesewas((string) $x['tax_amount'])],
            $t->all('SELECT * FROM sale_taxes WHERE shop_id = :shop_id AND sale_id = :s ORDER BY id', ['s' => (int) $s['id']]));
        $out['reversals'] = array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'sale_no' => $r['sale_no'], 'sale_type' => $r['sale_type'],
            'total' => Money::toPesewas((string) $r['total']), 'reason' => $r['reversal_reason'], 'created_at' => Clock::iso($r['created_at'])],
            $t->all('SELECT * FROM sales WHERE shop_id = :shop_id AND original_sale_id = :s ORDER BY id', ['s' => (int) $s['id']]));
        $out['original_sale_no'] = $s['original_sale_id'] !== null
            ? $t->value('SELECT sale_no FROM sales WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $s['original_sale_id']]) : null;
        $out['fully_reversed'] = $s['sale_type'] === 'sale' && array_sum(array_map(static fn (int $q): int => max(0, $q), $remaining)) === 0;
        return $out;
    }

    /** Receipt payload: sale + shop header + verify code. */
    public static function receipt(TenantRepository $t, array $s): array
    {
        $shop = DB::one('SELECT id, name, slug, phone, email, address, tin, logo_path FROM shops WHERE id = :id', ['id' => $t->shopId]);
        $loc = $t->one('SELECT name, code, address, phone FROM locations WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $s['location_id']]);
        $sale = self::present($t, $s, true);
        unset($sale['cost_total'], $sale['profit_total']);
        foreach ($sale['items'] as &$i) {
            unset($i['unit_cost'], $i['cost_total']);
        }
        unset($i);
        $code = Crypto::receiptVerifyCode((string) $s['verify_key_id'], $t->shopId, (string) $s['sale_no'], (string) $s['total'], (string) $s['created_at']);
        $receiptSettings = Settings::get($t->shopId, 'receipt', Settings::DEFAULTS['receipt']);
        $base = rtrim((string) Config::get('app.frontend_url', Config::get('app.url', '')), '/');
        return [
            'shop' => ['name' => $shop['name'], 'slug' => $shop['slug'], 'phone' => $shop['phone'] ?? null, 'email' => $shop['email'] ?? null,
                'address' => $shop['address'] ?? null, 'tin' => $shop['tin'] ?? null, 'logo_url' => $shop['logo_path'] ?? null],
            'branch' => $loc,
            'sale' => $sale,
            'verify_code' => $code,
            'verify_url' => $base . '/r/' . $s['public_token'],
            'settings' => $receiptSettings,
        ];
    }
}
