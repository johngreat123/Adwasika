<?php
/**
 * Reports (spec "Reports"): every report returns the same shape so the UI, CSV and PDF exports share one renderer:
 *   ['columns' => [['key','label','type','align']], 'rows' => [...], 'totals' => [...]|null, 'notes' => ?string]
 * Types: text, int, qty (string "1.000"), money (integer pesewas), pct (string), date, datetime.
 *
 * Rules:
 *  - Refunds and voids are stored with positive amounts and a sale_type; they are SUBTRACTED here.
 *  - Profit uses the cost snapshot stored on each sale line at the time of sale — never today's buy price.
 *  - Every query is tenant-scoped and limited to the caller's locations. Date ranges are capped at 366 days and
 *    rows at ROW_CAP so a shared host is never overloaded.
 */

declare(strict_types=1);

final class ReportService
{
    public const ROW_CAP = 20000;

    /** key => [name, group, permission(s), description, filters] */
    public const CATALOGUE = [
        'sales_summary'     => ['Sales summary', 'Sales', 'report.sales', 'Day-by-day receipts, refunds, discounts, tax and takings', ['date', 'location', 'cashier']],
        'sales_by_branch'   => ['Sales by branch', 'Sales', 'report.sales', 'Takings and receipts per branch/warehouse', ['date']],
        'sales_by_cashier'  => ['Sales by cashier', 'Sales', 'report.sales', 'Receipts, takings, refunds, voids and discounts per cashier', ['date', 'location']],
        'sales_by_product'  => ['Sales by product', 'Sales', 'report.sales', 'Quantity and takings per product', ['date', 'location', 'category']],
        'sales_by_category' => ['Sales by category', 'Sales', 'report.sales', 'Quantity and takings per category', ['date', 'location']],
        'sales_by_payment'  => ['Sales by payment method', 'Sales', 'report.sales', 'Cash, MoMo, bank and credit totals', ['date', 'location']],
        'hourly_heatmap'    => ['Hourly heatmap', 'Sales', 'report.sales', 'Takings by weekday and hour — plan staff for the busy hours', ['date', 'location']],
        'profit'            => ['Profit by product', 'Profit', 'report.profit', 'Revenue (excl. tax) − cost snapshot at sale time', ['date', 'location', 'category']],
        'pnl'               => ['Profit & loss per branch', 'Profit', 'report.financial', 'Revenue − cost of goods − approved expenses', ['date']],
        'stock_on_hand'     => ['Stock on hand', 'Stock', 'report.stock', 'Quantity per product and location with reorder levels', ['location', 'category']],
        'stock_valuation'   => ['Stock valuation', 'Stock', 'report.stock', 'Stock value at cost and at retail', ['location', 'category']],
        'low_stock'         => ['Low stock / reorder', 'Stock', 'report.stock', 'Products at or below their reorder level', ['location', 'category']],
        'dead_stock'        => ['Dead stock', 'Stock', 'report.stock', 'Products in stock with no sales in N days', ['location', 'days']],
        'stock_movements'   => ['Stock movement history', 'Stock', 'report.stock', 'Every movement of a product (sales, transfers, receipts, adjustments)', ['date', 'location', 'product']],
        'transfers'         => ['Transfers', 'Stock', 'report.stock', 'Transfers with requested, dispatched and received quantities', ['date', 'location']],
        'audit_variance'    => ['Stock count variance', 'Stock', 'report.stock', 'Posted stocktakes with quantity and value variances', ['date', 'location']],
        'expenses'          => ['Expenses', 'Finance', 'report.financial', 'Approved expenses by category and location', ['date', 'location']],
        'debts_ageing'      => ['Debts ageing', 'Finance', 'report.financial', 'Customer credit by age: current, 1–30, 31–60, 61–90, 90+ days', []],
        'tax'               => ['Tax report (GRA)', 'Finance', 'report.tax', 'VAT, NHIL and GETFund by component for filing', ['date', 'location']],
        'shift_z'           => ['Shift Z-reports', 'Finance', 'report.financial', 'Closed shifts: expected vs counted cash, over/short', ['date', 'location']],
    ];

    private const SIGN = "(CASE WHEN s.sale_type = 'sale' THEN 1 ELSE -1 END)";

    public static function catalogue(AuthContext $ctx): array
    {
        $out = [];
        foreach (self::CATALOGUE as $key => [$name, $group, $perm, $desc, $filters]) {
            if ($ctx->can($perm)) {
                $out[] = ['key' => $key, 'name' => $name, 'group' => $group, 'description' => $desc, 'filters' => $filters];
            }
        }
        return $out;
    }

    /** Normalise filters from the query string. */
    public static function filters(array $q): array
    {
        $date = static fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
        $to = $date($q['to'] ?? null) ?? Clock::today();
        $from = $date($q['from'] ?? null) ?? date('Y-m-d', strtotime($to . ' -29 days'));
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        if ((strtotime($to) - strtotime($from)) / 86400 > 366) {
            throw ValidationException::field('from', 'Choose a range of at most one year.');
        }
        $int = static fn ($v) => is_numeric($v) && (int) $v > 0 ? (int) $v : null;
        return ['from' => $from, 'to' => $to, 'location_id' => $int($q['location_id'] ?? null), 'user_id' => $int($q['user_id'] ?? null),
            'category_id' => $int($q['category_id'] ?? null), 'product_id' => $int($q['product_id'] ?? null), 'days' => $int($q['days'] ?? null)];
    }

    public static function run(AuthContext $ctx, string $key, array $f): array
    {
        if (!isset(self::CATALOGUE[$key])) {
            throw new NotFoundException('Unknown report');
        }
        $ctx->require(self::CATALOGUE[$key][2]);
        if ($f['location_id'] !== null) {
            $ctx->requireLocation($f['location_id']);
        }
        $t = $ctx->tenant();
        $r = self::$key($ctx, $t, $f);
        $r['key'] = $key;
        $r['name'] = self::CATALOGUE[$key][0];
        $r['filters'] = $f;
        $r['generated_at'] = Clock::iso(Clock::now());
        $r['truncated'] = count($r['rows']) >= self::ROW_CAP;
        if (!$ctx->can('cost.view')) {
            // Cost and profit are hidden from roles without cost.view (Section 3).
            $hide = array_values(array_filter(array_column($r['columns'], 'key'), static fn ($k) => preg_match('/(^|_)(cost|profit|margin)/', (string) $k) === 1));
            if ($hide && !in_array($key, ['profit', 'pnl'], true)) {
                $r['columns'] = array_values(array_filter($r['columns'], static fn ($c) => !in_array($c['key'], $hide, true)));
                $r['rows'] = array_map(static fn ($row) => array_diff_key($row, array_flip($hide)), $r['rows']);
                if ($r['totals']) {
                    $r['totals'] = array_diff_key($r['totals'], array_flip($hide));
                }
            }
        }
        return $r;
    }

    // ------------------------------------------------------------------ helpers

    private static function col(string $key, string $label, string $type = 'text'): array
    {
        return ['key' => $key, 'label' => $label, 'type' => $type, 'align' => in_array($type, ['money', 'int', 'qty', 'pct'], true) ? 'right' : 'left'];
    }

    /** WHERE fragment for sales s (tenant + date + location scope + filters). */
    private static function salesWhere(AuthContext $ctx, array $f, bool $withDates = true): array
    {
        [$frag, $p] = $ctx->locationFilter('s.location_id');
        $w = "s.shop_id = :shop_id AND $frag";
        if ($withDates) {
            $w .= ' AND s.business_date BETWEEN :f AND :t';
            $p += ['f' => $f['from'], 't' => $f['to']];
        }
        if ($f['location_id'] !== null) {
            $w .= ' AND s.location_id = :lid';
            $p['lid'] = $f['location_id'];
        }
        if ($f['user_id'] !== null) {
            $w .= ' AND s.cashier_user_id = :uid';
            $p['uid'] = $f['user_id'];
        }
        return [$w, $p];
    }

    private static function locWhere(AuthContext $ctx, array $f, string $col): array
    {
        [$frag, $p] = $ctx->locationFilter($col, 'lf');
        $w = $frag;
        if ($f['location_id'] !== null) {
            $w .= " AND $col = :flid";
            $p['flid'] = $f['location_id'];
        }
        return [$w, $p];
    }

    private static function m(mixed $v): int
    {
        return Money::toPesewas((string) ($v ?? '0'));
    }

    private static function q(mixed $v): string
    {
        return Money::milliToQty(Money::qtyToMilli((string) ($v ?? '0')));
    }

    private static function pct(int $part, int $whole): string
    {
        return $whole !== 0 ? number_format($part * 100 / $whole, 1, '.', '') : '0.0';
    }

    private static function sumCols(array $rows, array $keys, array $base = []): array
    {
        $t = $base;
        foreach ($keys as $k) {
            $t[$k] = 0;
            foreach ($rows as $r) {
                $t[$k] += (int) ($r[$k] ?? 0);
            }
        }
        return $t;
    }

    private static function lim(): string
    {
        return ' LIMIT ' . self::ROW_CAP;
    }

    // ------------------------------------------------------------------ sales

    private static function sales_summary(AuthContext $ctx, TenantRepository $t, array $f): array
    {
        [$w, $p] = self::salesWhere($ctx, $f);
        $rows = array_map(static function (array $r): array {
            $n = (int) $r['receipts'];
            $net = self::m($r['takings']);
            return ['date' => $r['d'], 'receipts' => $n, 'gross_sales' => self::m($r['gross']), 'refunds' => self::m($r['refunds']), 'refund_count' => (int) $r['refund_count'],
                'discounts' => self::m($r['discounts']), 'tax' => self::m($r['tax']), 'takings' => $net, 'avg_basket' => $n > 0 ? intdiv(self::m($r['gross']), $n) : 0];
        }, $t->all("SELECT s.business_date d, SUM(s.sale_type = 'sale') receipts,
                    SUM(CASE WHEN s.sale_type = 'sale' THEN s.total ELSE 0 END) gross,
                    SUM(CASE WHEN s.sale_type <> 'sale' THEN ABS(s.total) ELSE 0 END) refunds, SUM(s.sale_type <> 'sale') refund_count,
                    SUM(" . self::SIGN . " * s.discount_total) discounts, SUM(" . self::SIGN . " * ABS(s.tax_total)) tax, SUM(" . self::SIGN . " * ABS(s.total)) takings
                    FROM sales s WHERE $w GROUP BY s.business_date ORDER BY s.business_date" . self::lim(), $p));
        $tot = self::sumCols($rows, ['receipts', 'gross_sales', 'refunds', 'refund_count', 'discounts', 'tax', 'takings'], ['date' => 'Total']);
        $tot['avg_basket'] = $tot['receipts'] > 0 ? intdiv($tot['gross_sales'], $tot['receipts']) : 0;
        return ['columns' => [self::col('date', 'Date', 'date'), self::col('receipts', 'Receipts', 'int'), self::col('gross_sales', 'Sales', 'money'),
            self::col('refunds', 'Refunds & voids', 'money'), self::col('refund_count', 'Reversals', 'int'), self::col('discounts', 'Discounts', 'money'),
            self::col('tax', 'Tax', 'money'), self::col('takings', 'Net takings', 'money'), self::col('avg_basket', 'Avg basket', 'money')], 'rows' => $rows, 'totals' => $tot];
    }

    private static function sales_by_branch(AuthContext $ctx, TenantRepository $t, array $f): array
    {
        [$w, $p] = self::salesWhere($ctx, $f);
        $rows = array_map(static fn (array $r): array => ['location' => $r['name'], 'type' => str_replace('_', ' ', (string) $r['type']), 'receipts' => (int) $r['receipts'],
            'takings' => self::m($r['takings']), 'tax' => self::m($r['tax']), 'avg_basket' => (int) $r['receipts'] > 0 ? intdiv(self::m($r['gross']), (int) $r['receipts']) : 0],
            $t->all("SELECT l.name, l.type, SUM(s.sale_type = 'sale') receipts, SUM(CASE WHEN s.sale_type = 'sale' THEN s.total ELSE 0 END) gross,
                     SUM(" . self::SIGN . " * ABS(s.total)) takings, SUM(" . self::SIGN . " * ABS(s.tax_total)) tax
                     FROM sales s JOIN locations l ON l.id = s.location_id WHERE $w GROUP BY l.id, l.name, l.type ORDER BY takings DESC", $p));
        $all = array_sum(array_column($rows, 'takings'));
        foreach ($rows as &$r) {
            $r['share'] = self::pct($r['takings'], $all);
        }
        unset($r);
        return ['columns' => [self::col('location', 'Location'), self::col('type', 'Type'), self::col('receipts', 'Receipts', 'int'), self::col('takings', 'Net takings', 'money'),
            self::col('tax', 'Tax', 'money'), self::col('avg_basket', 'Avg basket', 'money'), self::col('share', 'Share %', 'pct')],
            'rows' => $rows, 'totals' => self::sumCols($rows, ['receipts', 'takings', 'tax'], ['location' => 'Total', 'share' => '100.0'])];
    }

    private static function sales_by_cashier(AuthContext $ctx, TenantRepository $t, array $f): array
    {
        [$w, $p] = self::salesWhere($ctx, $f);
        $rows = array_map(static fn (array $r): array => ['cashier' => $r['name'] ?? 'Unknown', 'staff_no' => $r['staff_no'], 'receipts' => (int) $r['receipts'],
            'takings' => self::m($r['takings']), 'refunds' => (int) $r['refunds'], 'voids' => (int) $r['voids'], 'discounts' => self::m($r['discounts'])],
            $t->all("SELECT u.name, u.staff_no, SUM(s.sale_type = 'sale') receipts, SUM(" . self::SIGN . " * ABS(s.total)) takings,
                     SUM(s.sale_type = 'refund') refunds, SUM(s.sale_type = 'void') voids, SUM(CASE WHEN s.sale_type = 'sale' THEN s.discount_total ELSE 0 END) discounts
                     FROM sales s LEFT JOIN users u ON u.id = s.cashier_user_id WHERE $w GROUP BY s.cashier_user_id, u.name, u.staff_no ORDER BY takings DESC", $p));
        return ['columns' => [self::col('cashier', 'Cashier'), self::col('staff_no', 'Staff no.'), self::col('receipts', 'Receipts', 'int'), self::col('takings', 'Net takings', 'money'),
            self::col('refunds', 'Refunds', 'int'), self::col('voids', 'Voids', 'int'), self::col('discounts', 'Discounts', 'money')],
            'rows' => $rows, 'totals' => self::sumCols($rows, ['receipts', 'takings', 'refunds', 'voids', 'discounts'], ['cashier' => 'Total'])];
    }

    private static function productRows(AuthContext $ctx, TenantRepository $t, array $f, string $groupBy): array
    {
        [$w, $p] = self::salesWhere($ctx, $f);
        if ($f['category_id'] !== null) {
            $w .= ' AND pr.category_id = :cat';
            $p['cat'] = $f['category_id'];
        }
        $sel = $groupBy === 'product' ? 'i.product_id, MAX(i.name) name, MAX(i.sku) sku, MAX(c.name) category' : 'pr.category_id, COALESCE(MAX(c.name), \'Uncategorised\') name';
        $grp = $groupBy === 'product' ? 'i.product_id' : 'pr.category_id';
        return $t->all("SELECT $sel, SUM(" . self::SIGN . " * ABS(i.qty)) qty, SUM(" . self::SIGN . " * ABS(i.line_total)) takings,
                        SUM(" . self::SIGN . " * ABS(i.net_amount)) revenue, SUM(" . self::SIGN . " * ABS(i.cost_total)) cost
                        FROM sale_items i JOIN sales s ON s.id = i.sale_id JOIN products pr ON pr.id = i.product_id LEFT JOIN categories c ON c.id = pr.category_id
                        WHERE i.shop_id = :shop_id AND $w GROUP BY $grp ORDER BY takings DESC" . self::lim(), $p);
    }

    private static function sales_by_product(AuthContext $ctx, TenantRepository $t, array $f): array
    {
        $rows = array_map(static fn (array $r): array => ['product' => $r['name'], 'sku' => $r['sku'], 'category' => $r['category'] ?? '—',
            'qty' => self::q($r['qty']), 'takings' => self::m($r['takings'])], self::productRows($ctx, $t, $f, 'product'));
        return ['columns' => [self::col('product', 'Product'), self::col('sku', 'SKU'), self::col('category', 'Category'), self::col('qty', 'Qty sold', 'qty'),
            self::col('takings', 'Takings', 'money')], 'rows' => $rows, 'totals' => self::sumCols($rows, ['takings'], ['product' => 'Total'])];
    }

    private static function sales_by_category(AuthContext $ctx, TenantRepository $t, array $f): array
    {
        $rows = array_map(static fn (array $r): array => ['category' => $r['name'], 'qty' => self::q($r['qty']), 'takings' => self::m($r['takings'])],
            self::productRows($ctx, $t, $f, 'category'));
        $all = array_sum(array_column($rows, 'takings'));
        foreach ($rows as &$r) {
            $r['share'] = self::pct($r['takings'], $all);
        }
        unset($r);
        return ['columns' => [self::col('category', 'Category'), self::col('qty', 'Qty sold', 'qty'), self::col('takings', 'Takings', 'money'), self::col('share', 'Share %', 'pct')],
            'rows' => $rows, 'totals' => self::sumCols($rows, ['takings'], ['category' => 'Total', 'share' => '100.0'])];
    }

    private static function sales_by_payment(AuthContext $ctx, TenantRepository $t, array $f): array
    {
        [$w, $p] = self::salesWhere($ctx, $f);
        $labels = ['cash' => 'Cash', 'momo' => 'Mobile Money', 'card' => 'Card', 'bank' => 'Bank transfer', 'credit' => 'Credit (warehouse)', 'loyalty' => 'Loyalty points'];
        $rows = array_map(static fn (array $r): array => ['method' => $labels[$r['method']] ?? ucfirst((string) $r['method']), 'payments' => (int) $r['n'], 'amount' => self::m($r['amt'])],
            $t->all("SELECT sp.method, COUNT(*) n, SUM(" . self::SIGN . " * ABS(sp.amount)) amt FROM sale_payments sp JOIN sales s ON s.id = sp.sale_id
                     WHERE sp.shop_id = :shop_id AND $w GROUP BY sp.method ORDER BY amt DESC", $p));
        $all = array_sum(array_column($rows, 'amount'));
        foreach ($rows as &$r) {
            $r['share'] = self::pct($r['amount'], $all);
        }
        unset($r);
        return ['columns' => [self::col('method', 'Method'), self::col('payments', 'Payments', 'int'), self::col('amount', 'Amount', 'money'), self::col('share', 'Share %', 'pct')],
            'rows' => $rows, 'totals' => self::sumCols($rows, ['payments', 'amount'], ['method' => 'Total', 'share' => '100.0'])];
    }

    private static function hourly_heatmap(AuthContext $ctx, TenantRepository $t, array $f): array
    {
        [$w, $p] = self::salesWhere($ctx, $f);
        $grid = [];
        foreach ($t->all('SELECT WEEKDAY(s.created_at) wd, HOUR(s.created_at) h, SUM(' . self::SIGN . " * ABS(s.total)) amt FROM sales s WHERE $w GROUP BY wd, h", $p) as $r) {
            $grid[(int) $r['wd']][(int) $r['h']] = self::m($r['amt']);
        }
        $hours = range(6, 22);
        $cols = [self::col('day', 'Day')];
        foreach ($hours as $h) {
            $cols[] = self::col('h' . $h, sprintf('%02d', $h), 'money');
        }
        $cols[] = self::col('total', 'Total', 'money');
        $rows = [];
        foreach (['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'] as $i => $day) {
            $row = ['day' => $day];
            $sum = 0;
            foreach ($hours as $h) {
                $row['h' . $h] = $grid[$i][$h] ?? 0;
                $sum += $row['h' . $h];
            }
            foreach (array_keys($grid[$i] ?? []) as $h) {
                if (!in_array($h, $hours, true)) {
                    $sum += $grid[$i][$h];
                }
            }
            $row['total'] = $sum;
            $rows[] = $row;
        }
        return ['columns' => $cols, 'rows' => $rows, 'totals' => self::sumCols($rows, array_merge(array_map(static fn ($h) => 'h' . $h, $hours), ['total']), ['day' => 'Total']),
            'notes' => 'Hours in Ghana time. Darker cells in the app mark the busiest hours.'];
    }

    // ------------------------------------------------------------------ profit

    private static function profit(AuthContext $ctx, TenantRepository $t, array $f): array
    {
        $rows = array_map(static function (array $r): array {
            $rev = self::m($r['revenue']);
            $cost = self::m($r['cost']);
            return ['product' => $r['name'], 'sku' => $r['sku'], 'category' => $r['category'] ?? '—', 'qty' => self::q($r['qty']), 'revenue' => $rev,
                'cost' => $cost, 'profit' => $rev - $cost, 'margin' => self::pct($rev - $cost, $rev)];
        }, self::productRows($ctx, $t, $f, 'product'));
        usort($rows, static fn ($a, $b) => $b['profit'] <=> $a['profit']);
        $tot = self::sumCols($rows, ['revenue', 'cost', 'profit'], ['product' => 'Total']);
        $tot['margin'] = self::pct($tot['profit'], $tot['revenue']);
        return ['columns' => [self::col('product', 'Product'), self::col('sku', 'SKU'), self::col('category', 'Category'), self::col('qty', 'Qty', 'qty'),
            self::col('revenue', 'Revenue (excl. tax)', 'money'), self::col('cost', 'Cost at sale', 'money'), self::col('profit', 'Profit', 'money'), self::col('margin', 'Margin %', 'pct')],
            'rows' => $rows, 'totals' => $tot, 'notes' => 'Revenue is after discounts and excludes tax. Cost is the snapshot saved on each sale line, so price changes never rewrite past profit.'];
    }

    private static function pnl(AuthContext $ctx, TenantRepository $t, array $f): array
    {
        [$w, $p] = self::salesWhere($ctx, $f);
        $data = [];
        foreach ($t->all('SELECT s.location_id, SUM(' . self::SIGN . ' * ABS(s.net_total)) rev, SUM(' . self::SIGN . ' * ABS(s.cost_total)) cost, SUM(s.discount_total * ' . self::SIGN . ") disc
                          FROM sales s WHERE $w GROUP BY s.location_id", $p) as $r) {
            $data[(int) $r['location_id']] = ['rev' => self::m($r['rev']), 'cost' => self::m($r['cost']), 'disc' => self::m($r['disc']), 'exp' => 0];
        }
        [$lw, $lp] = self::locWhere($ctx, $f, 'e.location_id');
        foreach ($t->all("SELECT e.location_id, SUM(e.amount) amt FROM expenses e WHERE e.shop_id = :shop_id AND e.status = 'approved' AND e.expense_date BETWEEN :f AND :t AND $lw GROUP BY e.location_id",
            $lp + ['f' => $f['from'], 't' => $f['to']]) as $r) {
            $data[(int) $r['location_id']] ??= ['rev' => 0, 'cost' => 0, 'disc' => 0, 'exp' => 0];
            $data[(int) $r['location_id']]['exp'] = self::m($r['amt']);
        }
        $names = [];
        foreach ($t->all('SELECT id, name FROM locations WHERE shop_id = :shop_id') as $l) {
            $names[(int) $l['id']] = $l['name'];
        }
        $rows = [];
        foreach ($data as $lid => $d) {
            $gp = $d['rev'] - $d['cost'];
            $rows[] = ['location' => $names[$lid] ?? ('#' . $lid), 'revenue' => $d['rev'], 'discounts' => $d['disc'], 'cost' => $d['cost'], 'gross_profit' => $gp,
                'expenses' => $d['exp'], 'net_profit' => $gp - $d['exp'], 'margin' => self::pct($gp - $d['exp'], $d['rev'])];
        }
        usort($rows, static fn ($a, $b) => $b['net_profit'] <=> $a['net_profit']);
        $tot = self::sumCols($rows, ['revenue', 'discounts', 'cost', 'gross_profit', 'expenses', 'net_profit'], ['location' => 'Total']);
        $tot['margin'] = self::pct($tot['net_profit'], $tot['revenue']);
        return ['columns' => [self::col('location', 'Branch / warehouse'), self::col('revenue', 'Revenue (excl. tax)', 'money'), self::col('discounts', 'Discounts given', 'money'),
            self::col('cost', 'Cost of goods', 'money'), self::col('gross_profit', 'Gross profit', 'money'), self::col('expenses', 'Expenses', 'money'),
            self::col('net_profit', 'Net profit', 'money'), self::col('margin', 'Net margin %', 'pct')], 'rows' => $rows, 'totals' => $tot,
            'notes' => 'Revenue is already net of discounts. Only approved expenses are included.'];
    }

    // ------------------------------------------------------------------ stock

    private static function stockRows(AuthContext $ctx, TenantRepository $t, array $f, string $extra = ''): array
    {
        [$lw, $lp] = self::locWhere($ctx, $f, 'ps.location_id');
        $w = "ps.shop_id = :shop_id AND $lw AND p.deleted_at IS NULL";
        if ($f['category_id'] !== null) {
            $w .= ' AND p.category_id = :cat';
            $lp['cat'] = $f['category_id'];
        }
        return $t->all("SELECT p.id, p.name, p.sku, p.unit, p.buy_price, p.sell_price, c.name category, l.name location, l.type ltype, ps.qty, ps.reorder_level, ps.location_id
                        FROM product_stock ps JOIN products p ON p.id = ps.product_id JOIN locations l ON l.id = ps.location_id LEFT JOIN categories c ON c.id = p.category_id
                        WHERE $w $extra ORDER BY l.name, p.name" . self::lim(), $lp);
    }

    private static function stock_on_hand(AuthContext $ctx, TenantRepository $t, array $f): array
    {
        $rows = array_map(static function (array $r): array {
            $q = Money::qtyToMilli((string) $r['qty']);
            $re = Money::qtyToMilli((string) $r['reorder_level']);
            return ['location' => $r['location'], 'product' => $r['name'], 'sku' => $r['sku'], 'category' => $r['category'] ?? '—', 'qty' => self::q($r['qty']),
                'reorder_level' => self::q($r['reorder_level']), 'status' => $q <= 0 ? 'Out of stock' : ($q <= $re ? 'Low' : 'OK')];
        }, self::stockRows($ctx, $t, $f));
        return ['columns' => [self::col('location', 'Location'), self::col('product', 'Product'), self::col('sku', 'SKU'), self::col('category', 'Category'),
            self::col('qty', 'On hand', 'qty'), self::col('reorder_level', 'Reorder at', 'qty'), self::col('status', 'Status')], 'rows' => $rows, 'totals' => null];
    }

    private static function stock_valuation(AuthContext $ctx, TenantRepository $t, array $f): array
    {
        $by = [];
        foreach (self::stockRows($ctx, $t, $f) as $r) {
            $q = Money::qtyToMilli((string) $r['qty']);
            if ($q <= 0) {
                continue;
            }
            $k = (int) $r['location_id'];
            $by[$k] ??= ['location' => $r['location'], 'products' => 0, 'units' => 0, 'cost_value' => 0, 'retail_value' => 0];
            $by[$k]['products']++;
            $by[$k]['units'] += $q;
            $by[$k]['cost_value'] += Money::lineAmount(Money::toPesewas((string) $r['buy_price']), $q);
            $by[$k]['retail_value'] += Money::lineAmount(Money::toPesewas((string) $r['sell_price']), $q);
        }
        $rows = array_map(static fn (array $r): array => ['units' => Money::milliToQty($r['units']), 'potential_profit' => $r['retail_value'] - $r['cost_value']] + $r, array_values($by));
        $tot = self::sumCols($rows, ['products', 'cost_value', 'retail_value', 'potential_profit'], ['location' => 'Total']);
        $tot['units'] = Money::milliToQty(array_sum(array_map(static fn ($r) => Money::qtyToMilli($r['units']), $rows)));
        return ['columns' => [self::col('location', 'Location'), self::col('products', 'Products', 'int'), self::col('units', 'Units', 'qty'), self::col('cost_value', 'Value at cost', 'money'),
            self::col('retail_value', 'Value at retail', 'money'), self::col('potential_profit', 'Potential profit', 'money')], 'rows' => $rows, 'totals' => $tot,
            'notes' => 'Valued at the current buy price (cost) and sell price (retail).'];
    }

    private static function low_stock(AuthContext $ctx, TenantRepository $t, array $f): array
    {
        $rows = array_map(static function (array $r): array {
            $q = Money::qtyToMilli((string) $r['qty']);
            $re = Money::qtyToMilli((string) $r['reorder_level']);
            return ['location' => $r['location'], 'product' => $r['name'], 'sku' => $r['sku'], 'qty' => self::q($r['qty']), 'reorder_level' => self::q($r['reorder_level']),
                'suggested_order' => Money::milliToQty(max(0, $re * 2 - $q)), 'cost_of_order' => Money::lineAmount(Money::toPesewas((string) $r['buy_price']), max(0, $re * 2 - $q))];
        }, self::stockRows($ctx, $t, $f, 'AND ps.reorder_level > 0 AND ps.qty <= ps.reorder_level'));
        return ['columns' => [self::col('location', 'Location'), self::col('product', 'Product'), self::col('sku', 'SKU'), self::col('qty', 'On hand', 'qty'),
            self::col('reorder_level', 'Reorder at', 'qty'), self::col('suggested_order', 'Suggested order', 'qty'), self::col('cost_of_order', 'Cost of order', 'money')],
            'rows' => $rows, 'totals' => self::sumCols($rows, ['cost_of_order'], ['location' => 'Total']), 'notes' => 'Suggested order brings stock up to twice the reorder level.'];
    }

    private static function dead_stock(AuthContext $ctx, TenantRepository $t, array $f): array
    {
        $days = $f['days'] ?? (int) Settings::get($ctx->shopId, 'dead_stock_days', 60);
        $since = date('Y-m-d', strtotime(Clock::today() . " -$days days"));
        $last = [];
        foreach ($t->all("SELECT i.product_id, s.location_id, MAX(s.business_date) d FROM sale_items i JOIN sales s ON s.id = i.sale_id
                          WHERE i.shop_id = :shop_id AND s.sale_type = 'sale' GROUP BY i.product_id, s.location_id") as $r) {
            $last[$r['product_id'] . ':' . $r['location_id']] = $r['d'];
        }
        $rows = [];
        foreach (self::stockRows($ctx, $t, $f, 'AND ps.qty > 0') as $r) {
            $d = $last[$r['id'] . ':' . $r['location_id']] ?? null;
            if ($d !== null && $d >= $since) {
                continue;
            }
            $rows[] = ['location' => $r['location'], 'product' => $r['name'], 'sku' => $r['sku'], 'qty' => self::q($r['qty']), 'last_sold' => $d ?? 'Never',
                'cost_value' => Money::lineAmount(Money::toPesewas((string) $r['buy_price']), Money::qtyToMilli((string) $r['qty']))];
        }
        usort($rows, static fn ($a, $b) => $b['cost_value'] <=> $a['cost_value']);
        return ['columns' => [self::col('location', 'Location'), self::col('product', 'Product'), self::col('sku', 'SKU'), self::col('qty', 'On hand', 'qty'),
            self::col('last_sold', 'Last sold'), self::col('cost_value', 'Tied-up cost', 'money')], 'rows' => $rows,
            'totals' => self::sumCols($rows, ['cost_value'], ['location' => 'Total']), 'notes' => "In stock but not sold at that location in the last $days days. Consider a transfer or promotion."];
    }

    private static function stock_movements(AuthContext $ctx, TenantRepository $t, array $f): array
    {
        [$lw, $lp] = self::locWhere($ctx, $f, 'm.location_id');
        $w = "m.shop_id = :shop_id AND $lw AND m.created_at BETWEEN :f AND :t";
        $lp += ['f' => $f['from'] . ' 00:00:00', 't' => $f['to'] . ' 23:59:59'];
        if ($f['product_id'] !== null) {
            $w .= ' AND m.product_id = :pid';
            $lp['pid'] = $f['product_id'];
        }
        $rows = array_map(static fn (array $r): array => ['date' => Clock::iso($r['created_at']), 'location' => $r['location'], 'product' => $r['product'], 'type' => str_replace('_', ' ', (string) $r['type']),
            'qty_change' => self::q($r['qty_change']), 'qty_after' => self::q($r['qty_after']), 'reference' => $r['reason'] ?? ($r['reference_type'] . ' #' . $r['reference_id']), 'user' => $r['user'] ?? '—'],
            $t->all("SELECT m.*, l.name location, p.name product, u.name user FROM stock_movements m JOIN locations l ON l.id = m.location_id JOIN products p ON p.id = m.product_id
                     LEFT JOIN users u ON u.id = m.user_id WHERE $w ORDER BY m.id DESC LIMIT 5000", $lp));
        return ['columns' => [self::col('date', 'When', 'datetime'), self::col('location', 'Location'), self::col('product', 'Product'), self::col('type', 'Type'),
            self::col('qty_change', 'Change', 'qty'), self::col('qty_after', 'Balance', 'qty'), self::col('reference', 'Reference'), self::col('user', 'By')], 'rows' => $rows, 'totals' => null,
            'notes' => $f['product_id'] === null ? 'Pick a product to see its full history. Showing the latest 5,000 movements.' : null];
    }

    private static function transfers(AuthContext $ctx, TenantRepository $t, array $f): array
    {
        [$a, $ap] = $ctx->locationFilter('st.from_location_id', 'ta');
        [$b, $bp] = $ctx->locationFilter('st.to_location_id', 'tb');
        $w = "st.shop_id = :shop_id AND ($a OR $b) AND DATE(st.created_at) BETWEEN :f AND :t";
        $p = $ap + $bp + ['f' => $f['from'], 't' => $f['to']];
        if ($f['location_id'] !== null) {
            $w .= ' AND (st.from_location_id = :l1 OR st.to_location_id = :l2)';
            $p += ['l1' => $f['location_id'], 'l2' => $f['location_id']];
        }
        $rows = array_map(static fn (array $r): array => ['transfer_no' => $r['transfer_no'], 'from' => $r['from_name'], 'to' => $r['to_name'], 'status' => str_replace('_', ' ', (string) $r['status']),
            'lines' => (int) $r['lines'], 'requested' => self::q($r['req']), 'dispatched' => self::q($r['dis']), 'received' => self::q($r['rec']),
            'value' => self::m($r['value']), 'created' => Clock::iso($r['created_at']), 'completed' => Clock::iso($r['received_at'])],
            $t->all("SELECT st.*, lf.name from_name, lt.name to_name, COUNT(ti.id) lines, SUM(ti.qty_requested) req, SUM(COALESCE(ti.qty_dispatched, 0)) dis,
                     SUM(COALESCE(ti.qty_received, 0)) rec, SUM(COALESCE(ti.qty_dispatched, ti.qty_approved, ti.qty_requested) * ti.unit_cost) value
                     FROM stock_transfers st JOIN locations lf ON lf.id = st.from_location_id JOIN locations lt ON lt.id = st.to_location_id
                     LEFT JOIN transfer_items ti ON ti.transfer_id = st.id WHERE $w GROUP BY st.id ORDER BY st.id DESC" . self::lim(), $p));
        return ['columns' => [self::col('transfer_no', 'Transfer'), self::col('from', 'From'), self::col('to', 'To'), self::col('status', 'Status'), self::col('lines', 'Lines', 'int'),
            self::col('requested', 'Requested', 'qty'), self::col('dispatched', 'Dispatched', 'qty'), self::col('received', 'Received', 'qty'), self::col('value', 'Value at cost', 'money'),
            self::col('created', 'Created', 'datetime'), self::col('completed', 'Received at', 'datetime')], 'rows' => $rows, 'totals' => self::sumCols($rows, ['lines', 'value'], ['transfer_no' => 'Total'])];
    }

    private static function audit_variance(AuthContext $ctx, TenantRepository $t, array $f): array
    {
        [$lw, $lp] = self::locWhere($ctx, $f, 'a.location_id');
        $rows = array_map(static fn (array $r): array => ['audit_no' => $r['audit_no'], 'location' => $r['location'], 'scope' => $r['scope'], 'lines' => (int) $r['lines'],
            'lines_with_variance' => (int) $r['var_lines'], 'variance_qty' => self::q($r['variance_qty']), 'variance_value' => self::m($r['variance_value']),
            'posted' => Clock::iso($r['posted_at']), 'approved_by' => $r['approver'] ?? '—'],
            $t->all("SELECT a.*, l.name location, u.name approver, (SELECT COUNT(*) FROM inventory_audit_items i WHERE i.shop_id = a.shop_id AND i.audit_id = a.id) lines,
                     (SELECT COUNT(*) FROM inventory_audit_items i WHERE i.shop_id = a.shop_id AND i.audit_id = a.id AND i.variance_qty <> 0) var_lines
                     FROM inventory_audits a JOIN locations l ON l.id = a.location_id LEFT JOIN users u ON u.id = a.approved_by
                     WHERE a.shop_id = :shop_id AND a.status = 'posted' AND $lw AND DATE(a.posted_at) BETWEEN :f AND :t ORDER BY a.posted_at DESC",
                $lp + ['f' => $f['from'], 't' => $f['to']]));
        return ['columns' => [self::col('audit_no', 'Audit'), self::col('location', 'Location'), self::col('scope', 'Scope'), self::col('lines', 'Lines', 'int'),
            self::col('lines_with_variance', 'With variance', 'int'), self::col('variance_qty', 'Variance qty', 'qty'), self::col('variance_value', 'Variance value', 'money'),
            self::col('posted', 'Posted', 'datetime'), self::col('approved_by', 'Approved by')], 'rows' => $rows,
            'totals' => self::sumCols($rows, ['lines', 'lines_with_variance', 'variance_value'], ['audit_no' => 'Total'])];
    }

    // ------------------------------------------------------------------ finance

    private static function expenses(AuthContext $ctx, TenantRepository $t, array $f): array
    {
        [$lw, $lp] = self::locWhere($ctx, $f, 'e.location_id');
        $rows = array_map(static fn (array $r): array => ['location' => $r['location'], 'category' => $r['category'], 'count' => (int) $r['n'], 'amount' => self::m($r['amt'])],
            $t->all("SELECT l.name location, c.name category, COUNT(*) n, SUM(e.amount) amt FROM expenses e JOIN locations l ON l.id = e.location_id
                     JOIN expense_categories c ON c.id = e.category_id WHERE e.shop_id = :shop_id AND e.status = 'approved' AND $lw AND e.expense_date BETWEEN :f AND :t
                     GROUP BY l.name, c.name ORDER BY l.name, amt DESC", $lp + ['f' => $f['from'], 't' => $f['to']]));
        return ['columns' => [self::col('location', 'Location'), self::col('category', 'Category'), self::col('count', 'Entries', 'int'), self::col('amount', 'Amount', 'money')],
            'rows' => $rows, 'totals' => self::sumCols($rows, ['count', 'amount'], ['location' => 'Total'])];
    }

    private static function debts_ageing(AuthContext $ctx, TenantRepository $t, array $f): array
    {
        $keys = ['current', 'd1_30', 'd31_60', 'd61_90', 'd90_plus'];
        $by = [];
        foreach ($t->all('SELECT d.customer_id, d.due_date, c.name, c.phone, c.credit_limit,
                          d.amount - COALESCE((SELECT SUM(a.amount) FROM debt_payment_allocations a WHERE a.shop_id = d.shop_id AND a.debt_id = d.id), 0) AS left_amt
                          FROM customer_debts d JOIN customers c ON c.id = d.customer_id WHERE d.shop_id = :shop_id') as $r) {
            $left = self::m($r['left_amt']);
            if ($left <= 0) {
                continue;
            }
            $days = (int) floor((Clock::ts() - (int) strtotime((string) $r['due_date'])) / 86400);
            $b = $days <= 0 ? 'current' : ($days <= 30 ? 'd1_30' : ($days <= 60 ? 'd31_60' : ($days <= 90 ? 'd61_90' : 'd90_plus')));
            $cid = (int) $r['customer_id'];
            $by[$cid] ??= ['customer' => $r['name'], 'phone' => Phone::mask($r['phone']), 'credit_limit' => self::m($r['credit_limit']), 'total' => 0] + array_fill_keys($keys, 0);
            $by[$cid][$b] += $left;
            $by[$cid]['total'] += $left;
        }
        $rows = array_values($by);
        usort($rows, static fn ($a, $b) => $b['total'] <=> $a['total']);
        return ['columns' => [self::col('customer', 'Customer'), self::col('phone', 'Phone'), self::col('credit_limit', 'Credit limit', 'money'), self::col('current', 'Not yet due', 'money'),
            self::col('d1_30', '1–30 days', 'money'), self::col('d31_60', '31–60 days', 'money'), self::col('d61_90', '61–90 days', 'money'), self::col('d90_plus', '90+ days', 'money'),
            self::col('total', 'Total owed', 'money')], 'rows' => $rows, 'totals' => self::sumCols($rows, array_merge($keys, ['total']), ['customer' => 'Total'])];
    }

    private static function tax(AuthContext $ctx, TenantRepository $t, array $f): array
    {
        [$w, $p] = self::salesWhere($ctx, $f);
        $rows = array_map(static fn (array $r): array => ['month' => $r['ym'], 'component' => $r['code'] . ' — ' . $r['name'], 'rate' => rtrim(rtrim((string) $r['rate'], '0'), '.') . '%',
            'taxable_amount' => self::m($r['base']), 'tax' => self::m($r['amt'])],
            $t->all("SELECT DATE_FORMAT(s.business_date, '%Y-%m') ym, st.code, st.name, st.rate, SUM(" . self::SIGN . " * ABS(st.taxable_amount)) base, SUM(" . self::SIGN . " * ABS(st.tax_amount)) amt
                     FROM sale_taxes st JOIN sales s ON s.id = st.sale_id WHERE st.shop_id = :shop_id AND $w GROUP BY ym, st.code, st.name, st.rate ORDER BY ym, st.code", $p));
        $exempt = self::m($t->value("SELECT SUM(" . self::SIGN . " * ABS(i.line_total)) FROM sale_items i JOIN sales s ON s.id = i.sale_id
                                     WHERE i.shop_id = :shop_id AND i.tax_treatment <> 'taxable' AND $w", $p));
        return ['columns' => [self::col('month', 'Month'), self::col('component', 'Tax'), self::col('rate', 'Rate'), self::col('taxable_amount', 'Taxable amount', 'money'), self::col('tax', 'Tax collected', 'money')],
            'rows' => $rows, 'totals' => self::sumCols($rows, ['tax'], ['month' => 'Total']),
            'notes' => 'Exempt / zero-rated sales in the period: GHS ' . Money::format($exempt) . '. Refunds and voids are subtracted. File with the GRA using these totals.'];
    }

    private static function shift_z(AuthContext $ctx, TenantRepository $t, array $f): array
    {
        [$lw, $lp] = self::locWhere($ctx, $f, 'sh.location_id');
        $w = "sh.shop_id = :shop_id AND sh.status = 'closed' AND $lw AND DATE(sh.closed_at) BETWEEN :f AND :t";
        $lp += ['f' => $f['from'], 't' => $f['to']];
        if ($f['user_id'] !== null) {
            $w .= ' AND sh.user_id = :uid';
            $lp['uid'] = $f['user_id'];
        }
        $rows = array_map(static fn (array $r): array => ['shift' => '#' . $r['id'], 'location' => $r['location'], 'cashier' => $r['cashier'], 'opened' => Clock::iso($r['opened_at']),
            'closed' => Clock::iso($r['closed_at']), 'opening_float' => self::m($r['opening_float']), 'cash_sales' => self::m($r['cash_sales']), 'cash_refunds' => self::m($r['cash_refunds']),
            'expected' => self::m($r['expected_cash']), 'counted' => self::m($r['counted_cash']), 'over_short' => self::m($r['over_short']),
            'signoff' => (int) $r['signoff_required'] === 1 ? ($r['signed_off_at'] ? 'Signed off' : 'Needs sign-off') : '—'],
            $t->all("SELECT sh.*, l.name location, u.name cashier FROM shifts sh JOIN locations l ON l.id = sh.location_id LEFT JOIN users u ON u.id = sh.user_id
                     WHERE $w ORDER BY sh.closed_at DESC" . self::lim(), $lp));
        return ['columns' => [self::col('shift', 'Shift'), self::col('location', 'Location'), self::col('cashier', 'Cashier'), self::col('opened', 'Opened', 'datetime'),
            self::col('closed', 'Closed', 'datetime'), self::col('opening_float', 'Float', 'money'), self::col('cash_sales', 'Cash sales', 'money'),
            self::col('cash_refunds', 'Cash refunds', 'money'), self::col('expected', 'Expected', 'money'), self::col('counted', 'Counted', 'money'),
            self::col('over_short', 'Over / short', 'money'), self::col('signoff', 'Sign-off')], 'rows' => $rows,
            'totals' => self::sumCols($rows, ['cash_sales', 'cash_refunds', 'expected', 'counted', 'over_short'], ['shift' => 'Total'])];
    }

    // ------------------------------------------------------------------ export

    /** Format one cell for CSV/PDF. */
    public static function cell(mixed $v, string $type): string
    {
        if ($v === null) {
            return '';
        }
        return match ($type) {
            'money' => Money::format((int) $v),
            'pct' => $v . '%',
            'datetime' => is_string($v) ? str_replace(['T', '+00:00', 'Z'], [' ', '', ''], substr($v, 0, 19)) : (string) $v,
            default => (string) $v,
        };
    }

    public static function csv(array $report): string
    {
        $h = fopen('php://temp', 'w+');
        fputcsv($h, [$report['name'] . ' — ' . $report['filters']['from'] . ' to ' . $report['filters']['to']], ',', '"', '\\');
        fputcsv($h, array_map(static fn ($c) => $c['label'] . ($c['type'] === 'money' ? ' (GHS)' : ''), $report['columns']), ',', '"', '\\');
        foreach ($report['rows'] as $r) {
            fputcsv($h, array_map(static fn ($c) => self::safeCsv(self::cell($r[$c['key']] ?? null, $c['type'])), $report['columns']), ',', '"', '\\');
        }
        if ($report['totals']) {
            fputcsv($h, array_map(static fn ($c) => self::safeCsv(self::cell($report['totals'][$c['key']] ?? null, $c['type'])), $report['columns']), ',', '"', '\\');
        }
        rewind($h);
        $out = "\xEF\xBB\xBF" . stream_get_contents($h);
        fclose($h);
        return $out;
    }

    /** Block CSV/formula injection when the file is opened in Excel. */
    private static function safeCsv(string $s): string
    {
        return $s !== '' && in_array($s[0], ['=', '+', '@', "\t", "\r"], true) || ($s !== '' && $s[0] === '-' && !is_numeric($s)) ? "'" . $s : $s;
    }

    public static function pdf(array $report, string $shopName): string
    {
        $cols = array_map(static fn ($c) => ['label' => $c['label'], 'align' => $c['align'], 'width' => in_array($c['type'], ['money', 'int', 'qty', 'pct'], true) ? 1.0 : 1.6], $report['columns']);
        $rows = array_map(static fn ($r) => array_map(static fn ($c) => self::cell($r[$c['key']] ?? null, $c['type']), $report['columns']), $report['rows']);
        $tot = $report['totals'] ? array_map(static fn ($c) => self::cell($report['totals'][$c['key']] ?? null, $c['type']), $report['columns']) : [];
        $sub = $shopName . ' · ' . $report['filters']['from'] . ' to ' . $report['filters']['to'] . ' · amounts in GHS';
        $pdf = new Pdf($report['name'], $sub, trim(($report['notes'] ?? '') . '  Generated ' . str_replace('T', ' ', substr((string) $report['generated_at'], 0, 16))));
        return $pdf->table($cols, $rows, $tot);
    }
}
