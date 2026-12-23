<?php
/**
 * The ONLY way stock changes (ADR §3, spec 5.2).
 *
 *   StockService::move($shopId, [
 *       ['product_id' => 1, 'location_id' => 2, 'qty_milli' => -3000, 'unit_cost' => 3100],
 *   ], 'sale', 'sale', $saleId, $userId, $deviceId, 'reason');
 *
 * - Lines are merged per (location, product) and sorted by (location_id, product_id) so every
 *   code path locks rows in the same order (no deadlocks).
 * - Missing product_stock rows are created (qty 0), then locked with SELECT … FOR UPDATE.
 * - qty + change must stay ≥ 0 unless the shop allows negative stock → 409 INSUFFICIENT_STOCK.
 * - Writes stock_movements (append-only, natural-key UNIQUE blocks replays) and updates the cache.
 * Must run inside the caller's transaction.
 */

declare(strict_types=1);

final class StockService
{
    public const TYPES = ['sale', 'sale_void', 'refund', 'transfer_out', 'transfer_in', 'purchase_receive',
                          'adjustment', 'audit_adjustment', 'opening', 'damage', 'return_to_supplier'];

    /**
     * @param array<int, array{product_id:int, location_id:int, qty_milli:int, unit_cost?:?int}> $lines unit_cost in pesewas
     * @return array<int, array{product_id:int, location_id:int, qty_change:string, qty_after:string}>
     */
    public static function move(int $shopId, array $lines, string $type, string $refType, int $refId,
                                ?int $userId, ?int $deviceId = null, ?string $reason = null, ?bool $allowNegative = null): array
    {
        if (!DB::inTransaction()) {
            throw new LogicException('StockService::move must run inside a transaction');
        }
        if (!in_array($type, self::TYPES, true)) {
            throw new LogicException('Unknown stock movement type ' . $type);
        }
        $merged = [];
        foreach ($lines as $l) {
            $pid = (int) $l['product_id'];
            $lid = (int) $l['location_id'];
            $key = sprintf('%020d-%020d', $lid, $pid);
            if (!isset($merged[$key])) {
                $merged[$key] = ['product_id' => $pid, 'location_id' => $lid, 'qty_milli' => 0, 'unit_cost' => $l['unit_cost'] ?? null];
            }
            $merged[$key]['qty_milli'] += (int) $l['qty_milli'];
        }
        ksort($merged, SORT_STRING);
        $merged = array_filter($merged, static fn (array $l): bool => $l['qty_milli'] !== 0);
        if (!$merged) {
            return [];
        }
        $t = new TenantRepository($shopId);
        $allowNegative ??= Settings::bool($shopId, 'allow_negative_stock');

        // Validate products and locations belong to the shop.
        $pids = array_values(array_unique(array_column($merged, 'product_id')));
        $lids = array_values(array_unique(array_column($merged, 'location_id')));
        [$pIn, $pParams] = DB::inList($pids, 'p');
        [$lIn, $lParams] = DB::inList($lids, 'l');
        $products = [];
        foreach ($t->all("SELECT id, name, buy_price FROM products WHERE shop_id = :shop_id AND id IN $pIn", $pParams) as $p) {
            $products[(int) $p['id']] = $p;
        }
        $foundLocs = array_map('intval', $t->column("SELECT id FROM locations WHERE shop_id = :shop_id AND id IN $lIn", $lParams));
        foreach ($merged as $l) {
            if (!isset($products[$l['product_id']])) {
                throw new NotFoundException('Product ' . $l['product_id'] . ' not found');
            }
            if (!in_array($l['location_id'], $foundLocs, true)) {
                throw new NotFoundException('Location ' . $l['location_id'] . ' not found');
            }
        }

        // Create missing balance rows, then lock all of them in a fixed order.
        foreach ($merged as $l) {
            $t->exec('INSERT IGNORE INTO product_stock (shop_id, product_id, location_id, qty, reorder_level)
                      SELECT :shop_id, p.id, :l, 0, p.default_reorder_level FROM products p WHERE p.shop_id = :shop_id AND p.id = :p',
                ['p' => $l['product_id'], 'l' => $l['location_id']]);
        }
        $balances = [];
        foreach ($merged as $key => $l) {
            $row = $t->one('SELECT id, qty FROM product_stock WHERE shop_id = :shop_id AND product_id = :p AND location_id = :l FOR UPDATE',
                ['p' => $l['product_id'], 'l' => $l['location_id']]);
            $balances[$key] = Money::qtyToMilli((string) $row['qty']);
        }

        $short = [];
        foreach ($merged as $key => $l) {
            $after = $balances[$key] + $l['qty_milli'];
            if ($l['qty_milli'] < 0 && $after < 0 && !$allowNegative) {
                $short[] = [
                    'product_id'  => $l['product_id'],
                    'name'        => $products[$l['product_id']]['name'],
                    'location_id' => $l['location_id'],
                    'available'   => Money::milliToQty(max(0, $balances[$key])),
                    'requested'   => Money::milliToQty(-$l['qty_milli']),
                ];
            }
        }
        if ($short) {
            throw new InsufficientStockException($short);
        }

        $out = [];
        $now = Clock::now();
        foreach ($merged as $key => $l) {
            $after = $balances[$key] + $l['qty_milli'];
            $cost = $l['unit_cost'] !== null ? (int) $l['unit_cost'] : Money::toPesewas((string) $products[$l['product_id']]['buy_price']);
            try {
                $t->insert('stock_movements', [
                    'product_id'     => $l['product_id'],
                    'location_id'    => $l['location_id'],
                    'qty_change'     => Money::milliToQty($l['qty_milli']),
                    'qty_after'      => Money::milliToQty($after),
                    'unit_cost'      => Money::format($cost),
                    'type'           => $type,
                    'reference_type' => $refType,
                    'reference_id'   => $refId,
                    'reason'         => $reason !== null ? mb_substr($reason, 0, 255) : null,
                    'user_id'        => $userId,
                    'device_id'      => $deviceId,
                    'created_at'     => $now,
                ]);
            } catch (PDOException $e) {
                if (DB::isDuplicateKey($e, 'uq_stock_movements_natural')) {
                    throw new ConflictException('This stock movement was already recorded.', 'DUPLICATE_MOVEMENT');
                }
                throw $e;
            }
            $t->exec('UPDATE product_stock SET qty = :q WHERE shop_id = :shop_id AND product_id = :p AND location_id = :l',
                ['q' => Money::milliToQty($after), 'p' => $l['product_id'], 'l' => $l['location_id']]);
            $out[] = [
                'product_id'  => $l['product_id'],
                'location_id' => $l['location_id'],
                'qty_change'  => Money::milliToQty($l['qty_milli']),
                'qty_after'   => Money::milliToQty($after),
            ];
            self::lowStockAlert($t, $shopId, $l['product_id'], $l['location_id'], $balances[$key], $after, $products[$l['product_id']]['name']);
        }
        return $out;
    }

    /** Current on-hand at one location (milli), without locking. */
    public static function onHand(int $shopId, int $productId, int $locationId): int
    {
        $t = new TenantRepository($shopId);
        $q = $t->value('SELECT qty FROM product_stock WHERE shop_id = :shop_id AND product_id = :p AND location_id = :l',
            ['p' => $productId, 'l' => $locationId]);
        return $q === null ? 0 : Money::qtyToMilli((string) $q);
    }

    /** Notify stock viewers when a balance crosses its reorder level downwards. */
    private static function lowStockAlert(TenantRepository $t, int $shopId, int $productId, int $locationId, int $before, int $after, string $name): void
    {
        if ($after >= $before) {
            return;
        }
        $reorder = $t->value('SELECT reorder_level FROM product_stock WHERE shop_id = :shop_id AND product_id = :p AND location_id = :l',
            ['p' => $productId, 'l' => $locationId]);
        $level = Money::qtyToMilli((string) ($reorder ?? '0'));
        if ($level <= 0 || !($before > $level && $after <= $level)) {
            return;
        }
        $loc = (string) $t->value('SELECT name FROM locations WHERE shop_id = :shop_id AND id = :id', ['id' => $locationId]);
        NotificationService::toPermission($shopId, 'stock.view', $locationId, 'stock.low', 'Low stock: ' . $name,
            $loc . ' has ' . Money::milliToQty(max(0, $after)) . ' left (reorder level ' . Money::milliToQty($level) . ').',
            'product', $productId, '/inventory?product=' . $productId, 'low:' . $locationId . ':' . $productId . ':' . date('Y-m-d'));
    }
}
