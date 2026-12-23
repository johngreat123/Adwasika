<?php
/** Custom barcodes (owners / shop admins, step-up) and label sheets. */

declare(strict_types=1);

final class BarcodeController extends Controller
{
    public function change(Request $req): Response
    {
        $in = $this->validate($req, [
            'barcode' => 'nullable|string|max:64|regex:/^[A-Za-z0-9._-]{3,64}$/',
            'reason'  => 'required|string|min:3|max:255',
        ]);
        return $this->ok(ProductService::changeBarcode($this->ctx($req), $req->paramInt('id'), $in['barcode'], $in['reason']),
            'Barcode changed. The old barcode no longer scans.');
    }

    public function history(Request $req): Response
    {
        $t = $this->tenant($req);
        $id = $req->paramInt('id');
        $t->findOrFail('products', $id, 'Product', true);
        $rows = $t->all('SELECT h.*, u.name by_name FROM barcode_history h LEFT JOIN users u ON u.id = h.changed_by
                          WHERE h.shop_id = :shop_id AND h.product_id = :p ORDER BY h.id DESC LIMIT 100', ['p' => $id]);
        return $this->ok(array_map(static fn (array $h): array => [
            'id' => (int) $h['id'], 'old_barcode' => $h['old_barcode'], 'new_barcode' => $h['new_barcode'],
            'reason' => $h['reason'], 'changed_by' => $h['by_name'], 'changed_at' => Clock::iso($h['changed_at']),
        ], $rows));
    }

    /** Label data for the sheet renderer (JsBarcode CODE128 in the browser). */
    public function labels(Request $req): Response
    {
        $t = $this->tenant($req);
        $in = $this->validate($req, ['items' => 'required|list|min:1|max:200', 'size' => 'nullable|string|in:50x30,40x25,a4_3x8,a4_4x10']);
        $items = Validator::each($in['items'], ['product_id' => 'required|id', 'copies' => 'required|integer|min:1|max:500'], 'items');
        $total = array_sum(array_column($items, 'copies'));
        if ($total > 2000) {
            throw ValidationException::field('items', 'At most 2000 labels per sheet run.');
        }
        $shop = DB::one('SELECT name, logo_path, currency FROM shops WHERE id = :s', ['s' => $t->shopId]);
        $labels = [];
        foreach ($items as $it) {
            $p = $t->one('SELECT p.sku, p.barcode, p.name, p.sell_price, p.unit, c.name category FROM products p LEFT JOIN categories c ON c.id = p.category_id
                           WHERE p.shop_id = :shop_id AND p.id = :id AND p.deleted_at IS NULL', ['id' => $it['product_id']]);
            if ($p === null) {
                throw ValidationException::field('items', 'Product ' . $it['product_id'] . ' not found.');
            }
            $labels[] = [
                'product_id' => $it['product_id'], 'copies' => $it['copies'], 'sku' => $p['sku'], 'barcode' => $p['barcode'] ?? $p['sku'],
                'name' => $p['name'], 'category' => $p['category'], 'unit' => $p['unit'], 'price' => Money::toPesewas((string) $p['sell_price']),
            ];
        }
        return $this->ok(['size' => $in['size'] ?? '50x30', 'shop' => ['name' => $shop['name'], 'logo_url' => $shop['logo_path'], 'currency' => $shop['currency']],
            'labels' => $labels, 'total' => $total]);
    }
}
