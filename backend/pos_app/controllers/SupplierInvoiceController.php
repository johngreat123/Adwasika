<?php
/**
 * Supplier invoices with the 3-way match (recon #11), maker–checker payment approval and supplier payments.
 *   open → approved (match must be matched/overridden; approver ≠ creator) → partially_paid → paid; open/approved → void.
 */

declare(strict_types=1);

final class SupplierInvoiceController extends Controller
{
    private function paid(TenantRepository $t, int $invoiceId): int
    {
        return Money::toPesewas((string) $t->value('SELECT COALESCE(SUM(amount), 0) FROM supplier_payments WHERE shop_id = :shop_id AND invoice_id = :i', ['i' => $invoiceId]));
    }

    private function present(TenantRepository $t, array $i, bool $full = false): array
    {
        $paid = $this->paid($t, (int) $i['id']);
        $total = Money::toPesewas((string) $i['total']);
        $out = [
            'id' => (int) $i['id'], 'invoice_no' => $i['invoice_no'], 'invoice_date' => $i['invoice_date'], 'due_date' => $i['due_date'],
            'supplier' => ['id' => (int) $i['supplier_id'], 'name' => $t->value('SELECT name FROM suppliers WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $i['supplier_id']])],
            'po_id' => $i['po_id'] !== null ? (int) $i['po_id'] : null,
            'po_no' => $i['po_id'] !== null ? $t->value('SELECT po_no FROM purchase_orders WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $i['po_id']]) : null,
            'subtotal' => Money::toPesewas((string) $i['subtotal']), 'tax_total' => Money::toPesewas((string) $i['tax_total']), 'total' => $total,
            'paid' => $paid, 'outstanding' => max(0, $total - $paid), 'status' => $i['status'], 'match_status' => $i['match_status'],
            'override_reason' => $i['override_reason'], 'overridden_by' => PurchasingService::userName($t, $i['overridden_by'] !== null ? (int) $i['overridden_by'] : null),
            'approved_by' => PurchasingService::userName($t, $i['approved_for_payment_by'] !== null ? (int) $i['approved_for_payment_by'] : null),
            'approved_at' => Clock::iso($i['approved_at']), 'created_by' => PurchasingService::userName($t, (int) $i['created_by']),
            'created_by_id' => (int) $i['created_by'], 'has_attachment' => $i['file_path'] !== null,
            'overdue' => in_array($i['status'], ['open', 'approved', 'partially_paid'], true) && $i['due_date'] !== null && $i['due_date'] < Clock::today(),
            'row_version' => (int) $i['row_version'], 'created_at' => Clock::iso($i['created_at']),
        ];
        if ($full) {
            $out['items'] = array_map(static fn (array $r): array => [
                'product_id' => (int) $r['product_id'], 'name' => $r['name'], 'sku' => $r['sku'], 'qty' => Money::milliToQty(Money::qtyToMilli((string) $r['qty'])),
                'unit_cost' => Money::toPesewas((string) $r['unit_cost']), 'line_total' => Money::toPesewas((string) $r['line_total']),
            ], $t->all('SELECT i.*, p.name, p.sku FROM supplier_invoice_items i JOIN products p ON p.id = i.product_id WHERE i.shop_id = :shop_id AND i.invoice_id = :id ORDER BY p.name', ['id' => (int) $i['id']]));
            $out['match_details'] = Json::tryDecode($i['match_details'], null);
            $out['payments'] = array_map(static fn (array $p): array => [
                'id' => (int) $p['id'], 'amount' => Money::toPesewas((string) $p['amount']), 'method' => $p['method'], 'reference' => $p['reference'],
                'paid_at' => Clock::iso($p['paid_at']), 'note' => $p['note'],
            ], $t->all('SELECT * FROM supplier_payments WHERE shop_id = :shop_id AND invoice_id = :id ORDER BY id', ['id' => (int) $i['id']]));
        }
        return $out;
    }

    private function load(Request $req): array
    {
        return $this->tenant($req)->findOrFail('supplier_invoices', $req->paramInt('id'), 'Supplier invoice');
    }

    private function runMatch(TenantRepository $t, int $id): void
    {
        $inv = $t->findOrFail('supplier_invoices', $id);
        if ($inv['match_status'] === 'overridden') {
            return;
        }
        $m = PurchasingService::match($t, $inv);
        $t->exec('UPDATE supplier_invoices SET match_status = :m, match_details = :d WHERE shop_id = :shop_id AND id = :id',
            ['m' => $m['status'], 'd' => Json::encode($m['details']), 'id' => $id]);
    }

    public function index(Request $req): Response
    {
        $t = $this->tenant($req);
        $pg = Paginator::fromRequest($req, ['created_at' => 'i.id', 'due_date' => 'i.due_date', 'total' => 'i.total'], '-created_at');
        $where = 'FROM supplier_invoices i JOIN suppliers s ON s.id = i.supplier_id WHERE i.shop_id = :shop_id';
        $params = [];
        if ($v = $req->queryInt('supplier_id')) {
            $where .= ' AND i.supplier_id = :sid';
            $params['sid'] = $v;
        }
        $st = $req->query('status');
        if ($st === 'unpaid') {
            $where .= " AND i.status IN ('open','approved','partially_paid')";
        } elseif (is_string($st) && in_array($st, ['open', 'approved', 'partially_paid', 'paid', 'void'], true)) {
            $where .= ' AND i.status = :st';
            $params['st'] = $st;
        }
        if (($m = $req->query('match_status')) && in_array($m, ['pending', 'matched', 'mismatch', 'overridden'], true)) {
            $where .= ' AND i.match_status = :ms';
            $params['ms'] = $m;
        }
        if ($req->query('overdue') === '1') {
            $where .= " AND i.status IN ('open','approved','partially_paid') AND i.due_date < :today";
            $params['today'] = Clock::today();
        }
        if (($like = $pg->like()) !== null) {
            $where .= ' AND (i.invoice_no LIKE :q OR s.name LIKE :q2)';
            $params += ['q' => $like, 'q2' => $like];
        }
        [$rows, $total] = $pg->run($t, 'i.*', $where, $params);
        return $pg->response(array_map(fn (array $i): array => $this->present($t, $i), $rows), $total);
    }

    public function show(Request $req): Response
    {
        return $this->ok($this->present($this->tenant($req), $this->load($req), true));
    }

    public function store(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $in = $this->validate($req, [
            'supplier_id' => 'nullable|id', 'po_id' => 'nullable|id', 'invoice_no' => 'required|string|min:1|max:64', 'invoice_date' => 'required|date',
            'due_date' => 'nullable|date', 'tax_total' => 'nullable|money', 'items' => 'required|list|min:1|max:300',
        ]);
        $po = $in['po_id'] !== null ? $t->findOrFail('purchase_orders', $in['po_id'], 'Purchase order') : null;
        $supplierId = $po !== null ? (int) $po['supplier_id'] : $in['supplier_id'];
        if ($supplierId === null) {
            throw ValidationException::field('supplier_id', 'Choose the supplier (or the purchase order).');
        }
        $sup = $t->findOrFail('suppliers', $supplierId, 'Supplier');
        if ($t->value('SELECT id FROM supplier_invoices WHERE shop_id = :shop_id AND supplier_id = :s AND invoice_no = :n', ['s' => $supplierId, 'n' => $in['invoice_no']]) !== null) {
            throw ValidationException::field('invoice_no', 'This supplier invoice number was already entered.');
        }
        [$lines, $sub] = PurchasingService::lines($t, $in['items']);
        $tax = Money::toPesewas($in['tax_total'] ?? '0');
        $due = $in['due_date'] ?? date('Y-m-d', strtotime($in['invoice_date'] . ' +' . (int) $sup['payment_terms_days'] . ' days'));
        $id = DB::transaction(function () use ($ctx, $t, $in, $supplierId, $po, $lines, $sub, $tax, $due): int {
            $id = $t->insert('supplier_invoices', [
                'supplier_id' => $supplierId, 'po_id' => $po !== null ? (int) $po['id'] : null, 'invoice_no' => $in['invoice_no'],
                'invoice_date' => $in['invoice_date'], 'due_date' => $due, 'subtotal' => Money::format($sub), 'tax_total' => Money::format($tax),
                'total' => Money::format($sub + $tax), 'created_by' => $ctx->userIdOrFail(),
            ]);
            foreach ($lines as $l) {
                $t->insert('supplier_invoice_items', ['invoice_id' => $id, 'product_id' => $l['product_id'], 'qty' => Money::milliToQty($l['qty_milli']),
                    'unit_cost' => Money::format($l['unit_cost']), 'line_total' => Money::format($l['line_total'])]);
            }
            $this->runMatch($t, $id);
            PurchasingService::refreshSupplierBalance($t, $supplierId);
            $inv = $t->findOrFail('supplier_invoices', $id);
            AuditService::log($ctx, 'supplier_invoice.created', 'supplier_invoice', $id, null,
                ['invoice_no' => $in['invoice_no'], 'total' => $inv['total'], 'match_status' => $inv['match_status']]);
            if ($inv['match_status'] === 'mismatch') {
                NotificationService::toPermission($ctx->shopId, 'supplier_invoice.manage', null, 'invoice.mismatch', 'Invoice ' . $in['invoice_no'] . ' does not match its PO / delivery',
                    'Payment is blocked until it is corrected or overridden with a reason.', 'supplier_invoice', $id, '/purchasing?invoice=' . $id, 'inv_mismatch:' . $id);
            }
            return $id;
        });
        return $this->created($req, $this->present($t, $t->findOrFail('supplier_invoices', $id), true), 'supplier_invoice', $id, 'Invoice recorded');
    }

    public function attach(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $i = $this->load($req);
        $file = $req->file('file');
        if ($file === null) {
            throw ValidationException::field('file', 'Choose the scanned invoice (image or PDF).');
        }
        $path = Uploader::privateFile($file, $ctx->shopId, 'supplier_invoices');
        $t->exec('UPDATE supplier_invoices SET file_path = :p WHERE shop_id = :shop_id AND id = :id', ['p' => $path, 'id' => (int) $i['id']]);
        AuditService::log($ctx, 'supplier_invoice.attached', 'supplier_invoice', (int) $i['id']);
        return $this->ok($this->present($t, $t->findOrFail('supplier_invoices', (int) $i['id']), true), 'Scan attached');
    }

    public function attachment(Request $req): Response
    {
        $i = $this->load($req);
        $path = $i['file_path'] !== null ? Uploader::privatePath((string) $i['file_path']) : null;
        if ($path === null || !is_file($path)) {
            throw new NotFoundException('No scan is attached to this invoice.');
        }
        return Response::file($path, Uploader::mimeOf($path), 'invoice-' . preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $i['invoice_no']) . '.' . pathinfo($path, PATHINFO_EXTENSION), true);
    }

    public function rematch(Request $req): Response
    {
        $t = $this->tenant($req);
        $i = $this->load($req);
        if (!in_array($i['status'], ['open'], true)) {
            throw new ConflictException('Only an open invoice can be re-matched.', 'INVALID_STATE');
        }
        DB::transaction(fn () => $this->runMatch($t, (int) $i['id']));
        return $this->ok($this->present($t, $t->findOrFail('supplier_invoices', (int) $i['id']), true), 'Match checked again');
    }

    public function overrideMatch(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $i = $this->load($req);
        $in = $this->validate($req, ['reason' => 'required|string|min:5|max:255']);
        if ($i['status'] !== 'open' || !in_array($i['match_status'], ['pending', 'mismatch'], true)) {
            throw new ConflictException('There is no mismatch to override on this invoice.', 'INVALID_STATE');
        }
        DB::transaction(function () use ($ctx, $t, $i, $in): void {
            $n = $t->exec("UPDATE supplier_invoices SET match_status = 'overridden', override_reason = :r, overridden_by = :u, row_version = row_version + 1
                           WHERE shop_id = :shop_id AND id = :id AND match_status = :m", ['r' => $in['reason'], 'u' => $ctx->userIdOrFail(), 'id' => (int) $i['id'], 'm' => $i['match_status']]);
            if ($n !== 1) {
                throw new ConflictException('The invoice changed. Reload and try again.', 'CONFLICT');
            }
            AuditService::log($ctx, 'supplier_invoice.match_overridden', 'supplier_invoice', (int) $i['id'], ['match_status' => $i['match_status']], ['match_status' => 'overridden'], $in['reason']);
        });
        return $this->ok($this->present($t, $t->findOrFail('supplier_invoices', (int) $i['id']), true), 'Match overridden');
    }

    public function approve(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $i = $this->load($req);
        if (!in_array($i['match_status'], ['matched', 'overridden'], true)) {
            throw new UnprocessableException('Payment is blocked: the invoice does not match the purchase order and goods received. Correct it or override with a reason.', 'MATCH_REQUIRED');
        }
        if ((int) $i['created_by'] === $ctx->userIdOrFail()) {
            throw new ForbiddenException('You entered this invoice, so someone else must approve it for payment.', 'MAKER_CHECKER');
        }
        DB::transaction(function () use ($ctx, $t, $i): void {
            StateMachine::transition($t, 'supplier_invoices', (int) $i['id'], 'open', 'approved', ['approved_for_payment_by' => $ctx->userIdOrFail(), 'approved_at' => Clock::now()],
                'created_by <> :me', ['me' => $ctx->userIdOrFail()]);
            AuditService::log($ctx, 'supplier_invoice.approved', 'supplier_invoice', (int) $i['id'], ['status' => 'open'], ['status' => 'approved']);
        });
        return $this->ok($this->present($t, $t->findOrFail('supplier_invoices', (int) $i['id']), true), 'Approved for payment');
    }

    public function void(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $i = $this->load($req);
        $in = $this->validate($req, ['reason' => 'required|string|min:3|max:255']);
        if ($this->paid($t, (int) $i['id']) > 0) {
            throw new UnprocessableException('Payments were made against this invoice; it cannot be voided.', 'INVOICE_HAS_PAYMENTS');
        }
        DB::transaction(function () use ($ctx, $t, $i, $in): void {
            StateMachine::transition($t, 'supplier_invoices', (int) $i['id'], (string) $i['status'], 'void');
            PurchasingService::refreshSupplierBalance($t, (int) $i['supplier_id']);
            AuditService::log($ctx, 'supplier_invoice.voided', 'supplier_invoice', (int) $i['id'], ['status' => $i['status']], ['status' => 'void'], $in['reason']);
        });
        return $this->ok($this->present($t, $t->findOrFail('supplier_invoices', (int) $i['id']), true), 'Invoice voided');
    }

    public function payments(Request $req): Response
    {
        $t = $this->tenant($req);
        $pg = Paginator::fromRequest($req, ['paid_at' => 'p.paid_at', 'amount' => 'p.amount'], '-paid_at');
        $where = 'FROM supplier_payments p JOIN suppliers s ON s.id = p.supplier_id LEFT JOIN supplier_invoices i ON i.id = p.invoice_id WHERE p.shop_id = :shop_id';
        $params = [];
        if ($v = $req->queryInt('supplier_id')) {
            $where .= ' AND p.supplier_id = :sid';
            $params['sid'] = $v;
        }
        if (($like = $pg->like()) !== null) {
            $where .= ' AND (s.name LIKE :q OR p.reference LIKE :q2 OR i.invoice_no LIKE :q3)';
            $params += ['q' => $like, 'q2' => $like, 'q3' => $like];
        }
        [$rows, $total] = $pg->run($t, 'p.*, s.name supplier_name, i.invoice_no', $where, $params);
        return $pg->response(array_map(static fn (array $p): array => [
            'id' => (int) $p['id'], 'supplier' => ['id' => (int) $p['supplier_id'], 'name' => $p['supplier_name']],
            'invoice_id' => $p['invoice_id'] !== null ? (int) $p['invoice_id'] : null, 'invoice_no' => $p['invoice_no'],
            'amount' => Money::toPesewas((string) $p['amount']), 'method' => $p['method'], 'reference' => $p['reference'], 'note' => $p['note'],
            'paid_at' => Clock::iso($p['paid_at']), 'paid_by' => PurchasingService::userName($t, (int) $p['paid_by']),
        ], $rows), $total);
    }

    public function pay(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $in = $this->validate($req, [
            'supplier_id' => 'nullable|id', 'invoice_id' => 'nullable|id', 'amount' => 'required|money|positive',
            'method' => 'required|string|in:cash,momo,bank,cheque,card', 'reference' => 'nullable|string|max:100', 'note' => 'nullable|string|max:255',
            'paid_at' => 'nullable|date', 'client_uuid' => 'required|uuid',
        ]);
        $amount = Money::toPesewas($in['amount']);
        $inv = $in['invoice_id'] !== null ? $t->findOrFail('supplier_invoices', $in['invoice_id'], 'Supplier invoice') : null;
        $supplierId = $inv !== null ? (int) $inv['supplier_id'] : $in['supplier_id'];
        if ($supplierId === null) {
            throw ValidationException::field('supplier_id', 'Choose the supplier or the invoice being paid.');
        }
        $t->findOrFail('suppliers', $supplierId, 'Supplier');
        if ($in['paid_at'] !== null) {
            PeriodLockMiddleware::assertOpen($ctx->shopId, $in['paid_at']);
        }
        $id = DB::transaction(function () use ($ctx, $t, $in, $inv, $supplierId, $amount): int {
            if (($existing = $t->value('SELECT id FROM supplier_payments WHERE shop_id = :shop_id AND client_uuid = :u', ['u' => $in['client_uuid']])) !== null) {
                return (int) $existing;
            }
            if ($inv !== null) {
                $inv = $t->one('SELECT * FROM supplier_invoices WHERE shop_id = :shop_id AND id = :id FOR UPDATE', ['id' => (int) $inv['id']]);
                if (!in_array($inv['status'], ['approved', 'partially_paid'], true)) {
                    throw new UnprocessableException('Only an invoice approved for payment can be paid.', 'INVOICE_NOT_APPROVED');
                }
                $outstanding = Money::toPesewas((string) $inv['total']) - $this->paid($t, (int) $inv['id']);
                if ($amount > $outstanding) {
                    throw ValidationException::field('amount', 'Only GHS ' . Money::format($outstanding) . ' is outstanding on this invoice.');
                }
            }
            $id = $t->insert('supplier_payments', [
                'supplier_id' => $supplierId, 'invoice_id' => $inv !== null ? (int) $inv['id'] : null, 'amount' => Money::format($amount),
                'method' => $in['method'], 'reference' => $in['reference'], 'paid_at' => $in['paid_at'] !== null ? $in['paid_at'] . ' 12:00:00' : Clock::now(),
                'paid_by' => $ctx->userIdOrFail(), 'client_uuid' => $in['client_uuid'], 'note' => $in['note'],
            ]);
            if ($inv !== null) {
                $left = Money::toPesewas((string) $inv['total']) - $this->paid($t, (int) $inv['id']);
                StateMachine::transition($t, 'supplier_invoices', (int) $inv['id'], (string) $inv['status'], $left <= 0 ? 'paid' : 'partially_paid');
            }
            PurchasingService::refreshSupplierBalance($t, $supplierId);
            AuditService::log($ctx, 'supplier_payment.created', 'supplier_payment', $id, null,
                ['supplier_id' => $supplierId, 'invoice_id' => $inv['id'] ?? null, 'amount' => Money::format($amount), 'method' => $in['method']]);
            return $id;
        });
        return $this->created($req, ['id' => $id, 'supplier_id' => $supplierId, 'amount' => $amount,
            'balance' => Money::toPesewas((string) $t->value('SELECT balance FROM suppliers WHERE shop_id = :shop_id AND id = :id', ['id' => $supplierId]))],
            'supplier_payment', $id, 'Payment recorded');
    }
}
