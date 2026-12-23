<?php
/** Product catalogue. Cost fields are stripped for callers without cost.view. */

declare(strict_types=1);

final class ProductController extends Controller
{
    /** Builds the stock join for ?location_id (one location) or the caller's locations (sum). */
    private function stockJoin(Request $req, array &$params): string
    {
        $ctx = $this->ctx($req);
        $lid = $req->queryInt('location_id') ?? ($ctx->isPosGrant() ? $ctx->pinnedLocationId : null);
        if ($lid !== null) {
            $ctx->requireLocation($lid);
            $params['sl'] = $lid;
            return 'LEFT JOIN (SELECT product_id, qty stock_qty, reorder_level stock_reorder FROM product_stock WHERE shop_id = :shop_id AND location_id = :sl) st ON st.product_id = p.id';
        }
        [$frag, $lp] = $ctx->locationFilter('location_id', 'sj');
        $params += $lp;
        return "LEFT JOIN (SELECT product_id, SUM(qty) stock_qty, SUM(reorder_level) stock_reorder FROM product_stock WHERE shop_id = :shop_id AND $frag GROUP BY product_id) st ON st.product_id = p.id";
    }

    public function index(Request $req): Response
    {
        $t = $this->tenant($req);
        $pg = Paginator::fromRequest($req, ['name' => 'p.name', 'sku' => 'p.sku', 'sell_price' => 'p.sell_price', 'stock' => 'stock_qty',
            'created_at' => 'p.created_at', 'updated_at' => 'p.updated_at'], 'name', 200);
        $params = [];
        $join = $this->stockJoin($req, $params);
        $where = "FROM products p LEFT JOIN categories c ON c.id = p.category_id $join WHERE p.shop_id = :shop_id AND p.deleted_at IS NULL";
        if (($like = $pg->like()) !== null) {
            $where .= ' AND (p.name LIKE :q OR p.sku LIKE :q2 OR p.barcode LIKE :q3)';
            $params += ['q' => $like, 'q2' => $like, 'q3' => $like];
        }
        if ($cid = $req->queryInt('category_id')) {
            $where .= ' AND p.category_id = :cid';
            $params['cid'] = $cid;
        }
        $status = $req->query('status', 'active');
        if (in_array($status, ['active', 'inactive'], true)) {
            $where .= ' AND p.status = :st';
            $params['st'] = $status;
        }
        $stockFilter = $req->query('stock');
        if ($stockFilter === 'low') {
            $where .= ' AND COALESCE(st.stock_qty,0) > 0 AND COALESCE(st.stock_qty,0) <= COALESCE(st.stock_reorder, p.default_reorder_level)';
        } elseif ($stockFilter === 'out') {
            $where .= ' AND COALESCE(st.stock_qty,0) <= 0';
        } elseif ($stockFilter === 'in') {
            $where .= ' AND COALESCE(st.stock_qty,0) > 0';
        }
        [$rows, $total] = $pg->run($t, 'p.*, c.name category_name, st.stock_qty, st.stock_reorder', $where, $params);
        $data = array_map(fn (array $p): array => ProductService::present($t, $p), $rows);
        return $pg->response($this->redact($req, $data), $total, ['catalog_version' => (int) DB::value('SELECT catalog_version FROM shops WHERE id = :s', ['s' => $t->shopId])]);
    }

    /** Scanner / search lookup: exact barcode, SKU or PLU first; then name search (POS). */
    public function lookup(Request $req): Response
    {
        $t = $this->tenant($req);
        $code = trim((string) $req->query('barcode', ''));
        $q = trim((string) $req->query('q', ''));
        $params = [];
        $join = $this->stockJoin($req, $params);
        $base = "SELECT p.*, c.name category_name, st.stock_qty, st.stock_reorder FROM products p LEFT JOIN categories c ON c.id = p.category_id $join
                  WHERE p.shop_id = :shop_id AND p.deleted_at IS NULL AND p.status = 'active'";
        if ($code !== '') {
            $row = $t->one("$base AND (p.barcode = :b OR p.sku = :b2 OR p.plu_code = :b3) LIMIT 1", $params + ['b' => $code, 'b2' => $code, 'b3' => $code]);
            if ($row === null) {
                $old = $t->one('SELECT product_id FROM barcode_history WHERE shop_id = :shop_id AND old_barcode = :b ORDER BY id DESC LIMIT 1', ['b' => $code]);
                throw new NotFoundException($old ? 'This barcode was replaced. Scan the new label or search by name.' : 'No product with this barcode.',
                    $old ? 'BARCODE_RETIRED' : 'PRODUCT_NOT_FOUND');
            }
            return $this->ok($this->redact($req, ProductService::present($t, $row)));
        }
        if (mb_strlen($q) < 2) {
            throw ValidationException::field('q', 'Type at least 2 characters or scan a barcode.');
        }
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $rows = $t->all("$base AND (p.name LIKE :q OR p.sku LIKE :q2 OR p.barcode LIKE :q3) ORDER BY p.name LIMIT 20", $params + ['q' => $like, 'q2' => $like, 'q3' => $like]);
        return $this->ok($this->redact($req, array_map(fn (array $p): array => ProductService::present($t, $p), $rows)));
    }

    public function show(Request $req): Response
    {
        $t = $this->tenant($req);
        $p = $t->findOrFail('products', $req->paramInt('id'), 'Product');
        $out = ProductService::present($t, $p, $this->ctx($req)->locationIds(), true);
        $out['variants'] = $p['parent_id'] === null ? ProductService::variantsOf($t, (int) $p['id']) : [];
        return $this->ok($this->redact($req, $out));
    }

    public function store(Request $req): Response
    {
        $rules = array_map(static fn (string $r): string => 'nullable|' . $r, ProductService::FIELDS);
        $rules['name'] = 'required|' . ProductService::FIELDS['name'];
        $rules['sell_price'] = 'required|money';
        $rules['sku'] = 'nullable|string|max:40|regex:/^[A-Za-z0-9._-]{2,40}$/';
        $rules['barcode'] = 'nullable|string|max:64|regex:/^[A-Za-z0-9._-]{3,64}$/';
        $rules['opening_stock'] = 'nullable|list|max:50';
        $in = $this->validate($req, $rules);
        if ($in['opening_stock']) {
            $in['opening_stock'] = Validator::each($in['opening_stock'], ['location_id' => 'required|id', 'qty' => 'required|qty|positive'], 'opening_stock');
        }
        if ($in['sku'] !== null && !$this->ctx($req)->can('barcode.change')) {
            throw new ForbiddenException('Only owners and shop admins can choose a custom SKU.', 'SKU_RESTRICTED');
        }
        $data = ProductService::create($this->ctx($req), $in);
        return $this->created($req, $this->redact($req, $data), 'product', $data['id'], 'Product created');
    }

    public function update(Request $req): Response
    {
        $rules = array_map(static fn (string $r): string => 'sometimes|' . $r, ProductService::FIELDS);
        $rules['reason'] = 'sometimes|nullable|string|max:255';
        $in = $this->validate($req, $rules);
        $data = ProductService::update($this->ctx($req), $req->paramInt('id'), $in, $req->ifMatchVersion());
        return $this->ok($this->redact($req, $data), 'Product saved');
    }

    /** POST /products/{id}/variants { options: {field_key: [values]}, sell_price?, buy_price? } */
    public function variants(Request $req): Response
    {
        $in = $this->validate($req, ['options' => 'required|array', 'sell_price' => 'nullable|money', 'buy_price' => 'nullable|money']);
        $ctx = $this->ctx($req);
        if ($in['buy_price'] !== null && !$ctx->can('cost.view')) {
            throw new ForbiddenException('You cannot set the cost price.', 'COST_RESTRICTED');
        }
        $r = DB::transaction(static fn (): array => ProductService::createVariants($ctx, $req->paramInt('id'), $in['options'], $in['sell_price'], $in['buy_price']));
        $r['created'] = $this->redact($req, $r['created']);
        $n = count($r['created']);
        return $this->ok($r, $n === 1 ? '1 variant added' : "$n variants added");
    }

    public function destroy(Request $req): Response
    {
        ProductService::delete($this->ctx($req), $req->paramInt('id'));
        return $this->ok(null, 'Product deleted');
    }

    public function uploadImage(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $id = $req->paramInt('id');
        $p = $t->findOrFail('products', $id, 'Product');
        $file = $req->file('image') ?? $req->file('file');
        if ($file === null) {
            throw ValidationException::field('image', 'Choose an image to upload.');
        }
        $url = Uploader::publicImage($file, $ctx->shopId, 'products');
        DB::transaction(static function () use ($ctx, $t, $id, $url, $p): void {
            $t->exec('UPDATE products SET image_path = :u, catalog_version = :v, row_version = row_version + 1 WHERE shop_id = :shop_id AND id = :id',
                ['u' => $url, 'v' => ProductService::bumpCatalog($t), 'id' => $id]);
            AuditService::log($ctx, 'product.image_changed', 'product', $id, ['image' => $p['image_path']], ['image' => $url]);
        });
        Uploader::deletePublic($p['image_path']);
        return $this->ok(['image_url' => $url], 'Image saved');
    }

    public function deleteImage(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $id = $req->paramInt('id');
        $p = $t->findOrFail('products', $id, 'Product');
        DB::transaction(static function () use ($ctx, $t, $id, $p): void {
            $t->exec('UPDATE products SET image_path = NULL, catalog_version = :v, row_version = row_version + 1 WHERE shop_id = :shop_id AND id = :id',
                ['v' => ProductService::bumpCatalog($t), 'id' => $id]);
            AuditService::log($ctx, 'product.image_removed', 'product', $id, ['image' => $p['image_path']], null);
        });
        Uploader::deletePublic($p['image_path']);
        return $this->ok(null, 'Image removed');
    }

    public function priceHistory(Request $req): Response
    {
        $t = $this->tenant($req);
        $id = $req->paramInt('id');
        $t->findOrFail('products', $id, 'Product', true);
        $rows = $t->all('SELECT h.*, u.name changed_by_name FROM price_history h LEFT JOIN users u ON u.id = h.changed_by
                          WHERE h.shop_id = :shop_id AND h.product_id = :p ORDER BY h.id DESC LIMIT 200', ['p' => $id]);
        $data = array_map(static fn (array $h): array => [
            'id' => (int) $h['id'],
            'old_buy' => $h['old_buy'] !== null ? Money::toPesewas((string) $h['old_buy']) : null,
            'new_buy' => $h['new_buy'] !== null ? Money::toPesewas((string) $h['new_buy']) : null,
            'old_sell' => $h['old_sell'] !== null ? Money::toPesewas((string) $h['old_sell']) : null,
            'new_sell' => $h['new_sell'] !== null ? Money::toPesewas((string) $h['new_sell']) : null,
            'source' => $h['source'], 'reason' => $h['reason'], 'changed_by' => $h['changed_by_name'], 'changed_at' => Clock::iso($h['changed_at']),
        ], $rows);
        return $this->ok($this->redact($req, $data));
    }

    /**
     * Bulk import (JSON rows; the web app parses the CSV). Rows match on SKU: existing products are
     * updated, new ones created. All-or-nothing: one bad row rejects the whole file with row errors.
     */
    public function import(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $in = $this->validate($req, ['rows' => 'required|list|min:1|max:2000']);
        $rows = Validator::each($in['rows'], [
            'sku'           => 'nullable|string|max:40|regex:/^[A-Za-z0-9._-]{2,40}$/',
            'barcode'       => 'nullable|string|max:64|regex:/^[A-Za-z0-9._-]{3,64}$/',
            'name'          => 'required|string|min:2|max:150',
            'category'      => 'nullable|string|max:100',
            'unit'          => 'nullable|' . ProductService::FIELDS['unit'],
            'buy_price'     => 'nullable|money',
            'sell_price'    => 'required|money',
            'tax_class'     => 'nullable|string|max:24',
            'reorder_level' => 'nullable|qty',
        ], 'rows');
        $result = DB::transaction(static function () use ($ctx, $t, $rows): array {
            $created = 0;
            $updated = 0;
            $cats = [];
            foreach ($t->all('SELECT id, name FROM categories WHERE shop_id = :shop_id AND deleted_at IS NULL') as $c) {
                $cats[mb_strtolower($c['name'])] = (int) $c['id'];
            }
            $taxes = [];
            foreach ($t->all('SELECT id, code FROM tax_classes WHERE shop_id = :shop_id AND deleted_at IS NULL') as $tc) {
                $taxes[strtolower($tc['code'])] = (int) $tc['id'];
            }
            foreach ($rows as $i => $r) {
                $catId = null;
                if ($r['category'] !== null) {
                    $key = mb_strtolower($r['category']);
                    $catId = $cats[$key] ??= $t->insert('categories', ['name' => $r['category']]);
                }
                $taxId = null;
                if ($r['tax_class'] !== null) {
                    $taxId = $taxes[strtolower($r['tax_class'])] ?? throw ValidationException::field("rows.$i.tax_class", 'Unknown tax class code.');
                }
                $existing = $r['sku'] !== null ? $t->one('SELECT * FROM products WHERE shop_id = :shop_id AND sku = :s AND deleted_at IS NULL', ['s' => $r['sku']]) : null;
                $fields = array_filter([
                    'name' => $r['name'], 'category_id' => $catId, 'unit' => $r['unit'], 'buy_price' => $r['buy_price'],
                    'sell_price' => $r['sell_price'], 'tax_class_id' => $taxId, 'default_reorder_level' => $r['reorder_level'],
                ], static fn ($v) => $v !== null);
                if ($existing) {
                    if ($r['barcode'] !== null && $r['barcode'] !== $existing['barcode']) {
                        throw ValidationException::field("rows.$i.barcode", 'Change barcodes one at a time from the product page.');
                    }
                    ProductService::update($ctx, (int) $existing['id'], $fields + ['reason' => 'Import'], null);
                    $updated++;
                } else {
                    ProductService::create($ctx, $fields + ['sku' => $r['sku'], 'barcode' => $r['barcode'], 'category_id' => $catId, 'plu_code' => null,
                        'description' => null, 'opening_stock' => [], 'tax_class_id' => $taxId], 'import');
                    $created++;
                }
            }
            AuditService::log($ctx, 'product.imported', 'product', null, null, ['created' => $created, 'updated' => $updated]);
            return ['created' => $created, 'updated' => $updated];
        });
        return $this->ok($result, "Import finished: {$result['created']} created, {$result['updated']} updated");
    }
}
