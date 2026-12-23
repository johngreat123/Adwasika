<?php
/**
 * Customer debts: list, ageing, payments (FIFO allocation), write-off (step-up).
 */

declare(strict_types=1);

final class DebtController extends Controller
{
    public static function presentDebt(array $d): array
    {
        $out = Money::toPesewas((string) $d['amount']);
        $left = (int) ($d['outstanding'] ?? $out);
        $days = (int) floor((Clock::ts() - (int) strtotime((string) $d['due_date'])) / 86400);
        return [
            'id' => (int) $d['id'], 'customer_id' => (int) $d['customer_id'], 'sale_id' => $d['sale_id'] !== null ? (int) $d['sale_id'] : null,
            'sale_no' => $d['sale_no'] ?? null, 'customer' => $d['customer_name'] ?? null, 'phone' => $d['customer_phone'] ?? null,
            'location_id' => (int) $d['location_id'], 'amount' => $out, 'outstanding' => $left, 'due_date' => $d['due_date'],
            'days_overdue' => max(0, $days), 'overdue' => $days > 0 && $left > 0, 'note' => $d['note'], 'created_at' => Clock::iso($d['created_at']),
        ];
    }

    private static function presentPayment(TenantRepository $t, array $p): array
    {
        return [
            'id' => (int) $p['id'], 'customer_id' => (int) $p['customer_id'],
            'customer' => $p['customer_name'] ?? $t->value('SELECT name FROM customers WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $p['customer_id']]),
            'amount' => Money::toPesewas((string) $p['amount']), 'method' => $p['method'], 'momo_network' => $p['momo_network'],
            'reference' => $p['provider_reference'], 'note' => $p['note'],
            'received_by' => $t->value('SELECT name FROM users WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $p['received_by']]),
            'approved_by' => $p['approved_by'] !== null ? $t->value('SELECT name FROM users WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $p['approved_by']]) : null,
            'created_at' => Clock::iso($p['created_at']),
        ];
    }

    public function index(Request $req): Response
    {
        $t = $this->tenant($req);
        $pg = Paginator::fromRequest($req, ['due_date' => 'd.due_date', 'amount' => 'd.amount', 'created_at' => 'd.id'], 'due_date');
        $where = 'FROM customer_debts d JOIN customers c ON c.id = d.customer_id LEFT JOIN sales s ON s.id = d.sale_id
                  WHERE d.shop_id = :shop_id AND (d.amount - COALESCE((SELECT SUM(a.amount) FROM debt_payment_allocations a WHERE a.shop_id = d.shop_id AND a.debt_id = d.id), 0)) > 0';
        $params = [];
        if ($req->query('overdue') === '1') {
            $where .= ' AND d.due_date < :today';
            $params['today'] = Clock::today();
        }
        if ($cid = $req->queryInt('customer_id')) {
            $where .= ' AND d.customer_id = :cid';
            $params['cid'] = $cid;
        }
        if (($like = $pg->like()) !== null) {
            $where .= ' AND (c.name LIKE :q OR s.sale_no LIKE :q2)';
            $params += ['q' => $like, 'q2' => $like];
        }
        [$rows, $total] = $pg->run($t, 'd.*, c.name customer_name, c.phone customer_phone, s.sale_no,
            d.amount - COALESCE((SELECT SUM(a.amount) FROM debt_payment_allocations a WHERE a.shop_id = d.shop_id AND a.debt_id = d.id), 0) AS left_amt', $where, $params);
        $rows = array_map(static function (array $d): array {
            $d['outstanding'] = Money::toPesewas((string) $d['left_amt']);
            return self::presentDebt($d);
        }, $rows);
        return $pg->response(Redactor::forContext($this->ctx($req), $rows, true), $total);
    }

    public function customerDebts(Request $req): Response
    {
        $t = $this->tenant($req);
        $c = $t->findOrFail('customers', $req->paramInt('id'), 'Customer');
        $debts = array_map(static fn (array $d): array => self::presentDebt($d), DebtService::openDebts($t, (int) $c['id']));
        $payments = array_map(fn (array $p): array => self::presentPayment($t, $p),
            $t->all('SELECT * FROM debt_payments WHERE shop_id = :shop_id AND customer_id = :c ORDER BY id DESC LIMIT 100', ['c' => (int) $c['id']]));
        return $this->ok(['balance' => Money::toPesewas((string) $c['debt_balance']), 'credit_limit' => Money::toPesewas((string) $c['credit_limit']),
            'debts' => $debts, 'payments' => $payments]);
    }

    public function ageing(Request $req): Response
    {
        $t = $this->tenant($req);
        $rows = $t->all('SELECT d.*, c.name customer_name, c.phone customer_phone,
            d.amount - COALESCE((SELECT SUM(a.amount) FROM debt_payment_allocations a WHERE a.shop_id = d.shop_id AND a.debt_id = d.id), 0) AS left_amt
            FROM customer_debts d JOIN customers c ON c.id = d.customer_id WHERE d.shop_id = :shop_id');
        $buckets = ['current' => 0, 'd1_30' => 0, 'd31_60' => 0, 'd61_90' => 0, 'd90_plus' => 0];
        $byCustomer = [];
        foreach ($rows as $r) {
            $left = Money::toPesewas((string) $r['left_amt']);
            if ($left <= 0) {
                continue;
            }
            $days = (int) floor((Clock::ts() - (int) strtotime((string) $r['due_date'])) / 86400);
            $b = $days <= 0 ? 'current' : ($days <= 30 ? 'd1_30' : ($days <= 60 ? 'd31_60' : ($days <= 90 ? 'd61_90' : 'd90_plus')));
            $buckets[$b] += $left;
            $cid = (int) $r['customer_id'];
            $byCustomer[$cid] ??= ['customer_id' => $cid, 'customer' => $r['customer_name'], 'phone' => $r['customer_phone'], 'total' => 0] + array_fill_keys(array_keys($buckets), 0);
            $byCustomer[$cid][$b] += $left;
            $byCustomer[$cid]['total'] += $left;
        }
        usort($byCustomer, static fn ($a, $b) => $b['total'] <=> $a['total']);
        return $this->ok(Redactor::forContext($this->ctx($req), ['buckets' => $buckets, 'total' => array_sum($buckets), 'customers' => array_values($byCustomer)], true));
    }

    public function payments(Request $req): Response
    {
        $t = $this->tenant($req);
        $pg = Paginator::fromRequest($req, ['created_at' => 'p.id', 'amount' => 'p.amount'], '-created_at');
        $where = 'FROM debt_payments p JOIN customers c ON c.id = p.customer_id WHERE p.shop_id = :shop_id';
        $params = [];
        if (($m = $req->query('method')) && in_array($m, ['cash', 'momo', 'card', 'bank', 'reversal', 'write_off'], true)) {
            $where .= ' AND p.method = :m';
            $params['m'] = $m;
        }
        if (($like = $pg->like()) !== null) {
            $where .= ' AND c.name LIKE :q';
            $params['q'] = $like;
        }
        [$rows, $total] = $pg->run($t, 'p.*, c.name customer_name', $where, $params);
        return $pg->response(array_map(fn (array $p): array => self::presentPayment($t, $p), $rows), $total);
    }

    public function pay(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $c = $t->findOrFail('customers', $req->paramInt('id'), 'Customer');
        $in = $this->validate($req, ['amount' => 'required|money|positive', 'method' => 'required|string|in:cash,momo,card,bank',
            'momo_network' => 'nullable|string|in:mtn,telecel,at', 'reference' => 'nullable|string|max:100', 'location_id' => 'required|id',
            'client_uuid' => 'required|uuid', 'note' => 'nullable|string|max:255', 'debt_id' => 'nullable|id']);
        $ctx->requireLocation((int) $in['location_id']);
        $loc = $t->findOrFail('locations', (int) $in['location_id'], 'Location');
        if ($loc['type'] === 'branch') {
            throw new UnprocessableException('Credit payments are collected at the warehouse, not at a branch till.', 'WAREHOUSE_ONLY');
        }
        $id = DB::transaction(function () use ($ctx, $t, $c, $in): int {
            $shift = null;
            $id = DebtService::pay($ctx, (int) $c['id'], Money::toPesewas($in['amount']), $in['method'], [
                'momo_network' => $in['momo_network'], 'reference' => $in['reference'], 'client_uuid' => $in['client_uuid'],
                'location_id' => $in['location_id'], 'shift_id' => $shift !== null ? (int) $shift['id'] : null, 'note' => $in['note'], 'debt_id' => $in['debt_id'],
            ]);
            AuditService::log($ctx, 'debt.payment', 'customer', (int) $c['id'], null, ['amount' => $in['amount'], 'method' => $in['method'], 'payment_id' => $id]);
            return $id;
        });
        $this->resource($req, 'debt_payment', $id);
        $fresh = $t->findOrFail('customers', (int) $c['id']);
        return $this->ok(['payment' => self::presentPayment($t, $t->findOrFail('debt_payments', $id)), 'balance' => Money::toPesewas((string) $fresh['debt_balance'])],
            'Payment recorded');
    }

    public function writeOff(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $c = $t->findOrFail('customers', $req->paramInt('id'), 'Customer');
        $in = $this->validate($req, ['amount' => 'required|money|positive', 'reason' => 'required|string|min:5|max:255', 'client_uuid' => 'required|uuid']);
        $id = DB::transaction(function () use ($ctx, $c, $in): int {
            $id = DebtService::pay($ctx, (int) $c['id'], Money::toPesewas($in['amount']), 'write_off', ['client_uuid' => $in['client_uuid'],
                'approved_by' => $ctx->userIdOrFail(), 'note' => $in['reason']]);
            AuditService::log($ctx, 'debt.write_off', 'customer', (int) $c['id'], null, ['amount' => $in['amount']], $in['reason']);
            return $id;
        });
        $this->resource($req, 'debt_payment', $id);
        return $this->ok(['balance' => Money::toPesewas((string) $t->value('SELECT debt_balance FROM customers WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $c['id']]))],
            'Debt written off');
    }
}
