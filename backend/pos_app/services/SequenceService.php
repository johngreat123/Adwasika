<?php
/**
 * Per-shop document numbers from shop_sequences (Section 5.3) — never MAX(id)+1.
 * Must run INSIDE the transaction that creates the record: the row lock is held until
 * commit, and a rollback also rolls the counter back (no wasted or duplicate numbers).
 */

declare(strict_types=1);

final class SequenceService
{
    public static function next(int $shopId, string $name): int
    {
        if (!DB::inTransaction()) {
            throw new LogicException('SequenceService::next must run inside a transaction');
        }
        DB::exec('INSERT IGNORE INTO shop_sequences (shop_id, seq_name, next_value) VALUES (:s, :n, 1)', ['s' => $shopId, 'n' => $name]);
        $v = (int) DB::value('SELECT next_value FROM shop_sequences WHERE shop_id = :s AND seq_name = :n FOR UPDATE', ['s' => $shopId, 'n' => $name]);
        DB::exec('UPDATE shop_sequences SET next_value = next_value + 1 WHERE shop_id = :s AND seq_name = :n', ['s' => $shopId, 'n' => $name]);
        return $v;
    }

    public static function prefix(int $shopId): string
    {
        return (string) DB::value('SELECT sku_prefix FROM shops WHERE id = :s', ['s' => $shopId]);
    }

    /** MEL-0001 (SKU / barcode). */
    public static function nextSku(int $shopId): string
    {
        return self::prefix($shopId) . '-' . str_pad((string) self::next($shopId, 'sku'), 4, '0', STR_PAD_LEFT);
    }

    /** MEL-000001 (sales, refunds, voids). */
    public static function nextSaleNo(int $shopId): string
    {
        return self::prefix($shopId) . '-' . str_pad((string) self::next($shopId, 'sale'), 6, '0', STR_PAD_LEFT);
    }

    /** MEL-S006 (staff numbers). */
    public static function nextStaffNo(int $shopId): string
    {
        return self::prefix($shopId) . '-S' . str_pad((string) self::next($shopId, 'staff'), 3, '0', STR_PAD_LEFT);
    }

    /** TRF-000002, PO-000001, GRN-000001, AUD-000001, ADJ-000001, SINV-000001. */
    public static function nextDoc(int $shopId, string $seq): string
    {
        $prefix = match ($seq) {
            'transfer'         => 'TRF',
            'po'               => 'PO',
            'grn'              => 'GRN',
            'audit'            => 'AUD',
            'adjustment'       => 'ADJ',
            'supplier_invoice' => 'SINV',
            default            => strtoupper($seq),
        };
        return $prefix . '-' . str_pad((string) self::next($shopId, $seq), 6, '0', STR_PAD_LEFT);
    }
}
