<?php
/**
 * Full data export (portability, also allowed while the subscription is expired):
 * every tenant table as CSV inside one ZIP (or .csv.gz files in a .tar-free bundle when ZipArchive is missing).
 * Secrets (password/PIN hashes, MFA secrets, token verifiers, encrypted keys) are never exported.
 * Built by the job runner in time-boxed batches; the owner gets a signed download link valid for 24 hours.
 */

declare(strict_types=1);

final class ExportService
{
    /** table => columns to drop */
    public const TABLES = [
        'shops' => ['owner_user_id'], 'locations' => [], 'branches' => [], 'users' => ['password_hash', 'pin_hash', 'pin_kdf_salt', 'pin_kdf_hash', 'pin_kdf_iterations'],
        'roles' => [], 'user_locations' => [], 'categories' => [], 'products' => [], 'price_history' => [], 'barcode_history' => [], 'product_stock' => [],
        'stock_movements' => [], 'stock_transfers' => [], 'transfer_items' => [], 'stock_adjustments' => [], 'stock_adjustment_items' => [],
        'inventory_audits' => [], 'inventory_audit_items' => [], 'customers' => [], 'customer_debts' => [], 'debt_payments' => [], 'loyalty_transactions' => [],
        'sales' => ['device_signature', 'public_token'], 'sale_items' => [], 'sale_payments' => [], 'sale_taxes' => [], 'shifts' => [], 'shift_cash_movements' => [],
        'suppliers' => [], 'purchase_orders' => [], 'purchase_order_items' => [], 'goods_receipts' => [], 'goods_receipt_items' => [],
        'supplier_invoices' => ['file_path'], 'supplier_invoice_items' => [], 'supplier_payments' => [], 'expense_categories' => [], 'expenses' => ['receipt_path'],
        'tax_components' => [], 'tax_classes' => [], 'daily_sales_summary' => [], 'day_closures' => [], 'period_locks' => [],
        'subscriptions' => [], 'payments' => ['gateway_response'], 'audit_logs' => [],
    ];

    public static function queue(AuthContext $ctx, string $kind = 'full_shop', array $params = []): int
    {
        $running = DB::value("SELECT id FROM data_exports WHERE shop_id = :s AND status IN ('queued','running')", ['s' => $ctx->shopId]);
        if ($running !== null) {
            throw new ConflictException('An export is already being prepared. You will be notified when it is ready.', 'EXPORT_IN_PROGRESS');
        }
        $id = DB::insert('data_exports', ['shop_id' => $ctx->shopId, 'requested_by' => $ctx->userIdOrFail(), 'kind' => $kind, 'params' => $params ? Json::encode($params) : null, 'status' => 'queued']);
        DB::insert('jobs', ['job_name' => 'data_export', 'run_window' => 'manual:' . substr(str_replace('-', '', Uuid::v4()), 0, 24), 'shop_id' => $ctx->shopId, 'status' => 'pending', 'payload' => Json::encode(['export_id' => $id])]);
        AuditService::log($ctx, 'data.export_requested', 'data_export', $id, null, ['kind' => $kind]);
        return $id;
    }

    /** Build one export. Returns true when finished. Resumable: the table cursor is kept in the job's cursor_state. */
    public static function build(int $exportId, float $deadline): bool
    {
        $e = DB::one('SELECT * FROM data_exports WHERE id = :id', ['id' => $exportId]);
        if ($e === null || !in_array($e['status'], ['queued', 'running'], true)) {
            return true;
        }
        $shopId = (int) $e['shop_id'];
        DB::exec("UPDATE data_exports SET status = 'running' WHERE id = :id AND status = 'queued'", ['id' => $exportId]);
        $dir = rtrim((string) Config::get('app.private_path'), '/') . '/' . $shopId . '/exports/' . $exportId;
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create export folder');
        }
        foreach (self::TABLES as $table => $drop) {
            $file = "$dir/$table.csv";
            if (is_file($file . '.done')) {
                continue;
            }
            if (microtime(true) > $deadline) {
                return false;
            }
            $h = fopen($file, 'w');
            fwrite($h, "\xEF\xBB\xBF");
            $col = $table === 'shops' ? 'id' : 'shop_id';
            $header = false;
            $last = 0;
            while (true) {
                $rows = DB::all("SELECT * FROM $table WHERE $col = :s AND id > :last ORDER BY id LIMIT 2000", ['s' => $shopId, 'last' => $last]);
                if (!$rows) {
                    break;
                }
                foreach ($rows as $r) {
                    $last = (int) $r['id'];
                    foreach ($drop as $d) {
                        unset($r[$d]);
                    }
                    if (!$header) {
                        fputcsv($h, array_keys($r), ',', '"', '\\');
                        $header = true;
                    }
                    fputcsv($h, array_values($r), ',', '"', '\\');
                }
            }
            fclose($h);
            touch($file . '.done');
        }
        $readme = "Data export for shop #$shopId, created " . Clock::now() . " (Africa/Accra).\nOne CSV per table, UTF-8. Money is in Ghana cedis with 2 decimals; quantities have 3 decimals.\n"
            . "Password, PIN and MFA secrets are never included.\n";
        file_put_contents("$dir/README.txt", $readme);
        if (class_exists('ZipArchive')) {
            $zipPath = dirname($dir) . "/export-$exportId.zip";
            $zip = new ZipArchive();
            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Cannot create zip');
            }
            foreach (glob("$dir/*.csv") ?: [] as $f) {
                $zip->addFile($f, basename($f));
            }
            $zip->addFile("$dir/README.txt", 'README.txt');
            $zip->close();
        } else {
            $zipPath = dirname($dir) . "/export-$exportId.csv.gz";
            $gz = gzopen($zipPath, 'w9');
            foreach (glob("$dir/*.csv") ?: [] as $f) {
                gzwrite($gz, "\n===== " . basename($f) . " =====\n" . file_get_contents($f));
            }
            gzclose($gz);
        }
        foreach (glob("$dir/*") ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir);
        $expires = Clock::plus(86400); // the file is kept 24 h; short-lived download links are issued to the requester on demand
        $rel = $shopId . '/exports/' . basename($zipPath);
        DB::exec("UPDATE data_exports SET status = 'ready', file_path = :p, size_bytes = :b, one_time_token_id = :t, completed_at = :n, expires_at = :x WHERE id = :id",
            ['p' => $rel, 'b' => filesize($zipPath) ?: 0, 't' => null, 'n' => Clock::now(), 'x' => $expires, 'id' => $exportId]);
        NotificationService::toUsers($shopId, [(int) $e['requested_by']], 'export.ready', 'Your data export is ready',
            'Download it from Settings → Data export within 24 hours.', 'data_export', $exportId, '/settings?tab=export', 'export_ready:' . $exportId);
        AuditService::logAs('system', null, $shopId, 'data.export_ready', 'data_export', $exportId, null, ['size_bytes' => filesize($zipPath) ?: 0]);
        return true;
    }

    /** Absolute path of a finished export, or null when the stored path is not an export file name we produce. */
    public static function filePath(array $e): ?string
    {
        if (!preg_match('#^\d+/exports/export-\d+\.(zip|csv\.gz)$#', (string) $e['file_path'])) {
            return null;
        }
        return rtrim((string) Config::get('app.private_path'), '/') . '/' . $e['file_path'];
    }

    public static function expire(): int
    {
        $n = 0;
        foreach (DB::all("SELECT * FROM data_exports WHERE status = 'ready' AND expires_at < :n", ['n' => Clock::now()]) as $e) {
            $path = self::filePath($e);
            if ($path !== null && is_file($path)) {
                @unlink($path);
            }
            DB::exec("UPDATE data_exports SET status = 'expired' WHERE id = :id", ['id' => (int) $e['id']]);
            $n++;
        }
        return $n;
    }
}
