<?php
/**
 * POST /v1/pos/quote — price a cart exactly as checkout will (server prices, discounts, tax),
 * and report the approvals needed and any short stock, without writing anything.
 */

declare(strict_types=1);

final class PosController extends Controller
{
    public function quote(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $in = $this->validate($req, ['location_id' => 'required|id', 'items' => 'required|list|max:300', 'cart_discount' => 'nullable|array', 'customer_id' => 'nullable|id']);
        $items = Validator::each($in['items'], ['product_id' => 'required|id', 'qty' => 'required|qty|positive', 'unit_price' => 'nullable|money', 'discount' => 'nullable|array'], 'items');
        $t = $this->tenant($req);
        if (!$items) {
            return $this->ok(['lines' => [], 'totals' => ['subtotal' => 0, 'line_discount_total' => 0, 'cart_discount_total' => 0, 'discount_total' => 0,
                'net_total' => 0, 'tax_total' => 0, 'total' => 0], 'taxes' => [], 'prices_include_tax' => Settings::bool($ctx->shopId(), 'prices_include_tax'),
                'approvals_needed' => [], 'short_stock' => []]);
        }
        $q = SaleService::price($ctx, $t, (int) $in['location_id'], $items, $in['cart_discount'], true);
        $out = SaleService::presentQuote($q);
        if (!empty($in['customer_id'])) {
            $c = $t->one('SELECT loyalty_points, debt_balance, credit_limit FROM customers WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $in['customer_id']]);
            if ($c !== null) {
                $loyalty = Settings::get($ctx->shopId(), 'loyalty', Settings::DEFAULTS['loyalty']);
                $out['customer'] = ['loyalty_points' => (int) $c['loyalty_points'], 'debt_balance' => Money::toPesewas((string) $c['debt_balance']),
                    'credit_limit' => Money::toPesewas((string) $c['credit_limit']),
                    'point_value' => Money::toPesewas((string) ($loyalty['redeem_point_value'] ?? '0.10')), 'loyalty_enabled' => !empty($loyalty['enabled'])];
            }
        }
        return $this->ok($out);
    }
}
