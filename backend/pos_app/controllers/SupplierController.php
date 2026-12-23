<?php
/** Suppliers: CRUD with optimistic concurrency, balance (invoices − payments) and recent activity. */

declare(strict_types=1);

final class SupplierController extends Controller
{
    private function present(TenantRepository $t, array $s): array
    {
        return [
            'id' => (int) $s['id'], 'name' => $s['name'], 'contact_person' => $s['contact_person'], 'phone' => $s['phone'],
            'email' => $s['email'], 'address' => $s['address'], 'tin' => $s['tin'], 'payment_terms_days' => (int) $s['payment_terms_days'],
            'balance' => Money::toPesewas((string) $s['balance']), 'row_version' => (int) $s['row_version'],
            'open_po_count' => (int) $t->value("SELECT COUNT(*) FROM purchase_orders WHERE shop_id = :shop_id AND supplier_id = :s AND status IN ('draft','sent','partially_received')", ['s' => (int) $s['id']]),
            'overdue_total' => Money::toPesewas((string) $t->value("SELECT COALESCE(SUM(i.total - COALESCE((SELECT SUM(p.amount) FROM supplier_payments p WHERE p.shop_id = i.shop_id AND p.invoice_id = i.id), 0)), 0)
                FROM supplier_invoices i WHERE i.shop_id = :shop_id AND i.supplier_id = :s AND i.status IN ('open','approved','partially_paid') AND i.due_date < :d",
                ['s' => (int) $s['id'], 'd' => Clock::today()])),
            'created_at' => Clock::iso($s['created_at']),
        ];
    }

    private const RULES = [
        'name' => 'required|string|min:2|max:150', 'contact_person' => 'nullable|string|max:120', 'phone' => 'nullable|phone',
        'email' => 'nullable|email', 'address' => 'nullable|string|max:255', 'tin' => 'nullable|string|max:20',
        'payment_terms_days' => 'nullable|integer|min:0|max:365',
    ];

    public function index(Request $req): Response
    {
        $t = $this->tenant($req);
        $pg = Paginator::fromRequest($req, ['name' => 's.name', 'balance' => 's.balance', 'created_at' => 's.id'], 'name');
        $where = 'FROM suppliers s WHERE s.shop_id = :shop_id AND s.deleted_at IS NULL';
        $params = [];
        if (($like = $pg->like()) !== null) {
            $where .= ' AND (s.name LIKE :q OR s.phone LIKE :q2 OR s.contact_person LIKE :q3)';
            $params += ['q' => $like, 'q2' => $like, 'q3' => $like];
        }
        if ($req->query('owing') === '1') {
            $where .= ' AND s.balance > 0';
        }
        [$rows, $total] = $pg->run($t, 's.*', $where, $params);
        $sum = Money::toPesewas((string) $t->value('SELECT COALESCE(SUM(balance), 0) FROM suppliers WHERE shop_id = :shop_id AND deleted_at IS NULL'));
        return $pg->response(array_map(fn (array $s): array => $this->present($t, $s), $rows), $total, ['total_payable' => $sum]);
    }

    public function show(Request $req): Response
    {
        $t = $this->tenant($req);
        $s = $t->findOrFail('suppliers', $req->paramInt('id'), 'Supplier');
        $out = $this->present($t, $s);
        $out['purchase_orders'] = array_map(static fn (array $p): array => [
            'id' => (int) $p['id'], 'po_no' => $p['po_no'], 'status' => $p['status'], 'order_date' => $p['order_date'], 'total' => Money::toPesewas((string) $p['total']),
        ], $t->all('SELECT id, po_no, status, order_date, total FROM purchase_orders WHERE shop_id = :shop_id AND supplier_id = :s ORDER BY id DESC LIMIT 20', ['s' => (int) $s['id']]));
        $out['invoices'] = array_map(static fn (array $i): array => [
            'id' => (int) $i['id'], 'invoice_no' => $i['invoice_no'], 'invoice_date' => $i['invoice_date'], 'due_date' => $i['due_date'],
            'status' => $i['status'], 'match_status' => $i['match_status'], 'total' => Money::toPesewas((string) $i['total']), 'paid' => Money::toPesewas((string) $i['paid']),
        ], $t->all('SELECT i.*, (SELECT COALESCE(SUM(amount), 0) FROM supplier_payments p WHERE p.shop_id = i.shop_id AND p.invoice_id = i.id) paid
                    FROM supplier_invoices i WHERE i.shop_id = :shop_id AND i.supplier_id = :s ORDER BY i.id DESC LIMIT 20', ['s' => (int) $s['id']]));
        $out['payments'] = array_map(static fn (array $p): array => [
            'id' => (int) $p['id'], 'amount' => Money::toPesewas((string) $p['amount']), 'method' => $p['method'], 'reference' => $p['reference'],
            'paid_at' => Clock::iso($p['paid_at']), 'invoice_no' => $p['invoice_no'],
        ], $t->all('SELECT p.*, i.invoice_no FROM supplier_payments p LEFT JOIN supplier_invoices i ON i.id = p.invoice_id
                    WHERE p.shop_id = :shop_id AND p.supplier_id = :s ORDER BY p.id DESC LIMIT 20', ['s' => (int) $s['id']]));
        return $this->ok($out);
    }

    public function store(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $in = $this->validate($req, self::RULES);
        if ($t->value('SELECT id FROM suppliers WHERE shop_id = :shop_id AND name = :n AND deleted_at IS NULL', ['n' => $in['name']]) !== null) {
            throw ValidationException::field('name', 'A supplier with this name already exists.');
        }
        $id = DB::transaction(function () use ($ctx, $t, $in): int {
            $id = $t->insert('suppliers', ['name' => $in['name'], 'contact_person' => $in['contact_person'], 'phone' => $in['phone'], 'email' => $in['email'],
                'address' => $in['address'], 'tin' => $in['tin'], 'payment_terms_days' => $in['payment_terms_days'] ?? 30]);
            AuditService::log($ctx, 'supplier.created', 'supplier', $id, null, ['name' => $in['name']]);
            return $id;
        });
        return $this->created($req, $this->present($t, $t->findOrFail('suppliers', $id)), 'supplier', $id, 'Supplier added');
    }

    public function update(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $s = $t->findOrFail('suppliers', $req->paramInt('id'), 'Supplier');
        $rules = array_map(static fn (string $r): string => 'sometimes|' . str_replace('required|', '', $r), self::RULES) + ['row_version' => 'nullable|integer'];
        $in = $this->validate($req, $rules);
        $data = [];
        foreach (array_keys(self::RULES) as $k) {
            if (array_key_exists($k, $req->json())) {
                $data[$k] = $in[$k];
            }
        }
        if (isset($data['name']) && $data['name'] === null) {
            throw ValidationException::field('name', 'The name is required.');
        }
        DB::transaction(function () use ($ctx, $t, $s, $data, $in, $req): void {
            $t->updateVersioned('suppliers', (int) $s['id'], $data, $in['row_version'] ?? $req->ifMatchVersion());
            AuditService::log($ctx, 'supplier.updated', 'supplier', (int) $s['id'], $s, array_merge($s, $data));
        });
        return $this->ok($this->present($t, $t->findOrFail('suppliers', (int) $s['id'])), 'Supplier updated');
    }

    public function destroy(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $s = $t->findOrFail('suppliers', $req->paramInt('id'), 'Supplier');
        if (Money::toPesewas((string) $s['balance']) !== 0) {
            throw new UnprocessableException('Settle the supplier balance before removing this supplier.', 'SUPPLIER_HAS_BALANCE');
        }
        if ((int) $t->value("SELECT COUNT(*) FROM purchase_orders WHERE shop_id = :shop_id AND supplier_id = :s AND status IN ('draft','sent','partially_received')", ['s' => (int) $s['id']]) > 0) {
            throw new UnprocessableException('Close or cancel the open purchase orders first.', 'SUPPLIER_HAS_OPEN_PO');
        }
        DB::transaction(function () use ($ctx, $t, $s): void {
            $t->exec('UPDATE suppliers SET deleted_at = :n WHERE shop_id = :shop_id AND id = :id', ['n' => Clock::now(), 'id' => (int) $s['id']]);
            AuditService::log($ctx, 'supplier.deleted', 'supplier', (int) $s['id'], ['name' => $s['name']], null);
        });
        return $this->ok(null, 'Supplier removed');
    }
}
