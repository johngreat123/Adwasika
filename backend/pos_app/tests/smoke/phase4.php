<?php
/**
 * Phase 4 smoke test (purchasing, expenses, stocktake, reports, reconciliation, fraud, day close, period lock,
 * audit log, data export, public receipts, cron) against the DEMO database (php tools/seed_demo.php + seed_shops.php).
 *
 *   php tests/smoke/phase4.php [base_url]
 *
 * Uses non-owner accounts only (owners always need MFA). A "Procurement Officer" role + user is added to the
 * demo shop the first time (idempotent) because the stock roles split purchasing between owner and accountant.
 * Records it creates use realistic wording and re-use one supplier, so they blend into the demo data.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap.php';
require __DIR__ . '/ApiClient.php';
require __DIR__ . '/Smoke.php';

$base = $argv[1] ?? 'http://localhost/pos/backend/public_html/api';
$shop = 'melcom-demo';
$shopId = (int) DB::value('SELECT id FROM shops WHERE slug = :s', ['s' => $shop]);
if ($shopId === 0) {
    fwrite(STDERR, "Demo shop $shop not found — run tools/seed_demo.php first.\n");
    exit(2);
}

function idem(): string
{
    return Uuid::v4();
}

function login(string $base, string $shop, string $email): ApiClient
{
    $c = new ApiClient($base);
    $r = $c->call('POST', '/v1/auth/login', ['shop' => $shop, 'identifier' => $email, 'password' => 'Password@123', 'device' => $c->device()]);
    $d = $r['body']['data'] ?? [];
    Smoke::check("login $email", isset($d['access_token']), $r['raw']);
    $c->token = $d['access_token'] ?? null;
    return $c;
}

function data(array $r): array
{
    return (array) ($r['body']['data'] ?? []);
}

// ---------------------------------------------------------------- fixture: procurement officer
$perms = ['supplier.view', 'supplier.manage', 'po.view', 'po.create', 'po.approve', 'po.receive', 'supplier_invoice.manage', 'product.view', 'stock.view',
    'location.view', 'dashboard.view', 'cost.view', 'notification.view', 'report.stock', 'report.export', 'data.export', 'day.close', 'expense.view', 'expense.create'];
DB::transaction(static function () use ($shopId, $perms): void {
    $roleId = (int) DB::value("SELECT id FROM roles WHERE shop_id = :s AND name = 'Procurement Officer' AND deleted_at IS NULL", ['s' => $shopId]);
    if ($roleId === 0) {
        $roleId = DB::insert('roles', ['shop_id' => $shopId, 'name' => 'Procurement Officer', 'description' => 'Suppliers, purchase orders, receiving and supplier invoices',
            'is_system' => 0, 'is_owner' => 0, 'location_scope' => 'all']);
    }
    foreach ($perms as $p) {
        DB::exec('INSERT IGNORE INTO role_permissions (shop_id, role_id, permission_id) SELECT :s, :r, id FROM permissions WHERE perm_key = :p',
            ['s' => $shopId, 'r' => $roleId, 'p' => $p]);
    }
    if (DB::value("SELECT id FROM users WHERE shop_id = :s AND email = 'procurement@melcomdemo.test'", ['s' => $shopId]) === null) {
        $n = (int) DB::value('SELECT COUNT(*) FROM users WHERE shop_id = :s', ['s' => $shopId]) + 1;
        $prefix = (string) DB::value('SELECT sku_prefix FROM shops WHERE id = :s', ['s' => $shopId]);
        DB::insert('users', ['shop_id' => $shopId, 'staff_no' => sprintf('%s-S%03d', $prefix, $n + 100), 'name' => 'Abena Procurement', 'email' => 'procurement@melcomdemo.test',
            'phone' => '0244100200', 'password_hash' => password_hash('Password@123', PASSWORD_DEFAULT), 'role_id' => $roleId, 'status' => 'active']);
    }
});

// Local test runs log in many times from 127.0.0.1: reset the login counters so the per-IP limit does not trip.
DB::exec("DELETE FROM rate_limits WHERE bucket LIKE 'login%' OR bucket = 'fail:login'");
echo "== logins\n";
$buyer = login($base, $shop, 'procurement@melcomdemo.test');
$wh = login($base, $shop, 'warehouse@melcomdemo.test');
$acc = login($base, $shop, 'accounts@melcomdemo.test');
$mgr = login($base, $shop, 'accra.manager@melcomdemo.test');

$mainWh = (int) DB::value("SELECT id FROM locations WHERE shop_id = :s AND type = 'main_warehouse' ORDER BY id LIMIT 1", ['s' => $shopId]);
$accraBranch = (int) DB::value("SELECT l.id FROM locations l JOIN user_locations ul ON ul.location_id = l.id JOIN users u ON u.id = ul.user_id
    WHERE u.email = 'accra.manager@melcomdemo.test' AND l.type = 'branch' LIMIT 1");
$products = DB::all('SELECT p.id FROM products p JOIN product_stock ps ON ps.product_id = p.id AND ps.location_id = :l WHERE p.shop_id = :s AND p.deleted_at IS NULL ORDER BY p.id LIMIT 3',
    ['s' => $shopId, 'l' => $mainWh]);
[$p1, $p2, $p3] = array_map(static fn (array $p): int => (int) $p['id'], $products);
$stockBefore = (float) DB::value('SELECT qty FROM product_stock WHERE product_id = :p AND location_id = :l', ['p' => $p1, 'l' => $mainWh]);

echo "== suppliers\n";
// Re-use one realistic supplier across runs so the demo data does not fill up with test suppliers.
const TEST_SUPPLIER = 'Kumasi Central Wholesale Ltd';
$sup = (int) (DB::value('SELECT id FROM suppliers WHERE shop_id = :s AND name = :n ORDER BY id LIMIT 1', ['s' => $shopId, 'n' => TEST_SUPPLIER]) ?? 0);
if ($sup === 0) {
    $r = $buyer->call('POST', '/v1/suppliers', ['name' => TEST_SUPPLIER, 'phone' => '0322024811', 'payment_terms_days' => 30], ['idem' => idem()]);
    Smoke::status('create supplier', $r, 201);
    $sup = (int) (data($r)['id'] ?? 0);
} else {
    $r = $buyer->call('POST', '/v1/suppliers', ['name' => TEST_SUPPLIER, 'phone' => '0322024811'], ['idem' => idem()]);
    Smoke::status('duplicate supplier name refused', $r, 422);
}
$r = $buyer->call('GET', '/v1/suppliers?q=' . rawurlencode('Kumasi Central'));
Smoke::check('list suppliers', $r['status'] === 200 && count(data($r)) >= 1, $r['raw']);
$r = $wh->call('POST', '/v1/suppliers', ['name' => 'Nope'], ['idem' => idem()]);
Smoke::status('warehouse manager cannot create supplier', $r, 403);

echo "== purchase order → send → GRN\n";
$r = $buyer->call('POST', '/v1/purchase-orders', ['supplier_id' => $sup, 'location_id' => $mainWh, 'notes' => 'Monthly restock for the main warehouse',
    'items' => [['product_id' => $p1, 'qty' => '10', 'unit_cost' => '5.00'], ['product_id' => $p2, 'qty' => '4', 'unit_cost' => '12.50']]], ['idem' => idem()]);
Smoke::status('create PO (draft)', $r, 201);
$po = data($r);
$poId = (int) ($po['id'] ?? 0);
Smoke::check('PO total 100.00 (10000 pesewas)', ($po['total'] ?? 0) === 10000, $po);
$r = $buyer->call('POST', '/v1/purchase-orders', ['supplier_id' => $sup, 'location_id' => $accraBranch, 'items' => [['product_id' => $p1, 'qty' => '1', 'unit_cost' => '1.00']]], ['idem' => idem()]);
Smoke::check('PO to a branch refused', in_array($r['status'], [403, 422], true), $r['raw']);
$r = $buyer->call('POST', "/v1/purchase-orders/$poId/send", [], ['idem' => idem()]);
Smoke::status('send PO', $r, 200);
$r = $wh->call('POST', '/v1/goods-receipts', ['location_id' => $mainWh, 'po_id' => $poId, 'client_uuid' => $grnUuid = idem(),
    'items' => [['product_id' => $p1, 'qty' => '6', 'unit_cost' => '5.00']]], ['idem' => idem()]);
Smoke::status('partial GRN', $r, 201);
$r2 = $wh->call('POST', '/v1/goods-receipts', ['location_id' => $mainWh, 'po_id' => $poId, 'client_uuid' => $grnUuid,
    'items' => [['product_id' => $p1, 'qty' => '6', 'unit_cost' => '5.00']]], ['idem' => idem()]);
Smoke::check('GRN replay is idempotent (same id)', ($r2['body']['data']['id'] ?? -1) === ($r['body']['data']['id'] ?? -2), $r2['raw']);
$stockAfter = (float) DB::value('SELECT qty FROM product_stock WHERE product_id = :p AND location_id = :l', ['p' => $p1, 'l' => $mainWh]);
Smoke::check('stock +6 after GRN', abs($stockAfter - $stockBefore - 6) < 0.0001, [$stockBefore, $stockAfter]);
$r = $wh->call('POST', '/v1/goods-receipts', ['location_id' => $mainWh, 'po_id' => $poId, 'client_uuid' => idem(),
    'items' => [['product_id' => $p1, 'qty' => '50', 'unit_cost' => '5.00']]], ['idem' => idem()]);
Smoke::check('over-receipt refused', in_array($r['status'], [409, 422], true), $r['raw']);
$r = $buyer->call('GET', "/v1/purchase-orders/$poId");
Smoke::check('PO partially received', (data($r)['status'] ?? '') === 'partially_received', data($r)['status'] ?? $r['raw']);

echo "== supplier invoice → 3-way match → approve → pay\n";
$r = $buyer->call('POST', '/v1/supplier-invoices', ['po_id' => $poId, 'invoice_no' => 'SMK-' . substr(idem(), 0, 8), 'invoice_date' => Clock::today(),
    'items' => [['product_id' => $p1, 'qty' => '6', 'unit_cost' => '5.00']]], ['idem' => idem()]);
Smoke::status('create invoice', $r, 201);
$inv = data($r);
$invId = (int) ($inv['id'] ?? 0);
Smoke::check('invoice matched', ($inv['match_status'] ?? '') === 'matched', $inv['match_status'] ?? $r['raw']);
$r = $buyer->call('POST', '/v1/supplier-invoices', ['po_id' => $poId, 'invoice_no' => 'SMK-BAD-' . substr(idem(), 0, 6), 'invoice_date' => Clock::today(),
    'items' => [['product_id' => $p1, 'qty' => '9', 'unit_cost' => '6.00']]], ['idem' => idem()]);
Smoke::check('over-billed invoice flagged', ($r['body']['data']['match_status'] ?? '') === 'mismatch', $r['raw']);
$badInv = (int) ($r['body']['data']['id'] ?? 0);
$r = $acc->call('POST', "/v1/supplier-invoices/$badInv/approve", [], ['idem' => idem()]);
Smoke::check('mismatched invoice cannot be approved', in_array($r['status'], [409, 422], true), $r['raw']);
$r = $acc->call('POST', "/v1/supplier-invoices/$invId/approve", [], ['idem' => idem()]);
Smoke::status('accountant approves invoice', $r, 200);
$r = $acc->call('POST', '/v1/supplier-payments', ['invoice_id' => $invId, 'amount' => '50.00', 'method' => 'momo', 'reference' => 'TRF-' . strtoupper(substr(idem(), 0, 6)), 'client_uuid' => idem()], ['idem' => idem()]);
Smoke::check('over-payment refused', in_array($r['status'], [409, 422], true), $r['raw']);
$r = $acc->call('POST', '/v1/supplier-payments', ['invoice_id' => $invId, 'amount' => '30.00', 'method' => 'bank', 'reference' => 'TRF-' . strtoupper(substr(idem(), 0, 6)), 'client_uuid' => idem()], ['idem' => idem()]);
Smoke::status('pay invoice in full', $r, 201);
$r = $acc->call('GET', "/v1/supplier-invoices/$invId");
Smoke::check('invoice paid', (data($r)['status'] ?? '') === 'paid', data($r)['status'] ?? $r['raw']);

echo "== expenses (maker-checker)\n";
$cat = (int) DB::value('SELECT id FROM expense_categories WHERE shop_id = :s AND deleted_at IS NULL ORDER BY id LIMIT 1', ['s' => $shopId]);
$r = $mgr->call('POST', '/v1/expenses', ['location_id' => $accraBranch, 'category_id' => $cat, 'amount' => '85.00', 'expense_date' => Clock::today(),
    'payee' => 'Goil Filling Station, Spintex', 'payment_method' => 'cash', 'description' => 'Generator fuel (diesel)', 'client_uuid' => idem()], ['idem' => idem()]);
Smoke::status('manager records expense', $r, 201);
$exp = (int) (data($r)['id'] ?? 0);
$r = $acc->call('POST', '/v1/expenses', ['location_id' => $accraBranch, 'category_id' => $cat, 'amount' => '20.00', 'expense_date' => Clock::today(),
    'description' => 'Office printer paper and toner', 'client_uuid' => idem()], ['idem' => idem()]);
$own = (int) (data($r)['id'] ?? 0);
$r = $acc->call('POST', "/v1/expenses/$own/approve", [], ['idem' => idem()]);
Smoke::status('cannot approve own expense', $r, 403);
$r = $acc->call('POST', "/v1/expenses/$exp/approve", [], ['idem' => idem()]);
Smoke::status('accountant approves manager expense', $r, 200);
$r = $acc->call('POST', "/v1/expenses/$own/reject", ['reason' => 'Duplicate request'], ['idem' => idem()]);
Smoke::check('own expense can be rejected (cleanup) or is blocked', in_array($r['status'], [200, 403], true), $r['raw']);
$r = $mgr->call('GET', '/v1/expenses?location_id=' . $accraBranch);
Smoke::check('list expenses with totals', $r['status'] === 200 && isset($r['body']['meta']['totals']), $r['raw']);

echo "== stocktake\n";
DB::exec("UPDATE inventory_audits SET status = 'cancelled' WHERE shop_id = :s AND location_id = :l AND status IN ('draft','counting','submitted') AND notes = 'Spot check - main warehouse'",
    ['s' => $shopId, 'l' => $mainWh]);
$r = $wh->call('POST', '/v1/inventory-audits', ['location_id' => $mainWh, 'scope' => 'full', 'notes' => 'Spot check - main warehouse'], ['idem' => idem()]);
Smoke::status('create audit', $r, 201);
$aud = (int) (data($r)['id'] ?? 0);
$r = $wh->call('POST', "/v1/inventory-audits/$aud/start", [], ['idem' => idem()]);
Smoke::status('start audit (snapshot)', $r, 200);
$snap = (float) DB::value('SELECT system_qty_snapshot FROM inventory_audit_items WHERE audit_id = :a AND product_id = :p', ['a' => $aud, 'p' => $p3]);
$r = $wh->call('PUT', "/v1/inventory-audits/$aud/counts", ['items' => [['product_id' => $p3, 'counted_qty' => number_format($snap - 1, 3, '.', ''), 'note' => 'One unit missing on shelf']]], ['idem' => idem()]);
Smoke::status('enter counts', $r, 200);
$r = $wh->call('POST', "/v1/inventory-audits/$aud/submit", [], ['idem' => idem()]);
Smoke::status('submit audit', $r, 200);
$r = $wh->call('POST', "/v1/inventory-audits/$aud/approve", [], ['idem' => idem()]);
Smoke::status('submitter cannot approve own audit', $r, 403);
$r = $mgr->call('POST', "/v1/inventory-audits/$aud/approve", [], ['idem' => idem()]);
Smoke::check('other manager approves (or lacks location access)', in_array($r['status'], [200, 403], true), $r['raw']);
if ($r['status'] === 403) {
    $r = $wh->call('POST', "/v1/inventory-audits/$aud/cancel", ['reason' => 'Recount next week'], ['idem' => idem()]);
    Smoke::check('cancel audit instead', in_array($r['status'], [200, 409], true), $r['raw']);
}

echo "== reports\n";
$r = $acc->call('GET', '/v1/reports');
Smoke::check('report catalogue', $r['status'] === 200 && count(data($r)['reports'] ?? data($r)) >= 10, $r['raw']);
foreach (['sales_summary', 'sales_by_branch', 'profit', 'pnl', 'stock_valuation', 'expenses', 'tax', 'hourly_heatmap', 'debts_ageing'] as $key) {
    $r = $acc->call('GET', "/v1/reports/$key?preset=last30");
    Smoke::check("report $key", $r['status'] === 200 && isset(data($r)['columns']), substr($r['raw'], 0, 300));
}
$r = $acc->call('GET', '/v1/reports/sales_by_branch/export?format=csv&preset=last30');
Smoke::check('CSV export', $r['status'] === 200 && str_contains($r['raw'], 'Branch'), substr($r['raw'], 0, 200));
$r = $acc->call('GET', '/v1/reports/sales_summary/export?format=pdf&preset=last30');
Smoke::check('PDF export', $r['status'] === 200 && str_starts_with($r['raw'], '%PDF-'), substr($r['raw'], 0, 40));
$r = $wh->call('GET', '/v1/reports/pnl');
Smoke::status('warehouse manager cannot see P&L', $r, 403);

echo "== reconciliation & settlement\n";
$r = $acc->call('POST', '/v1/reconciliation/run', ['type' => 'stock_ledger'], ['idem' => idem()]);
Smoke::check('run stock_ledger recon', $r['status'] === 200 && (data($r)[0]['status'] ?? '') === 'passed', $r['raw']);
$r = $acc->call('GET', '/v1/reconciliation/summary');
Smoke::status('recon summary', $r, 200);
$momo = DB::one("SELECT sp.amount, sp.provider_reference, s.sale_no FROM sale_payments sp JOIN sales s ON s.id = sp.sale_id WHERE sp.shop_id = :s AND sp.method = 'momo' ORDER BY sp.id DESC LIMIT 1", ['s' => $shopId]);
$csv = "Transaction ID,Amount,Date\n" . ($momo['provider_reference'] ?? 'NONE') . ',' . ($momo['amount'] ?? '1.00') . ',' . Clock::today() . "\nUNKNOWN-REF-1,9.99," . Clock::today() . "\n";
$r = $acc->call('POST', '/v1/settlements/statements', ['provider' => 'mtn', 'period_from' => Clock::today(), 'period_to' => Clock::today(), 'csv' => $csv,
    'mapping' => ['reference' => 'Transaction ID', 'amount' => 'Amount', 'date' => 'Date']], ['idem' => idem()]);
Smoke::check('import settlement CSV', in_array($r['status'], [200, 201], true), $r['raw']);

echo "== fraud, day close, period lock\n";
$r = $acc->call('GET', '/v1/fraud-alerts');
Smoke::status('fraud alerts list', $r, 200);
$r = $mgr->call('POST', '/v1/day-closures/check', ['location_id' => $accraBranch, 'business_date' => Clock::today()]);
Smoke::check('day close check', $r['status'] === 200 && isset(data($r)['checks']), $r['raw']);
$r = $acc->call('GET', '/v1/period-locks');
Smoke::check('period lock calendar', $r['status'] === 200 && count(data($r)) >= 12, $r['raw']);
$future = gmdate('Y-m', strtotime('first day of next month'));
$r = $acc->call('POST', '/v1/period-locks', ['period' => $future], ['idem' => idem()]);
Smoke::check('cannot lock an unfinished month', in_array($r['status'], [409, 422], true), $r['raw']);

echo "== audit log\n";
$r = $acc->call('GET', '/v1/audit-logs?action=supplier_invoice');
Smoke::check('audit log lists invoice actions', $r['status'] === 200 && count(data($r)) >= 1, $r['raw']);
$r = $acc->call('GET', '/v1/audit-logs/verify');
Smoke::check('audit chain intact', $r['status'] === 200 && (data($r)['ok'] ?? data($r)['valid'] ?? false) === true, $r['raw']);

echo "== data export (step-up) + cron build + signed download\n";
$r = $buyer->call('POST', '/v1/exports', [], ['idem' => idem()]);
Smoke::status('export needs step-up', $r, 403, 'STEP_UP_REQUIRED');
$r = $buyer->call('POST', '/v1/auth/step-up', ['password' => 'Password@123']);
Smoke::status('step-up with password', $r, 200);
$r = $buyer->call('POST', '/v1/exports', [], ['idem' => idem()]);
Smoke::check('queue export', in_array($r['status'], [201, 202], true), $r['raw']);
$deadline = microtime(true) + 120;
do {
    $rep = (new JobRunner(55))->tick(['data_export']);
    $status = (string) DB::value('SELECT status FROM data_exports WHERE shop_id = :s ORDER BY id DESC LIMIT 1', ['s' => $shopId]);
} while ($status !== 'ready' && $status !== 'failed' && microtime(true) < $deadline);
Smoke::check('export built by the job runner', $status === 'ready', $rep);
$r = $buyer->call('GET', '/v1/exports');
$url = (string) (data($r)[0]['download_url'] ?? '');
Smoke::check('signed download link issued', $url !== '', $r['raw']);
if ($url !== '') {
    $path = preg_replace('#^/api#', '', $url);
    $d = (new ApiClient($base))->call('GET', $path, null, ['proof' => false]);
    Smoke::check('download is a ZIP', $d['status'] === 200 && str_starts_with($d['raw'], "PK"), substr($d['raw'], 0, 60));
    $d2 = (new ApiClient($base))->call('GET', $path, null, ['proof' => false]);
    Smoke::check('download link is single-use', $d2['status'] !== 200, $d2['status']);
}

echo "== public receipt\n";
$sale = DB::one("SELECT public_token, sale_no FROM sales WHERE shop_id = :s AND sale_type = 'sale' ORDER BY id DESC LIMIT 1", ['s' => $shopId]);
$pub = new ApiClient($base);
$r = $pub->call('GET', '/v1/public/receipts/' . $sale['public_token'], null, ['proof' => false]);
Smoke::check('public receipt hides cost', $r['status'] === 200 && !str_contains($r['raw'], 'cost_total'), substr($r['raw'], 0, 200));
$code = (string) (data($r)['verify_code'] ?? '');
$r = $pub->call('GET', "/v1/public/verify/$shop/{$sale['sale_no']}?code=$code", null, ['proof' => false]);
Smoke::check('verify genuine receipt', (data($r)['valid'] ?? false) === true, $r['raw']);
$r = $pub->call('GET', "/v1/public/verify/$shop/{$sale['sale_no']}?code=WRONGCODE1", null, ['proof' => false]);
Smoke::check('tampered code rejected', (data($r)['valid'] ?? true) === false, $r['raw']);

echo "== cron\n";
$rep = (new JobRunner(40))->tick(['outbox', 'sms', 'cleanup'], true);
Smoke::check('cron tick outbox/sms/cleanup', ($rep['outbox']['status'] ?? '') === 'succeeded' && ($rep['cleanup']['status'] ?? '') === 'succeeded', $rep);
$h = (new ApiClient($base))->call('GET', '/v1/health', null, ['proof' => false]);
Smoke::check('health sees fresh cron', $h['status'] === 200, substr($h['raw'], 0, 300));

Smoke::finish();
