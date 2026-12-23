<?php
/**
 * Customer debts (credit sales). Payments are allocated oldest-due-first (FIFO) through
 * debt_payment_allocations; customers.debt_balance is a cache of Σ debts − Σ allocations.
 */

declare(strict_types=1);

final class DebtService
{
    /** Open debts of a customer with their outstanding amount (pesewas), oldest due first. */
    public static function openDebts(TenantRepository $t, int $customerId): array
    {
        $rows = $t->all('SELECT d.*, COALESCE((SELECT SUM(a.amount) FROM debt_payment_allocations a WHERE a.shop_id = d.shop_id AND a.debt_id = d.id), 0) paid
                           FROM customer_debts d WHERE d.shop_id = :shop_id AND d.customer_id = :c ORDER BY d.due_date, d.id', ['c' => $customerId]);
        $out = [];
        foreach ($rows as $r) {
            $left = Money::toPesewas((string) $r['amount']) - Money::toPesewas((string) $r['paid']);
            $r['outstanding'] = $left;
            $out[] = $r;
        }
        return $out;
    }

    /** Recompute the cached balance from the ledger. */
    public static function refreshBalance(TenantRepository $t, int $customerId): int
    {
        $owed = Money::toPesewas((string) $t->value('SELECT COALESCE(SUM(amount), 0) FROM customer_debts WHERE shop_id = :shop_id AND customer_id = :c', ['c' => $customerId]));
        $paid = Money::toPesewas((string) $t->value('SELECT COALESCE(SUM(a.amount), 0) FROM debt_payment_allocations a JOIN customer_debts d ON d.id = a.debt_id
                                                       WHERE a.shop_id = :shop_id AND d.customer_id = :c', ['c' => $customerId]));
        $bal = max(0, $owed - $paid);
        $t->exec('UPDATE customers SET debt_balance = :b, row_version = row_version + 1 WHERE shop_id = :shop_id AND id = :id', ['b' => Money::format($bal), 'id' => $customerId]);
        return $bal;
    }

    /**
     * Record a payment and allocate it FIFO (or to the given debt first).
     * @return int debt_payment id
     */
    public static function pay(AuthContext $ctx, int $customerId, int $amount, string $method, array $extra = []): int
    {
        $t = $ctx->tenant();
        $cust = $t->one('SELECT * FROM customers WHERE shop_id = :shop_id AND id = :id AND deleted_at IS NULL FOR UPDATE', ['id' => $customerId]);
        if ($cust === null) {
            throw new NotFoundException('Customer not found.');
        }
        if (!empty($extra['client_uuid']) && ($id = $t->value('SELECT id FROM debt_payments WHERE shop_id = :shop_id AND client_uuid = :u', ['u' => $extra['client_uuid']])) !== null) {
            return (int) $id;
        }
        $debts = array_values(array_filter(self::openDebts($t, $customerId), static fn (array $d): bool => $d['outstanding'] > 0));
        $owed = array_sum(array_column($debts, 'outstanding'));
        if ($owed <= 0) {
            throw new UnprocessableException('This customer does not owe anything.', 'NO_DEBT');
        }
        if ($amount > $owed) {
            throw ValidationException::field('amount', 'The customer owes only ₵' . Money::format($owed) . '.');
        }
        if (!empty($extra['debt_id'])) {
            usort($debts, static fn ($a, $b) => ((int) $b['id'] === (int) $extra['debt_id']) <=> ((int) $a['id'] === (int) $extra['debt_id']));
        }
        $pid = $t->insert('debt_payments', [
            'customer_id' => $customerId, 'amount' => Money::format($amount), 'method' => $method,
            'momo_network' => $extra['momo_network'] ?? null, 'provider_reference' => $extra['reference'] ?? null,
            'client_uuid' => $extra['client_uuid'] ?? Uuid::v4(), 'location_id' => $extra['location_id'] ?? null, 'shift_id' => $extra['shift_id'] ?? null,
            'reference_sale_id' => $extra['reference_sale_id'] ?? null, 'received_by' => $ctx->userIdOrFail(),
            'approved_by' => $extra['approved_by'] ?? null, 'note' => $extra['note'] ?? null,
        ]);
        $left = $amount;
        foreach ($debts as $d) {
            if ($left <= 0) {
                break;
            }
            $a = min($left, $d['outstanding']);
            $t->insert('debt_payment_allocations', ['debt_payment_id' => $pid, 'debt_id' => (int) $d['id'], 'amount' => Money::format($a)]);
            $left -= $a;
        }
        self::refreshBalance($t, $customerId);
        return $pid;
    }

    /** Void/refund of a credit sale: the reversed credit reduces that sale's debt first. */
    public static function reduceForReversal(AuthContext $ctx, int $customerId, int $saleId, int $amount, int $reversalSaleId): void
    {
        $t = $ctx->tenant();
        $debts = array_values(array_filter(self::openDebts($t, $customerId), static fn (array $d): bool => $d['outstanding'] > 0));
        $owed = array_sum(array_column($debts, 'outstanding'));
        $amount = min($amount, $owed);
        if ($amount <= 0) {
            return;
        }
        $debtId = $t->value('SELECT id FROM customer_debts WHERE shop_id = :shop_id AND sale_id = :s', ['s' => $saleId]);
        self::pay($ctx, $customerId, $amount, 'reversal', ['reference_sale_id' => $reversalSaleId, 'debt_id' => $debtId !== null ? (int) $debtId : null,
            'note' => 'Reversal of credit sale']);
    }

    /** Opening balance (debt from before the system). */
    public static function openingBalance(AuthContext $ctx, int $customerId, int $amount, int $locationId, ?string $dueDate, ?string $note): int
    {
        $t = $ctx->tenant();
        $id = $t->insert('customer_debts', ['customer_id' => $customerId, 'sale_id' => null, 'location_id' => $locationId, 'amount' => Money::format($amount),
            'due_date' => $dueDate ?? Clock::today(), 'note' => $note ?? 'Opening balance', 'created_by' => $ctx->userIdOrFail()]);
        self::refreshBalance($t, $customerId);
        return $id;
    }
}
