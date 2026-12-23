<?php
/**
 * Loyalty ledger per customer; manual adjustments by loyalty.manage.
 */

declare(strict_types=1);

final class LoyaltyController extends Controller
{
    public function history(Request $req): Response
    {
        $t = $this->tenant($req);
        $c = $t->findOrFail('customers', $req->paramInt('id'), 'Customer');
        $rows = $t->all('SELECT l.*, s.sale_no FROM loyalty_transactions l LEFT JOIN sales s ON s.id = l.sale_id
                          WHERE l.shop_id = :shop_id AND l.customer_id = :c ORDER BY l.id DESC LIMIT 200', ['c' => (int) $c['id']]);
        return $this->ok([
            'points' => (int) $c['loyalty_points'],
            'settings' => Settings::get($this->ctx($req)->shopId(), 'loyalty', Settings::DEFAULTS['loyalty']),
            'history' => array_map(static fn (array $l): array => ['id' => (int) $l['id'], 'type' => $l['type'], 'points' => (int) $l['points'],
                'value' => Money::toPesewas((string) $l['value']), 'balance_after' => (int) $l['balance_after'], 'sale_no' => $l['sale_no'],
                'note' => $l['note'], 'created_at' => Clock::iso($l['created_at'])], $rows),
        ]);
    }

    public function adjust(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $c = $t->findOrFail('customers', $req->paramInt('id'), 'Customer');
        $in = $this->validate($req, ['points' => 'required|integer', 'reason' => 'required|string|min:3|max:255']);
        if ((int) $in['points'] === 0) {
            throw ValidationException::field('points', 'Enter a non-zero number of points.');
        }
        $bal = DB::transaction(function () use ($ctx, $t, $c, $in): int {
            $cur = (int) $t->value('SELECT loyalty_points FROM customers WHERE shop_id = :shop_id AND id = :id FOR UPDATE', ['id' => (int) $c['id']]);
            $new = $cur + (int) $in['points'];
            if ($new < 0) {
                throw ValidationException::field('points', 'The customer only has ' . $cur . ' points.');
            }
            $t->insert('loyalty_transactions', ['customer_id' => (int) $c['id'], 'type' => 'adjust', 'points' => (int) $in['points'],
                'balance_after' => $new, 'note' => $in['reason'], 'created_by' => $ctx->userIdOrFail()]);
            $t->exec('UPDATE customers SET loyalty_points = :p, row_version = row_version + 1 WHERE shop_id = :shop_id AND id = :id', ['p' => $new, 'id' => (int) $c['id']]);
            AuditService::log($ctx, 'loyalty.adjusted', 'customer', (int) $c['id'], ['points' => $cur], ['points' => $new], $in['reason']);
            return $new;
        });
        $this->resource($req, 'customer', (int) $c['id']);
        return $this->ok(['points' => $bal], 'Points adjusted');
    }
}
