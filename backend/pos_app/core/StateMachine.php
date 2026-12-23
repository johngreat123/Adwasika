<?php
/**
 * Workflow state machines, defined ONCE (Section 11C-5) and covered by tests.
 * Services call StateMachine::transition(), which runs the guarded UPDATE
 * ("… WHERE id = ? AND shop_id = ? AND status = <expected>") and returns 409 when 0 rows change.
 */

declare(strict_types=1);

final class StateMachine
{
    public const MAPS = [
        'stock_transfers' => [
            'draft'              => ['pending', 'cancelled'],
            'pending'            => ['approved', 'partially_approved', 'rejected', 'cancelled', 'completed'],
            'approved'           => ['in_transit', 'cancelled', 'completed'],
            'partially_approved' => ['in_transit', 'cancelled', 'completed'],
            'in_transit'         => ['completed'],
            'rejected'           => [],
            'completed'          => [],
            'cancelled'          => [],
        ],
        'stock_adjustments' => [
            'pending'   => ['approved', 'rejected', 'cancelled'],
            'approved'  => [],
            'rejected'  => [],
            'cancelled' => [],
        ],
        'purchase_orders' => [
            'draft'              => ['sent', 'cancelled'],
            'sent'               => ['partially_received', 'received', 'cancelled', 'closed'],
            'partially_received' => ['partially_received', 'received', 'closed'],
            'received'           => ['closed'],
            'closed'             => [],
            'cancelled'          => [],
        ],
        'inventory_audits' => [
            'draft'     => ['counting', 'cancelled'],
            'counting'  => ['submitted', 'cancelled'],
            'submitted' => ['approved', 'rejected', 'counting'],
            'approved'  => ['posted'],
            'rejected'  => ['counting', 'cancelled'],
            'posted'    => [],
            'cancelled' => [],
        ],
        'expenses' => [
            'pending'  => ['approved', 'rejected', 'void'],
            'approved' => ['void'],
            'rejected' => [],
            'void'     => [],
        ],
        'supplier_invoices' => [
            'open'           => ['approved', 'void'],
            'approved'       => ['partially_paid', 'paid', 'void'],
            'partially_paid' => ['partially_paid', 'paid'],
            'paid'           => [],
            'void'           => [],
        ],
        'shifts' => [
            'open'   => ['closed'],
            'closed' => [],
        ],
        'subscriptions' => [
            'trial'           => ['active', 'grace', 'expired', 'suspended', 'cancelled', 'pending_payment'],
            'pending_payment' => ['active', 'trial', 'expired', 'suspended', 'cancelled'],
            'active'          => ['active', 'grace', 'expired', 'suspended', 'cancelled'],
            'grace'           => ['active', 'expired', 'suspended', 'cancelled'],
            'expired'         => ['active', 'suspended', 'cancelled'],
            'suspended'       => ['active', 'expired', 'cancelled', 'trial', 'grace'],
            'cancelled'       => ['active'],
        ],
        'payments' => [
            'initiated' => ['pending', 'paid', 'failed', 'cancelled'],
            'pending'   => ['paid', 'failed', 'cancelled'],
            'paid'      => ['refunded'],
            'failed'    => ['paid'],
            'cancelled' => [],
            'refunded'  => [],
        ],
        'held_sales' => [
            'held'      => ['resumed', 'discarded', 'completed'],
            'resumed'   => ['held', 'completed', 'discarded'],
            'discarded' => [],
            'completed' => [],
        ],
        'data_exports' => [
            'queued'  => ['running', 'failed'],
            'running' => ['ready', 'failed', 'queued'],
            'ready'   => ['expired'],
            'failed'  => ['queued'],
            'expired' => [],
        ],
        'reconciliation_exceptions' => [
            'open'          => ['investigating', 'resolved', 'ignored'],
            'investigating' => ['open', 'resolved', 'ignored'],
            'resolved'      => [],
            'ignored'       => ['open'],
        ],
        'fraud_alerts' => [
            'open'      => ['reviewed', 'dismissed', 'escalated'],
            'escalated' => ['reviewed', 'dismissed'],
            'reviewed'  => [],
            'dismissed' => [],
        ],
        'day_closures' => [
            'open'     => ['closed'],
            'closed'   => ['reopened'],
            'reopened' => ['closed'],
        ],
    ];

    public static function canTransition(string $entity, string $from, string $to): bool
    {
        return in_array($to, self::MAPS[$entity][$from] ?? [], true);
    }

    public static function assert(string $entity, string $from, string $to): void
    {
        if (!isset(self::MAPS[$entity])) {
            throw new LogicException('Unknown state machine: ' . $entity);
        }
        if (!self::canTransition($entity, $from, $to)) {
            throw new ConflictException("Cannot change status from '$from' to '$to'.", 'INVALID_TRANSITION', ['from' => $from, 'to' => $to]);
        }
    }

    /**
     * Guarded transition. $extra are additional columns to set. $guards are extra WHERE
     * conditions (e.g. maker–checker "created_by <> :approver"). 0 rows changed → 409.
     */
    public static function transition(TenantRepository $t, string $table, int $id, string $from, string $to, array $extra = [], string $guardSql = '', array $guardParams = []): void
    {
        self::assert($table, $from, $to);
        $set = ['status' => $to] + $extra;
        $params = DB::prefixKeys($set, 's_') + $guardParams + ['id' => $id, 'expected_status' => $from];
        $sql = "UPDATE $table SET " . DB::setClause($set, 's_') . " WHERE shop_id = :shop_id AND id = :id AND status = :expected_status" . ($guardSql !== '' ? ' AND ' . $guardSql : '');
        if ($t->exec($sql, $params) === 0) {
            throw new ConflictException('This record was changed by someone else (or the action was already done). Reload and try again.', 'STATE_CONFLICT', ['expected_status' => $from]);
        }
    }
}
