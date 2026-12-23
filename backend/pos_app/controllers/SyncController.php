<?php
/**
 * Offline till sync (spec Section 8, offline POS).
 *
 * POST /v1/sync/sales     — upload up to 50 sales made while offline. Each sale is processed
 *                           in its own transaction so one bad sale never blocks the rest.
 *                           client_uuid makes every upload idempotent (retries are safe).
 *                           Result per sale: synced | duplicate | rejected (with reason).
 * POST /v1/sync/manifest  — the till sends the client_uuids it still holds; the server answers
 *                           which ones it already has, so the till can clear its queue.
 */

declare(strict_types=1);

final class SyncController extends Controller
{
    public function sales(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $body = $req->json();
        $list = $body['sales'] ?? null;
        if (!is_array($list) || !array_is_list($list) || $list === []) {
            throw ValidationException::field('sales', 'Send a list of sales.');
        }
        if (count($list) > 50) {
            throw ValidationException::field('sales', 'Send at most 50 sales per upload.');
        }
        $results = [];
        foreach ($list as $i => $raw) {
            $uuid = is_array($raw) ? (string) ($raw['client_uuid'] ?? '') : '';
            try {
                if (!is_array($raw)) {
                    throw ValidationException::field("sales.$i", 'Not a sale.');
                }
                $in = SaleController::validateCheckout($raw);
                $extra = Validator::make($raw, ['offline_created_at' => 'nullable|string|max:40', 'shift_id' => 'nullable|id', 'device_signature' => 'nullable|string|max:2000']);
                $in += $extra;
                $ctx->requireLocation((int) $in['location_id']);
                $existing = $t->value('SELECT id FROM sales WHERE shop_id = :shop_id AND client_uuid = :u', ['u' => $in['client_uuid']]);
                if ($existing !== null) {
                    $s = $t->findOrFail('sales', (int) $existing);
                    $results[] = ['client_uuid' => $in['client_uuid'], 'status' => 'duplicate', 'sale_id' => (int) $s['id'], 'sale_no' => $s['sale_no']];
                    continue;
                }
                $id = DB::transaction(fn (): int => SaleService::checkout($ctx, $in, null, 'offline_sync'));
                $s = $t->findOrFail('sales', $id);
                $results[] = ['client_uuid' => $in['client_uuid'], 'status' => 'synced', 'sale_id' => $id, 'sale_no' => $s['sale_no'],
                    'client_ref' => $s['client_ref'], 'total' => Money::toPesewas((string) $s['total'])];
            } catch (ApiException $e) {
                $results[] = ['client_uuid' => $uuid, 'status' => 'rejected', 'code' => $e->errorCode, 'message' => $e->getMessage(),
                    'errors' => $e->errors,
                    // Validation problems will never succeed on retry; server errors may.
                    'retry' => !($e instanceof ValidationException || $e instanceof ForbiddenException || $e instanceof NotFoundException || $e instanceof UnprocessableException)];
            }
        }
        $synced = count(array_filter($results, static fn ($r) => $r['status'] !== 'rejected'));
        if ($synced > 0) {
            AuditService::log($ctx, 'sync.sales', 'device', $ctx->deviceId, null, ['received' => count($list), 'accepted' => $synced]);
        }
        if ($ctx->deviceId !== null) {
            DB::exec('UPDATE devices SET last_sync_at = :now WHERE id = :id AND shop_id = :s', ['now' => Clock::now(), 'id' => $ctx->deviceId, 's' => $ctx->shopId()]);
        }
        return $this->ok(['results' => $results, 'accepted' => $synced, 'rejected' => count($results) - $synced, 'server_time' => Clock::iso(Clock::now())],
            $synced . ' of ' . count($list) . ' sales synced');
    }

    public function manifest(Request $req): Response
    {
        $t = $this->tenant($req);
        $uuids = $req->json()['client_uuids'] ?? [];
        if (!is_array($uuids) || count($uuids) > 500) {
            throw ValidationException::field('client_uuids', 'Send up to 500 ids.');
        }
        $uuids = array_values(array_filter(array_map('strval', $uuids), [Uuid::class, 'isValid']));
        $known = [];
        if ($uuids) {
            [$in, $params] = DB::inList($uuids, 'u');
            foreach ($t->all("SELECT client_uuid, id, sale_no FROM sales WHERE shop_id = :shop_id AND client_uuid IN $in", $params) as $r) {
                $known[$r['client_uuid']] = ['sale_id' => (int) $r['id'], 'sale_no' => $r['sale_no']];
            }
        }
        return $this->ok(['known' => $known, 'missing' => array_values(array_diff($uuids, array_keys($known))), 'server_time' => Clock::iso(Clock::now())]);
    }
}
