<?php
/**
 * Expenses per branch/warehouse, by category, with an optional receipt scan (private storage).
 * pending → approved | rejected; approved → void (step-up). The approver must not be the person who recorded it.
 * Approved expenses feed the P&L report. Back-dating into a locked month is refused (period lock).
 */

declare(strict_types=1);

final class ExpenseController extends Controller
{
    private function present(TenantRepository $t, array $e): array
    {
        return [
            'id' => (int) $e['id'], 'location_id' => (int) $e['location_id'], 'location' => PurchasingService::locationName($t, (int) $e['location_id']),
            'category_id' => (int) $e['category_id'],
            'category' => $t->value('SELECT name FROM expense_categories WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $e['category_id']]),
            'amount' => Money::toPesewas((string) $e['amount']), 'expense_date' => $e['expense_date'], 'payee' => $e['payee'],
            'payment_method' => $e['payment_method'], 'reference' => $e['reference'], 'description' => $e['description'],
            'has_receipt' => $e['receipt_path'] !== null, 'status' => $e['status'],
            'created_by' => PurchasingService::userName($t, (int) $e['created_by']), 'created_by_id' => (int) $e['created_by'],
            'approved_by' => PurchasingService::userName($t, $e['approved_by'] !== null ? (int) $e['approved_by'] : null),
            'approved_at' => Clock::iso($e['approved_at']), 'created_at' => Clock::iso($e['created_at']), 'row_version' => (int) $e['row_version'],
        ];
    }

    private function load(Request $req): array
    {
        $e = $this->tenant($req)->findOrFail('expenses', $req->paramInt('id'), 'Expense');
        $this->ctx($req)->requireLocation((int) $e['location_id']);
        return $e;
    }

    // ------------------------------------------------------------- categories

    public function categories(Request $req): Response
    {
        $t = $this->tenant($req);
        return $this->ok(array_map(static fn (array $c): array => ['id' => (int) $c['id'], 'name' => $c['name'], 'expense_count' => (int) $c['n'], 'row_version' => (int) $c['row_version']],
            $t->all('SELECT c.*, (SELECT COUNT(*) FROM expenses e WHERE e.shop_id = c.shop_id AND e.category_id = c.id) n
                     FROM expense_categories c WHERE c.shop_id = :shop_id AND c.deleted_at IS NULL ORDER BY c.name')));
    }

    public function storeCategory(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $in = $this->validate($req, ['name' => 'required|string|min:2|max:80']);
        if ($t->value('SELECT id FROM expense_categories WHERE shop_id = :shop_id AND name = :n AND deleted_at IS NULL', ['n' => $in['name']]) !== null) {
            throw ValidationException::field('name', 'This category already exists.');
        }
        $id = DB::transaction(function () use ($ctx, $t, $in): int {
            $id = $t->insert('expense_categories', ['name' => $in['name']]);
            AuditService::log($ctx, 'expense_category.created', 'expense_category', $id, null, $in);
            return $id;
        });
        return $this->created($req, ['id' => $id, 'name' => $in['name'], 'expense_count' => 0, 'row_version' => 1], 'expense_category', $id, 'Category added');
    }

    public function updateCategory(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $c = $t->findOrFail('expense_categories', $req->paramInt('id'), 'Category');
        $in = $this->validate($req, ['name' => 'required|string|min:2|max:80', 'row_version' => 'nullable|integer']);
        DB::transaction(function () use ($ctx, $t, $c, $in, $req): void {
            $t->updateVersioned('expense_categories', (int) $c['id'], ['name' => $in['name']], $in['row_version'] ?? $req->ifMatchVersion());
            AuditService::log($ctx, 'expense_category.updated', 'expense_category', (int) $c['id'], ['name' => $c['name']], ['name' => $in['name']]);
        });
        return $this->ok(['id' => (int) $c['id'], 'name' => $in['name']], 'Category renamed');
    }

    public function destroyCategory(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $c = $t->findOrFail('expense_categories', $req->paramInt('id'), 'Category');
        DB::transaction(function () use ($ctx, $t, $c): void {
            $t->exec('UPDATE expense_categories SET deleted_at = :n WHERE shop_id = :shop_id AND id = :id', ['n' => Clock::now(), 'id' => (int) $c['id']]);
            AuditService::log($ctx, 'expense_category.deleted', 'expense_category', (int) $c['id'], ['name' => $c['name']], null);
        });
        return $this->ok(null, 'Category removed (past expenses keep it)');
    }

    // ------------------------------------------------------------- expenses

    public function index(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $pg = Paginator::fromRequest($req, ['expense_date' => 'e.expense_date', 'amount' => 'e.amount', 'created_at' => 'e.id'], '-expense_date');
        [$frag, $params] = $ctx->locationFilter('e.location_id');
        $where = "FROM expenses e WHERE e.shop_id = :shop_id AND $frag";
        foreach (['location_id' => 'e.location_id', 'category_id' => 'e.category_id'] as $q => $col) {
            if ($v = $req->queryInt($q)) {
                $where .= " AND $col = :$q";
                $params[$q] = $v;
            }
        }
        if (($s = $req->query('status')) && in_array($s, ['pending', 'approved', 'rejected', 'void'], true)) {
            $where .= ' AND e.status = :st';
            $params['st'] = $s;
        }
        foreach (['from' => '>=', 'to' => '<='] as $q => $op) {
            $v = $req->query($q);
            if (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                $where .= " AND e.expense_date $op :$q";
                $params[$q] = $v;
            }
        }
        if (($like = $pg->like()) !== null) {
            $where .= ' AND (e.payee LIKE :q OR e.description LIKE :q2 OR e.reference LIKE :q3)';
            $params += ['q' => $like, 'q2' => $like, 'q3' => $like];
        }
        [$rows, $total] = $pg->run($t, 'e.*', $where, $params);
        $sums = $t->one("SELECT COALESCE(SUM(CASE WHEN e.status = 'approved' THEN e.amount END), 0) approved,
                                COALESCE(SUM(CASE WHEN e.status = 'pending' THEN e.amount END), 0) pending, SUM(e.status = 'pending') pending_count $where", $params);
        return $pg->response(array_map(fn (array $e): array => $this->present($t, $e), $rows), $total, ['totals' => [
            'approved' => Money::toPesewas((string) $sums['approved']), 'pending' => Money::toPesewas((string) $sums['pending']), 'pending_count' => (int) $sums['pending_count'],
        ]]);
    }

    public function show(Request $req): Response
    {
        return $this->ok($this->present($this->tenant($req), $this->load($req)));
    }

    public function store(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $in = $this->validate($req, [
            'location_id' => 'required|id', 'category_id' => 'required|id', 'amount' => 'required|money|positive', 'expense_date' => 'required|date',
            'payee' => 'nullable|string|max:150', 'payment_method' => 'nullable|string|in:cash,momo,bank,cheque,card', 'reference' => 'nullable|string|max:100',
            'description' => 'nullable|string|max:500', 'client_uuid' => 'required|uuid',
        ]);
        $ctx->requireLocation($in['location_id']);
        $t->findOrFail('locations', $in['location_id'], 'Location');
        $t->findOrFail('expense_categories', $in['category_id'], 'Category');
        if ($in['expense_date'] > Clock::today()) {
            throw ValidationException::field('expense_date', 'An expense cannot be dated in the future.');
        }
        $id = DB::transaction(function () use ($ctx, $t, $in): int {
            if (($existing = $t->value('SELECT id FROM expenses WHERE shop_id = :shop_id AND client_uuid = :u', ['u' => $in['client_uuid']])) !== null) {
                return (int) $existing;
            }
            $id = $t->insert('expenses', [
                'location_id' => $in['location_id'], 'category_id' => $in['category_id'], 'amount' => $in['amount'], 'expense_date' => $in['expense_date'],
                'payee' => $in['payee'], 'payment_method' => $in['payment_method'] ?? 'cash', 'reference' => $in['reference'], 'description' => $in['description'],
                'status' => 'pending', 'client_uuid' => $in['client_uuid'], 'created_by' => $ctx->userIdOrFail(),
            ]);
            AuditService::log($ctx, 'expense.created', 'expense', $id, null, ['amount' => $in['amount'], 'location_id' => $in['location_id'], 'category_id' => $in['category_id']]);
            NotificationService::toPermission($ctx->shopId, 'expense.approve', $in['location_id'], 'expense.pending', 'Expense of GHS ' . $in['amount'] . ' needs approval',
                $in['payee'] ?? $in['description'], 'expense', $id, '/expenses?id=' . $id, 'exp_pending:' . $id, [$ctx->userIdOrFail()]);
            return $id;
        });
        return $this->created($req, $this->present($t, $t->findOrFail('expenses', $id)), 'expense', $id, 'Expense recorded — waiting for approval');
    }

    public function uploadReceipt(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $e = $this->load($req);
        if ((int) $e['created_by'] !== $ctx->userId && !$ctx->can('expense.approve')) {
            throw new ForbiddenException('Only the person who recorded the expense can attach its receipt.');
        }
        $file = $req->file('file');
        if ($file === null) {
            throw ValidationException::field('file', 'Choose a photo or PDF of the receipt.');
        }
        $path = Uploader::privateFile($file, $ctx->shopId, 'expense_receipts');
        $t->exec('UPDATE expenses SET receipt_path = :p WHERE shop_id = :shop_id AND id = :id', ['p' => $path, 'id' => (int) $e['id']]);
        AuditService::log($ctx, 'expense.receipt_attached', 'expense', (int) $e['id']);
        return $this->ok($this->present($t, $t->findOrFail('expenses', (int) $e['id'])), 'Receipt attached');
    }

    public function receipt(Request $req): Response
    {
        $e = $this->load($req);
        $path = $e['receipt_path'] !== null ? Uploader::privatePath((string) $e['receipt_path']) : null;
        if ($path === null || !is_file($path)) {
            throw new NotFoundException('No receipt is attached to this expense.');
        }
        return Response::file($path, Uploader::mimeOf($path), 'expense-' . $e['id'] . '.' . pathinfo($path, PATHINFO_EXTENSION), true);
    }

    public function approve(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $e = $this->load($req);
        if ((int) $e['created_by'] === $ctx->userIdOrFail()) {
            throw new ForbiddenException('You recorded this expense, so someone else must approve it.', 'MAKER_CHECKER');
        }
        PeriodLockMiddleware::assertOpen($ctx->shopId, (string) $e['expense_date']);
        DB::transaction(function () use ($ctx, $t, $e): void {
            StateMachine::transition($t, 'expenses', (int) $e['id'], 'pending', 'approved', ['approved_by' => $ctx->userIdOrFail(), 'approved_at' => Clock::now()],
                'created_by <> :me', ['me' => $ctx->userIdOrFail()]);
            AuditService::log($ctx, 'expense.approved', 'expense', (int) $e['id'], ['status' => 'pending'], ['status' => 'approved']);
            NotificationService::toUsers($ctx->shopId, [(int) $e['created_by']], 'expense.approved', 'Expense approved', 'GHS ' . $e['amount'], 'expense', (int) $e['id'],
                '/expenses?id=' . $e['id'], 'exp_approved:' . $e['id']);
        });
        return $this->ok($this->present($t, $t->findOrFail('expenses', (int) $e['id'])), 'Expense approved');
    }

    public function reject(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $e = $this->load($req);
        $in = $this->validate($req, ['reason' => 'required|string|min:3|max:255']);
        if ((int) $e['created_by'] === $ctx->userIdOrFail()) {
            throw new ForbiddenException('You recorded this expense, so someone else must review it.', 'MAKER_CHECKER');
        }
        DB::transaction(function () use ($ctx, $t, $e, $in): void {
            StateMachine::transition($t, 'expenses', (int) $e['id'], 'pending', 'rejected', [
                'description' => mb_substr(trim(($e['description'] ? $e['description'] . ' · ' : '') . 'Rejected: ' . $in['reason']), 0, 500)]);
            AuditService::log($ctx, 'expense.rejected', 'expense', (int) $e['id'], ['status' => 'pending'], ['status' => 'rejected'], $in['reason']);
            NotificationService::toUsers($ctx->shopId, [(int) $e['created_by']], 'expense.rejected', 'Expense rejected', $in['reason'], 'expense', (int) $e['id'],
                '/expenses?id=' . $e['id'], 'exp_rejected:' . $e['id']);
        });
        return $this->ok($this->present($t, $t->findOrFail('expenses', (int) $e['id'])), 'Expense rejected');
    }

    public function void(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $e = $this->load($req);
        $in = $this->validate($req, ['reason' => 'required|string|min:3|max:255']);
        PeriodLockMiddleware::assertOpen($ctx->shopId, (string) $e['expense_date']);
        DB::transaction(function () use ($ctx, $t, $e, $in): void {
            StateMachine::transition($t, 'expenses', (int) $e['id'], (string) $e['status'], 'void');
            AuditService::log($ctx, 'expense.voided', 'expense', (int) $e['id'], ['status' => $e['status']], ['status' => 'void'], $in['reason']);
        });
        return $this->ok($this->present($t, $t->findOrFail('expenses', (int) $e['id'])), 'Expense voided');
    }
}
