<?php
/**
 * Offline catalogue delta for tills (spec 8): ?since_version=N returns products changed after N
 * (removed ones as ids), plus categories and tax config. ETag = shop catalog_version + location.
 */

declare(strict_types=1);

final class CatalogController extends Controller
{
    public function delta(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $since = max(0, (int) ($req->queryInt('since_version') ?? 0));
        $version = (int) DB::value('SELECT catalog_version FROM shops WHERE id = :s', ['s' => $t->shopId]);
        $locationId = $ctx->isPosGrant() ? $ctx->pinnedLocationId : $req->queryInt('location_id');
        if ($locationId !== null) {
            $ctx->requireLocation($locationId);
        }
        $etag = '"cat-' . $version . '-' . ($locationId ?? 0) . '-' . $since . '"';
        if ($req->header('If-None-Match') === $etag) {
            return Response::json(null, 304, 'Not modified')->withHeader('ETag', $etag);
        }
        $params = ['v' => $since];
        $stockSel = 'NULL stock_qty, NULL stock_reorder';
        $join = '';
        if ($locationId !== null) {
            $join = 'LEFT JOIN product_stock ps ON ps.shop_id = p.shop_id AND ps.product_id = p.id AND ps.location_id = :l';
            $stockSel = 'ps.qty stock_qty, ps.reorder_level stock_reorder';
            $params['l'] = $locationId;
        }
        $rows = $t->all("SELECT p.*, c.name category_name, $stockSel FROM products p LEFT JOIN categories c ON c.id = p.category_id $join
                          WHERE p.shop_id = :shop_id AND p.catalog_version > :v ORDER BY p.id LIMIT 20000", $params);
        $upserts = [];
        $removed = [];
        foreach ($rows as $p) {
            if ($p['deleted_at'] !== null || $p['status'] !== 'active') {
                $removed[] = (int) $p['id'];
                continue;
            }
            $upserts[] = ProductService::present($t, $p);
        }
        $data = [
            'catalog_version' => $version,
            'since_version'   => $since,
            'full'            => $since === 0,
            'location_id'     => $locationId,
            'products'        => Redactor::stripCost($upserts),
            'removed_ids'     => $removed,
            'categories'      => array_map(static fn (array $c): array => ['id' => (int) $c['id'], 'name' => $c['name'], 'parent_id' => $c['parent_id'] !== null ? (int) $c['parent_id'] : null],
                $t->all('SELECT id, name, parent_id FROM categories WHERE shop_id = :shop_id AND deleted_at IS NULL ORDER BY sort_order, name')),
            'tax'             => $this->taxConfig($t),
        ];
        return $this->ok($data)->withHeader('ETag', $etag);
    }

    private function taxConfig(TenantRepository $t): array
    {
        $components = array_map(static fn (array $c): array => [
            'id' => (int) $c['id'], 'code' => $c['code'], 'name' => $c['name'], 'rate' => $c['rate'],
            'calc_base' => $c['calc_base'], 'compound_on_id' => $c['compound_on_id'] !== null ? (int) $c['compound_on_id'] : null, 'sort_order' => (int) $c['sort_order'],
        ], $t->all('SELECT * FROM tax_components WHERE shop_id = :shop_id AND is_active = 1 AND deleted_at IS NULL ORDER BY sort_order, id'));
        $classes = [];
        foreach ($t->all('SELECT * FROM tax_classes WHERE shop_id = :shop_id AND deleted_at IS NULL ORDER BY id') as $tc) {
            $classes[] = [
                'id' => (int) $tc['id'], 'code' => $tc['code'], 'name' => $tc['name'], 'treatment' => $tc['treatment'], 'is_default' => (bool) $tc['is_default'],
                'component_ids' => array_map('intval', $t->column('SELECT tax_component_id FROM tax_class_components WHERE shop_id = :shop_id AND tax_class_id = :c', ['c' => (int) $tc['id']])),
            ];
        }
        return ['prices_include_tax' => Settings::bool($t->shopId, 'prices_include_tax'), 'components' => $components, 'classes' => $classes];
    }
}
