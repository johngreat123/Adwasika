<?php
/**
 * POS checkout, sale history, receipts, voids and refunds (spec Section 8).
 */

declare(strict_types=1);

final class SaleController extends Controller
{
    public const CHECKOUT_RULES = [
        'location_id'           => 'required|id',
        'client_uuid'           => 'required|uuid',
        'client_ref'            => 'nullable|string|max:40',
        'customer_id'           => 'nullable|id',
        'items'                 => 'required|list|min:1|max:300',
        'cart_discount'         => 'nullable|array',
        'payments'              => 'required|list|min:1|max:10',
        'loyalty_redeem_points' => 'nullable|integer|min:0',
        'credit_due_days'       => 'nullable|integer|min:1|max:365',
        'notes'                 => 'nullable|string|max:500',
    ];

    public static function validateCheckout(array $body): array
    {
        $in = Validator::make($body, self::CHECKOUT_RULES);
        $in['items'] = Validator::each($in['items'], [
            'product_id' => 'required|id', 'qty' => 'required|qty|positive', 'unit_price' => 'nullable|money', 'discount' => 'nullable|array',
        ], 'items');
        $in['payments'] = Validator::each($in['payments'], [
            'method' => 'required|string|in:' . implode(',', SaleService::METHODS), 'amount' => 'required|money',
            'momo_network' => 'nullable|string|in:mtn,telecel,at', 'payer_phone' => 'nullable|phone',
            'reference' => 'nullable|string|max:100', 'client_payment_uuid' => 'nullable|uuid',
        ], 'payments');
        return $in;
    }

    private function load(Request $req): array
    {
        $s = $this->tenant($req)->findOrFail('sales', $req->paramInt('id'), 'Sale');
        $this->ctx($req)->requireLocation((int) $s['location_id']);
        $ctx = $this->ctx($req);
        // Cashiers without report.sales only see their own sales.
        if (!$ctx->can('report.sales') && (int) $s['cashier_user_id'] !== $ctx->userId && !$ctx->can('pos.refund') && !$ctx->can('pos.void')) {
            throw new ForbiddenException('You can only see your own sales.');
        }
        return $s;
    }

    public function checkout(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $in = self::validateCheckout($req->json());
        $id = DB::transaction(fn (): int => SaleService::checkout($ctx, $in, $req->attributes['override_token'] ?? null));
        $t = $this->tenant($req);
        $sale = SaleService::receipt($t, $t->findOrFail('sales', $id));
        return $this->created($req, $sale, 'sale', $id, 'Sale ' . $sale['sale']['sale_no'] . ' completed');
    }

    public function index(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $pg = Paginator::fromRequest($req, ['created_at' => 's.id', 'total' => 's.total'], '-created_at');
        [$frag, $params] = $ctx->locationFilter('s.location_id');
        $where = "FROM sales s WHERE s.shop_id = :shop_id AND $frag";
        if ($lid = $req->queryInt('location_id')) {
            $where .= ' AND s.location_id = :lid';
            $params['lid'] = $lid;
        }
        if (!$ctx->can('report.sales')) {
            $where .= ' AND s.cashier_user_id = :me';
            $params['me'] = $ctx->userIdOrFail();
        } elseif ($uid = $req->queryInt('cashier_id')) {
            $where .= ' AND s.cashier_user_id = :cu';
            $params['cu'] = $uid;
        }
        if (($type = $req->query('type')) && in_array($type, ['sale', 'refund', 'void'], true)) {
            $where .= ' AND s.sale_type = :ty';
            $params['ty'] = $type;
        }
        if ($from = $req->query('from')) {
            $where .= ' AND s.business_date >= :f';
            $params['f'] = Validator::make(['d' => $from], ['d' => 'date'])['d'];
        }
        if ($to = $req->query('to')) {
            $where .= ' AND s.business_date <= :to';
            $params['to'] = Validator::make(['d' => $to], ['d' => 'date'])['d'];
        }
        if ($cid = $req->queryInt('customer_id')) {
            $where .= ' AND s.customer_id = :cid';
            $params['cid'] = $cid;
        }
        if ($sid = $req->queryInt('shift_id')) {
            $where .= ' AND s.shift_id = :sid';
            $params['sid'] = $sid;
        }
        if (($m = $req->query('method')) && in_array($m, SaleService::METHODS, true)) {
            $where .= ' AND EXISTS (SELECT 1 FROM sale_payments sp WHERE sp.shop_id = s.shop_id AND sp.sale_id = s.id AND sp.method = :m)';
            $params['m'] = $m;
        }
        if (($like = $pg->like()) !== null) {
            $where .= ' AND (s.sale_no LIKE :q OR s.client_ref LIKE :q2 OR EXISTS (SELECT 1 FROM customers c WHERE c.shop_id = s.shop_id AND c.id = s.customer_id AND (c.name LIKE :q3 OR c.phone LIKE :q4)))';
            $params += ['q' => $like, 'q2' => $like, 'q3' => $like, 'q4' => $like];
        }
        [$rows, $total] = $pg->run($t, 's.*', $where, $params);
        $sums = $t->one("SELECT COALESCE(SUM(s.total), 0) net_takings, COALESCE(SUM(CASE WHEN s.sale_type = 'sale' THEN 1 ELSE 0 END), 0) n,
                                COALESCE(SUM(s.profit_total), 0) profit " . $where, $params);
        $meta = ['totals' => ['takings' => Money::toPesewas((string) $sums['net_takings']), 'sales' => (int) $sums['n']]];
        if ($ctx->can('cost.view')) {
            $meta['totals']['profit'] = Money::toPesewas((string) $sums['profit']);
        }
        return $pg->response($this->redact($req, array_map(static fn (array $s): array => SaleService::present($t, $s, false), $rows)), $total, $meta);
    }

    public function lookup(Request $req): Response
    {
        $t = $this->tenant($req);
        $no = trim((string) $req->query('sale_no', ''));
        if ($no === '') {
            throw ValidationException::field('sale_no', 'Enter a receipt number.');
        }
        $s = $t->one('SELECT * FROM sales WHERE shop_id = :shop_id AND (sale_no = :n OR client_ref = :n2) LIMIT 1', ['n' => strtoupper($no), 'n2' => $no]);
        if ($s === null) {
            throw new NotFoundException('No sale with that receipt number.');
        }
        $this->ctx($req)->requireLocation((int) $s['location_id']);
        return $this->ok($this->redact($req, SaleService::present($t, $s, true)));
    }

    public function show(Request $req): Response
    {
        return $this->ok($this->redact($req, SaleService::present($this->tenant($req), $this->load($req), true)));
    }

    public function receipt(Request $req): Response
    {
        return $this->ok(SaleService::receipt($this->tenant($req), $this->load($req)));
    }

    public function void(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $s = $this->load($req);
        $in = $this->validate($req, ['reason' => 'required|string|min:3|max:255', 'client_uuid' => 'required|uuid']);
        $id = DB::transaction(fn (): int => SaleService::reverse($ctx, (int) $s['id'], 'void', null, $in['reason'], true, 'cash',
            $req->attributes['override_token'] ?? null, $in['client_uuid']));
        $t = $this->tenant($req);
        return $this->created($req, SaleService::receipt($t, $t->findOrFail('sales', $id)), 'sale', $id, 'Sale voided');
    }

    public function refund(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $s = $this->load($req);
        $in = $this->validate($req, [
            'reason' => 'required|string|min:3|max:255', 'client_uuid' => 'required|uuid', 'lines' => 'nullable|list|max:300',
            'restock' => 'nullable|boolean', 'refund_method' => 'nullable|string|in:cash,momo,bank',
        ]);
        $lines = $in['lines'] !== null ? Validator::each($in['lines'], ['sale_item_id' => 'required|id', 'qty' => 'required|qty|positive'], 'lines') : null;
        $id = DB::transaction(fn (): int => SaleService::reverse($ctx, (int) $s['id'], 'refund', $lines, $in['reason'], $in['restock'] ?? true,
            $in['refund_method'] ?? 'cash', $req->attributes['override_token'] ?? null, $in['client_uuid']));
        $t = $this->tenant($req);
        return $this->created($req, SaleService::receipt($t, $t->findOrFail('sales', $id)), 'sale', $id, 'Refund recorded');
    }

    public function smsReceipt(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $s = $this->load($req);
        $in = $this->validate($req, ['phone' => 'required|phone']);
        $t = $this->tenant($req);
        $shop = (string) DB::value('SELECT name FROM shops WHERE id = :id', ['id' => $ctx->shopId()]);
        $base = rtrim((string) Config::get('app.url', ''), '/');
        $msg = $shop . ': receipt ' . $s['sale_no'] . ' total GHS ' . Money::format(Money::toPesewas((string) $s['total'])) . '. View: ' . $base . '/r/' . $s['public_token'];
        $id = SmsService::queue($ctx->shopId(), $in['phone'], $msg, 'receipt', 'sale', (int) $s['id']);
        AuditService::log($ctx, 'sale.sms_receipt', 'sale', (int) $s['id'], null, ['sms_id' => $id]);
        return $this->ok(['sms_id' => $id, 'to' => $in['phone']], 'Receipt SMS queued');
    }
}
