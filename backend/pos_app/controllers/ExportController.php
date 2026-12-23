<?php
/**
 * Full data export: request (step-up), list, and download through a short-lived signed link.
 * Allowed even when the subscription has expired (route option sub=exempt/readonly) — shops can always take their data.
 */

declare(strict_types=1);

final class ExportController extends Controller
{
    public function index(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $base = rtrim((string) Config::get('app.api_url', ''), '/');
        $rows = $t->all('SELECT e.*, u.name requester FROM data_exports e LEFT JOIN users u ON u.id = e.requested_by WHERE e.shop_id = :shop_id ORDER BY e.id DESC LIMIT 20');
        return $this->ok(array_map(static function (array $e) use ($ctx, $base): array {
            $link = null;
            if ($e['status'] === 'ready' && (int) $e['requested_by'] === $ctx->userId && !Clock::isPast($e['expires_at'])) {
                // A fresh 15-minute link each time the list is opened; the token itself is never stored in clear.
                $ott = TokenService::issueOneTime('signed_download', 900, ['shop_id' => $ctx->shopId, 'user_id' => $ctx->userId, 'payload' => ['export_id' => (int) $e['id']]]);
                $link = $base . '/v1/downloads/' . rawurlencode($ott['token']);
            }
            return ['id' => (int) $e['id'], 'kind' => $e['kind'], 'status' => $e['status'], 'requested_by' => $e['requester'], 'size_bytes' => $e['size_bytes'] !== null ? (int) $e['size_bytes'] : null,
                'error' => $e['error'], 'created_at' => Clock::iso($e['created_at']), 'completed_at' => Clock::iso($e['completed_at']), 'expires_at' => Clock::iso($e['expires_at']),
                'download_url' => $link];
        }, $rows));
    }

    public function store(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $id = DB::transaction(static fn (): int => ExportService::queue($ctx));
        return $this->created($req, ['id' => $id, 'status' => 'queued'], 'data_export', $id, 'Export started — you will be notified when it is ready');
    }

    public function download(Request $req): Response
    {
        $row = TokenService::consumeOneTime($req->param('token'), 'signed_download');
        if ($row === null) {
            throw new NotFoundException('This download link has expired. Open Data export again for a new link.', 'LINK_EXPIRED');
        }
        $e = DB::one("SELECT * FROM data_exports WHERE id = :id AND shop_id = :s AND status = 'ready'", ['id' => (int) ($row['payload']['export_id'] ?? 0), 's' => (int) $row['shop_id']]);
        $path = $e !== null ? ExportService::filePath($e) : null;
        if ($path === null || !is_file($path)) {
            throw new NotFoundException('The export file is no longer available.');
        }
        AuditService::logAs('user', (int) $row['user_id'], (int) $row['shop_id'], 'data.export_downloaded', 'data_export', (int) $e['id']);
        $slug = (string) DB::value('SELECT slug FROM shops WHERE id = :s', ['s' => (int) $row['shop_id']]);
        return Response::file($path, str_ends_with($path, '.zip') ? 'application/zip' : 'application/gzip', $slug . '-export-' . substr((string) $e['completed_at'], 0, 10) . '.' . pathinfo($path, PATHINFO_EXTENSION));
    }
}
