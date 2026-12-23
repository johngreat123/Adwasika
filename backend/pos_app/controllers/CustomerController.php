<?php
/**
 * Customers (phone is the main key, 233XXXXXXXXX), with debt and loyalty balances.
 * Phones are masked unless the caller holds customer.view_phone (Act 843 data minimisation).
 */

declare(strict_types=1);

final class CustomerController extends Controller
{
    public static function present(array $c): array
    {
        return [
            'id' => (int) $c['id'], 'name' => $c['name'], 'phone' => $c['phone'], 'phone_display' => Phone::display($c['phone']),
            'email' => $c['email'], 'address' => $c['address'], 'notes' => $c['notes'],
            'credit_limit' => Money::toPesewas((string) $c['credit_limit']), 'debt_balance' => Money::toPesewas((string) $c['debt_balance']),
            'loyalty_points' => (int) $c['loyalty_points'], 'marketing_consent' => (bool) (int) $c['marketing_consent'],
            'consent_at' => Clock::iso($c['consent_at']), 'opted_out_at' => Clock::iso($c['opted_out_at']),
            'row_version' => (int) $c['row_version'], 'created_at' => Clock::iso($c['created_at']),
        ] + (isset($c['sales_count']) ? ['sales_count' => (int) $c['sales_count'], 'total_spent' => Money::toPesewas((string) $c['total_spent']),
            'last_visit' => Clock::iso($c['last_visit'])] : []);
    }

    private function out(Request $req, array $data): array
    {
        $data = Redactor::forContext($this->ctx($req), $data, true);
        return $data;
    }

    private function load(Request $req): array
    {
        return $this->tenant($req)->findOrFail('customers', $req->paramInt('id'), 'Customer');
    }

    public function index(Request $req): Response
    {
        $t = $this->tenant($req);
        $pg = Paginator::fromRequest($req, ['name' => 'c.name', 'created_at' => 'c.id', 'debt' => 'c.debt_balance', 'points' => 'c.loyalty_points'], 'name');
        $where = 'FROM customers c WHERE c.shop_id = :shop_id AND c.deleted_at IS NULL';
        $params = [];
        if (($like = $pg->like()) !== null) {
            $digits = preg_replace('/\D/', '', (string) $req->query('q', ''));
            $where .= ' AND (c.name LIKE :q OR c.email LIKE :q2' . ($digits !== '' ? ' OR c.phone LIKE :q3' : '') . ')';
            $params += ['q' => $like, 'q2' => $like];
            if ($digits !== '') {
                $params['q3'] = '%' . ltrim($digits, '0') . '%';
            }
        }
        if ($req->query('owing') === '1') {
            $where .= ' AND c.debt_balance > 0';
        }
        [$rows, $total] = $pg->run($t, "c.*, (SELECT COUNT(*) FROM sales s WHERE s.shop_id = c.shop_id AND s.customer_id = c.id AND s.sale_type = 'sale') sales_count,
            (SELECT COALESCE(SUM(s.total), 0) FROM sales s WHERE s.shop_id = c.shop_id AND s.customer_id = c.id) total_spent,
            (SELECT MAX(s.created_at) FROM sales s WHERE s.shop_id = c.shop_id AND s.customer_id = c.id) last_visit", $where, $params);
        $sum = $t->one('SELECT COUNT(*) n, COALESCE(SUM(debt_balance), 0) debt, COALESCE(SUM(debt_balance > 0), 0) owing FROM customers WHERE shop_id = :shop_id AND deleted_at IS NULL');
        return $pg->response($this->out($req, array_map([self::class, 'present'], $rows)), $total,
            ['summary' => ['customers' => (int) $sum['n'], 'total_debt' => Money::toPesewas((string) $sum['debt']), 'owing' => (int) $sum['owing']]]);
    }

    public function lookup(Request $req): Response
    {
        $t = $this->tenant($req);
        $phone = Phone::normalize((string) $req->query('phone', ''));
        if ($phone === null) {
            throw ValidationException::field('phone', 'Enter a valid phone number.');
        }
        $c = $t->one('SELECT * FROM customers WHERE shop_id = :shop_id AND phone = :p AND deleted_at IS NULL', ['p' => $phone]);
        if ($c === null) {
            throw new NotFoundException('No customer with that phone number.', 'CUSTOMER_NOT_FOUND');
        }
        // The cashier typed the full number, so returning it unmasked reveals nothing new.
        return $this->ok(self::present($c));
    }

    public function show(Request $req): Response
    {
        $t = $this->tenant($req);
        $c = $this->load($req);
        $out = self::present($c);
        $stats = $t->one("SELECT COUNT(*) n, COALESCE(SUM(total), 0) spent, MAX(created_at) last FROM sales WHERE shop_id = :shop_id AND customer_id = :c AND sale_type = 'sale'", ['c' => (int) $c['id']]);
        $out['sales_count'] = (int) $stats['n'];
        $out['total_spent'] = Money::toPesewas((string) $stats['spent']);
        $out['last_visit'] = Clock::iso($stats['last']);
        $out['open_debts'] = array_map(static fn (array $d): array => DebtController::presentDebt($d),
            array_values(array_filter(DebtService::openDebts($t, (int) $c['id']), static fn (array $d): bool => $d['outstanding'] > 0)));
        return $this->ok($this->out($req, $out));
    }

    public function store(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $in = $this->validate($req, ['name' => 'required|string|min:2|max:150', 'phone' => 'required|phone', 'email' => 'nullable|email|max:190',
            'address' => 'nullable|string|max:255', 'credit_limit' => 'nullable|money', 'marketing_consent' => 'nullable|boolean', 'notes' => 'nullable|string|max:500',
            'opening_debt' => 'nullable|money', 'location_id' => 'nullable|id']);
        if (($in['credit_limit'] ?? null) !== null && Money::toPesewas($in['credit_limit']) > 0 && !$ctx->can('debt.write_off') && !$ctx->can('settings.manage')
            && !$ctx->can('pos.discount_override')) {
            throw new ForbiddenException('Only a manager can give a customer credit.', 'PERMISSION_DENIED');
        }
        $id = DB::transaction(function () use ($ctx, $t, $in): int {
            if ($t->value('SELECT id FROM customers WHERE shop_id = :shop_id AND phone = :p AND deleted_at IS NULL', ['p' => $in['phone']]) !== null) {
                throw ValidationException::field('phone', 'A customer with this phone number already exists.');
            }
            $deleted = $t->value('SELECT id FROM customers WHERE shop_id = :shop_id AND phone = :p AND deleted_at IS NOT NULL', ['p' => $in['phone']]);
            $data = ['name' => $in['name'], 'phone' => $in['phone'], 'email' => $in['email'], 'address' => $in['address'],
                'credit_limit' => $in['credit_limit'] ?? '0.00', 'marketing_consent' => !empty($in['marketing_consent']) ? 1 : 0,
                'consent_at' => !empty($in['marketing_consent']) ? Clock::now() : null, 'notes' => $in['notes']];
            if ($deleted !== null) {
                $t->exec('UPDATE customers SET name = :n, email = :e, address = :a, credit_limit = :cl, marketing_consent = :mc, consent_at = :ca, notes = :no,
                          deleted_at = NULL, row_version = row_version + 1 WHERE shop_id = :shop_id AND id = :id',
                    ['n' => $data['name'], 'e' => $data['email'], 'a' => $data['address'], 'cl' => $data['credit_limit'], 'mc' => $data['marketing_consent'],
                        'ca' => $data['consent_at'], 'no' => $data['notes'], 'id' => (int) $deleted]);
                $id = (int) $deleted;
            } else {
                $id = $t->insert('customers', $data + ['created_by' => $ctx->userIdOrFail()]);
            }
            if (($in['opening_debt'] ?? null) !== null && Money::toPesewas($in['opening_debt']) > 0) {
                $ctx->require('debt.write_off|settings.manage');
                $loc = $in['location_id'] ?? (int) $t->value("SELECT id FROM locations WHERE shop_id = :shop_id AND type = 'branch' AND is_active = 1 ORDER BY id LIMIT 1");
                DebtService::openingBalance($ctx, $id, Money::toPesewas($in['opening_debt']), (int) $loc, null, 'Opening balance');
            }
            AuditService::log($ctx, 'customer.created', 'customer', $id, null, ['name' => $in['name'], 'phone' => Phone::mask($in['phone'])]);
            return $id;
        });
        return $this->created($req, $this->out($req, self::present($t->findOrFail('customers', $id))), 'customer', $id, 'Customer saved');
    }

    public function update(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $c = $this->load($req);
        $in = $this->validate($req, ['name' => 'nullable|string|min:2|max:150', 'phone' => 'nullable|phone', 'email' => 'nullable|email|max:190',
            'address' => 'nullable|string|max:255', 'credit_limit' => 'nullable|money', 'marketing_consent' => 'nullable|boolean',
            'notes' => 'nullable|string|max:500', 'row_version' => 'nullable|integer']);
        $data = [];
        foreach (['name', 'email', 'address', 'notes'] as $f) {
            if (array_key_exists($f, $req->json())) {
                $data[$f] = $in[$f];
            }
        }
        if ($in['phone'] !== null && $in['phone'] !== $c['phone']) {
            if ($t->value('SELECT id FROM customers WHERE shop_id = :shop_id AND phone = :p AND id <> :id', ['p' => $in['phone'], 'id' => (int) $c['id']]) !== null) {
                throw ValidationException::field('phone', 'Another customer has this phone number.');
            }
            $data['phone'] = $in['phone'];
        }
        if ($in['credit_limit'] !== null && $in['credit_limit'] !== $c['credit_limit']) {
            if (!$ctx->can('debt.write_off') && !$ctx->can('settings.manage') && !$ctx->can('pos.discount_override')) {
                throw new ForbiddenException('Only a manager can change a credit limit.', 'PERMISSION_DENIED');
            }
            $data['credit_limit'] = $in['credit_limit'];
        }
        if ($in['marketing_consent'] !== null && (bool) (int) $c['marketing_consent'] !== $in['marketing_consent']) {
            $data['marketing_consent'] = $in['marketing_consent'] ? 1 : 0;
            if ($in['marketing_consent']) {
                $data['consent_at'] = Clock::now();
                $data['opted_out_at'] = null;
            } else {
                $data['opted_out_at'] = Clock::now();
            }
        }
        if ($data) {
            DB::transaction(function () use ($ctx, $t, $c, $data, $in, $req): void {
                $t->updateVersioned('customers', (int) $c['id'], $data, $in['row_version'] ?? $req->ifMatchVersion());
                AuditService::log($ctx, 'customer.updated', 'customer', (int) $c['id'], AuditService::diff($c, $data)[0] ?? null, AuditService::diff($c, $data)[1] ?? null);
            });
        }
        return $this->ok($this->out($req, self::present($t->findOrFail('customers', (int) $c['id']))), 'Customer updated');
    }

    public function destroy(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $c = $this->load($req);
        if (Money::toPesewas((string) $c['debt_balance']) > 0) {
            throw new ConflictException('This customer still owes money. Collect or write off the debt first.', 'CUSTOMER_HAS_DEBT');
        }
        $t->exec('UPDATE customers SET deleted_at = :now, row_version = row_version + 1 WHERE shop_id = :shop_id AND id = :id', ['now' => Clock::now(), 'id' => (int) $c['id']]);
        AuditService::log($ctx, 'customer.deleted', 'customer', (int) $c['id'], ['name' => $c['name']], null);
        return $this->ok(['id' => (int) $c['id']], 'Customer removed');
    }

    public function sales(Request $req): Response
    {
        $t = $this->tenant($req);
        $c = $this->load($req);
        $pg = Paginator::fromRequest($req, ['created_at' => 's.id'], '-created_at');
        [$frag, $params] = $this->ctx($req)->locationFilter('s.location_id');
        [$rows, $total] = $pg->run($t, 's.*', "FROM sales s WHERE s.shop_id = :shop_id AND s.customer_id = :c AND $frag", $params + ['c' => (int) $c['id']]);
        return $pg->response($this->redact($req, array_map(static fn (array $s): array => SaleService::present($t, $s, false), $rows)), $total);
    }
}
