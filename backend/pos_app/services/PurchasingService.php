<?php
/**
 * Purchasing rules shared by purchase orders, goods receipts and supplier invoices.
 *
 *  - Costing on receipt (setting costing_method):
 *      last_cost        → buy_price becomes the cost on the newest goods receipt.
 *      weighted_average → buy_price = (qty on hand × old cost + qty received × new cost) / (qty on hand + qty received),
 *                         using the shop-wide quantity on hand BEFORE the receipt. This smooths price swings so
 *                         profit reports do not jump when one delivery is dearer than the last.
 *    Past sales keep the cost snapshot stored on each sale line, so reports never use today's price for old sales.
 *  - 3-way match (recon #11): purchase order (qty + price) vs goods received (qty) vs supplier invoice (qty + price).
 *    A mismatch blocks payment approval until it is corrected or overridden with a reason.
 *  - Supplier balance cache = Σ invoices (not void) − Σ payments.
 */

declare(strict_types=1);

final class PurchasingService
{
    /** Apply the shop's costing method after stock was received. $qtyBeforeMilli is the shop-wide stock before the receipt. */
    public static function applyCost(AuthContext $ctx, TenantRepository $t, int $productId, int $qtyBeforeMilli, int $qtyReceivedMilli, int $unitCost, string $ref): void
    {
        $p = $t->findOrFail('products', $productId, 'Product');
        $old = Money::toPesewas((string) $p['buy_price']);
        $method = (string) Settings::get($ctx->shopId, 'costing_method', 'last_cost');
        if ($method === 'weighted_average' && $qtyBeforeMilli > 0 && $old > 0) {
            $new = Money::divRound($old * $qtyBeforeMilli + $unitCost * $qtyReceivedMilli, $qtyBeforeMilli + $qtyReceivedMilli);
        } else {
            $new = $unitCost;
        }
        if ($new === $old || $new <= 0) {
            return;
        }
        $t->exec('UPDATE products SET buy_price = :b, row_version = row_version + 1 WHERE shop_id = :shop_id AND id = :id', ['b' => Money::format($new), 'id' => $productId]);
        $t->insert('price_history', [
            'product_id' => $productId, 'old_buy' => Money::format($old), 'new_buy' => Money::format($new),
            'old_sell' => $p['sell_price'], 'new_sell' => $p['sell_price'], 'source' => 'grn',
            'reason' => ($method === 'weighted_average' ? 'Weighted average cost after ' : 'Last cost from ') . $ref,
            'changed_by' => $ctx->userIdOrFail(), 'changed_at' => Clock::now(),
        ]);
    }

    /** Shop-wide quantity on hand (milli-units) for a product. */
    public static function shopQty(TenantRepository $t, int $productId): int
    {
        return Money::qtyToMilli((string) $t->value('SELECT COALESCE(SUM(qty), 0) FROM product_stock WHERE shop_id = :shop_id AND product_id = :p', ['p' => $productId]));
    }

    /** Recompute the purchase order's received quantities and status from its goods receipts. */
    public static function refreshPo(TenantRepository $t, int $poId): string
    {
        $t->exec('UPDATE purchase_order_items i SET qty_received = (
                      SELECT COALESCE(SUM(g.qty_received), 0) FROM goods_receipt_items g JOIN goods_receipts r ON r.id = g.grn_id
                      WHERE g.shop_id = i.shop_id AND r.po_id = i.po_id AND g.product_id = i.product_id)
                  WHERE i.shop_id = :shop_id AND i.po_id = :po', ['po' => $poId]);
        $po = $t->findOrFail('purchase_orders', $poId, 'Purchase order');
        if (!in_array($po['status'], ['sent', 'partially_received'], true)) {
            return (string) $po['status'];
        }
        $open = (int) $t->value('SELECT COUNT(*) FROM purchase_order_items WHERE shop_id = :shop_id AND po_id = :po AND qty_received < qty_ordered', ['po' => $poId]);
        $any = (int) $t->value('SELECT COUNT(*) FROM purchase_order_items WHERE shop_id = :shop_id AND po_id = :po AND qty_received > 0', ['po' => $poId]);
        $to = $open === 0 ? 'received' : ($any > 0 ? 'partially_received' : 'sent');
        if ($to !== $po['status']) {
            StateMachine::transition($t, 'purchase_orders', $poId, (string) $po['status'], $to);
        }
        return $to;
    }

    public static function refreshSupplierBalance(TenantRepository $t, int $supplierId): int
    {
        $inv = Money::toPesewas((string) $t->value("SELECT COALESCE(SUM(total), 0) FROM supplier_invoices WHERE shop_id = :shop_id AND supplier_id = :s AND status <> 'void'", ['s' => $supplierId]));
        $paid = Money::toPesewas((string) $t->value('SELECT COALESCE(SUM(amount), 0) FROM supplier_payments WHERE shop_id = :shop_id AND supplier_id = :s', ['s' => $supplierId]));
        $t->exec('UPDATE suppliers SET balance = :b WHERE shop_id = :shop_id AND id = :id', ['b' => Money::format($inv - $paid), 'id' => $supplierId]);
        return $inv - $paid;
    }

    /**
     * 3-way match for one invoice. Tolerance: setting invoice_match_tolerance_pct (default 1 %) on price, exact on quantity.
     * @return array{status:string, details:array}
     */
    public static function match(TenantRepository $t, array $invoice): array
    {
        $items = $t->all('SELECT i.product_id, i.qty, i.unit_cost, p.name FROM supplier_invoice_items i JOIN products p ON p.id = i.product_id
                          WHERE i.shop_id = :shop_id AND i.invoice_id = :id', ['id' => (int) $invoice['id']]);
        if ($invoice['po_id'] === null) {
            return ['status' => 'pending', 'details' => ['note' => 'No purchase order linked — approve only with an override reason.', 'lines' => []]];
        }
        $tolPpm = Money::percentToPpm((string) Settings::get($t->shopId, 'invoice_match_tolerance_pct', '1'));
        $po = [];
        foreach ($t->all('SELECT product_id, qty_ordered, qty_received, unit_cost FROM purchase_order_items WHERE shop_id = :shop_id AND po_id = :po', ['po' => (int) $invoice['po_id']]) as $r) {
            $po[(int) $r['product_id']] = $r;
        }
        // Quantities already billed on OTHER invoices for the same PO (so split invoices still match).
        $billed = [];
        foreach ($t->all("SELECT ii.product_id, SUM(ii.qty) q FROM supplier_invoice_items ii JOIN supplier_invoices si ON si.id = ii.invoice_id
                          WHERE ii.shop_id = :shop_id AND si.po_id = :po AND si.id <> :id AND si.status <> 'void' GROUP BY ii.product_id",
            ['po' => (int) $invoice['po_id'], 'id' => (int) $invoice['id']]) as $r) {
            $billed[(int) $r['product_id']] = Money::qtyToMilli((string) $r['q']);
        }
        $lines = [];
        $ok = true;
        foreach ($items as $i) {
            $pid = (int) $i['product_id'];
            $invQty = Money::qtyToMilli((string) $i['qty']);
            $invCost = Money::toPesewas((string) $i['unit_cost']);
            $problems = [];
            if (!isset($po[$pid])) {
                $problems[] = 'not_on_po';
                $poCost = $recv = $ordered = 0;
            } else {
                $ordered = Money::qtyToMilli((string) $po[$pid]['qty_ordered']);
                $recv = Money::qtyToMilli((string) $po[$pid]['qty_received']);
                $poCost = Money::toPesewas((string) $po[$pid]['unit_cost']);
                if ($invQty + ($billed[$pid] ?? 0) > $recv) {
                    $problems[] = 'billed_more_than_received';
                }
                $tol = Money::mulDiv($poCost, $tolPpm, 1000000);
                if (abs($invCost - $poCost) > $tol) {
                    $problems[] = 'price_differs_from_po';
                }
            }
            $ok = $ok && !$problems;
            $lines[] = ['product_id' => $pid, 'name' => $i['name'], 'invoice_qty' => Money::milliToQty($invQty), 'invoice_unit_cost' => $invCost,
                'po_qty' => Money::milliToQty($ordered), 'po_unit_cost' => $poCost, 'received_qty' => Money::milliToQty($recv),
                'previously_billed_qty' => Money::milliToQty($billed[$pid] ?? 0), 'problems' => $problems];
        }
        return ['status' => $ok ? 'matched' : 'mismatch', 'details' => ['lines' => $lines, 'tolerance_pct' => (string) Settings::get($t->shopId, 'invoice_match_tolerance_pct', '1')]];
    }

    /** Validate and price a list of {product_id, qty, unit_cost} lines. @return array{0:array,1:int} lines (milli/pesewas) and subtotal */
    public static function lines(TenantRepository $t, array $raw, string $prefix = 'items'): array
    {
        $items = Validator::each($raw, ['product_id' => 'required|id', 'qty' => 'required|qty|positive', 'unit_cost' => 'required|money'], $prefix);
        $out = [];
        $sub = 0;
        foreach ($items as $n => $it) {
            if (isset($out[$it['product_id']])) {
                throw ValidationException::field("$prefix.$n.product_id", 'This product is listed twice. Combine the lines.');
            }
            $t->findOrFail('products', $it['product_id'], 'Product');
            $q = Money::qtyToMilli($it['qty']);
            $c = Money::toPesewas($it['unit_cost']);
            $line = Money::lineAmount($c, $q);
            $sub += $line;
            $out[$it['product_id']] = ['product_id' => $it['product_id'], 'qty_milli' => $q, 'unit_cost' => $c, 'line_total' => $line];
        }
        return [$out, $sub];
    }

    public static function userName(TenantRepository $t, ?int $id): ?string
    {
        return $id ? $t->value('SELECT name FROM users WHERE shop_id = :shop_id AND id = :id', ['id' => $id]) : null;
    }

    public static function locationName(TenantRepository $t, ?int $id): ?string
    {
        return $id ? $t->value('SELECT name FROM locations WHERE shop_id = :shop_id AND id = :id', ['id' => $id]) : null;
    }
}
