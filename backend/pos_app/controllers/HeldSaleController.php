<?php
/**
 * Parked carts (hold / resume). Prices are re-checked at checkout, so a held cart stores
 * product ids, quantities and discounts only.
 */

declare(strict_types=1);

final class HeldSaleController extends Controller
{
    private static function present(TenantRepository $t, array $h): array
    {
        return [
            'id' => (int) $h['id'], 'location_id' => (int) $h['location_id'], 'label' => $h['label'], 'status' => $h['status'],
            'customer_id' => $h['customer_id'] !== null ? (int) $h['customer_id'] : null,
            'customer' => $h['customer_id'] !== null ? $t->value('SELECT name FROM customers WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $h['customer_id']]) : null,
            'user' => $t->value('SELECT name FROM users WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $h['user_id']]),
            'cart' => Json::decode((string) $h['cart']), 'item_count' => (int) $h['item_count'],
            'total_preview' => Money::toPesewas((string) $h['total_preview']), 'created_at' => Clock::iso($h['created_at']),
        ];
    }

    private function load(Request $req): array
    {
        $h = $this->tenant($req)->findOrFail('held_sales', $req->paramInt('id'), 'Held sale');
        $this->ctx($req)->requireLocation((int) $h['location_id']);
        return $h;
    }

    public function index(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $lid = $req->queryInt('location_id');
        if ($lid === null) {
            throw ValidationException::field('location_id', 'Choose the branch.');
        }
        $ctx->requireLocation($lid);
        $rows = $t->all("SELECT * FROM held_sales WHERE shop_id = :shop_id AND location_id = :l AND status = 'held' ORDER BY id DESC LIMIT 50", ['l' => $lid]);
        return $this->ok(array_map(static fn (array $h): array => self::present($t, $h), $rows));
    }

    public function store(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $in = $this->validate($req, ['location_id' => 'required|id', 'client_uuid' => 'required|uuid', 'label' => 'nullable|string|max:80',
            'customer_id' => 'nullable|id', 'items' => 'required|list|min:1|max:300', 'cart_discount' => 'nullable|array', 'total_preview' => 'nullable|money']);
        $items = Validator::each($in['items'], ['product_id' => 'required|id', 'qty' => 'required|qty|positive', 'unit_price' => 'nullable|money', 'discount' => 'nullable|array'], 'items');
        $id = DB::transaction(function () use ($ctx, $t, $in, $items): int {
            if (($e = $t->value('SELECT id FROM held_sales WHERE shop_id = :shop_id AND client_uuid = :u', ['u' => $in['client_uuid']])) !== null) {
                return (int) $e;
            }
            return $t->insert('held_sales', ['location_id' => $in['location_id'], 'device_id' => $ctx->deviceId, 'user_id' => $ctx->userIdOrFail(),
                'client_uuid' => $in['client_uuid'], 'label' => $in['label'], 'customer_id' => $in['customer_id'],
                'cart' => Json::encode(['items' => $items, 'cart_discount' => $in['cart_discount']]), 'item_count' => count($items),
                'total_preview' => $in['total_preview'] ?? '0.00']);
        });
        return $this->created($req, self::present($t, $t->findOrFail('held_sales', $id)), 'held_sale', $id, 'Sale parked');
    }

    public function resume(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $h = $this->load($req);
        $n = $t->exec("UPDATE held_sales SET status = 'resumed', resumed_by = :u, resumed_at = :now, row_version = row_version + 1
                        WHERE shop_id = :shop_id AND id = :id AND status = 'held'", ['u' => $ctx->userIdOrFail(), 'now' => Clock::now(), 'id' => (int) $h['id']]);
        if ($n !== 1) {
            throw new ConflictException('This parked sale was already resumed on another till.', 'ALREADY_RESUMED');
        }
        return $this->ok(self::present($t, $t->findOrFail('held_sales', (int) $h['id'])), 'Sale resumed');
    }

    public function discard(Request $req): Response
    {
        $t = $this->tenant($req);
        $h = $this->load($req);
        $t->exec("UPDATE held_sales SET status = 'discarded', row_version = row_version + 1 WHERE shop_id = :shop_id AND id = :id AND status = 'held'", ['id' => (int) $h['id']]);
        AuditService::log($this->ctx($req), 'pos.held_discarded', 'held_sale', (int) $h['id'], null, ['item_count' => (int) $h['item_count']]);
        return $this->ok(['id' => (int) $h['id'], 'status' => 'discarded'], 'Parked sale discarded');
    }
}
