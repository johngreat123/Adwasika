<?php
/**
 * Products, prices and barcodes (spec 5.3). Every price / barcode / tax / status change bumps
 * shops.catalog_version and stamps the product with it, so tills fetch only what changed.
 * Money in → cedis strings ("45.00"); money out → integer pesewas.
 */

declare(strict_types=1);

final class ProductService
{
    public const FIELDS = [
        'name'                  => 'string|min:2|max:150',
        'category_id'           => 'nullable|id',
        'unit'                  => 'string|max:16|in:pcs,kg,g,l,ml,carton,pack,box,bag,dozen,crate,bottle,tin,sachet,roll,pair,set,m',
        'is_weighed'            => 'boolean',
        'plu_code'              => 'nullable|string|max:8|regex:/^\d{1,8}$/',
        'buy_price'             => 'money',
        'sell_price'            => 'money',
        'tax_class_id'          => 'id',
        'description'           => 'nullable|string|max:2000',
        'status'                => 'string|in:active,inactive',
        'allow_discount'        => 'boolean',
        'default_reorder_level' => 'qty',
    ];

    public static function bumpCatalog(TenantRepository $t): int
    {
        DB::exec('UPDATE shops SET catalog_version = catalog_version + 1 WHERE id = :s', ['s' => $t->shopId]);
        return (int) DB::value('SELECT catalog_version FROM shops WHERE id = :s', ['s' => $t->shopId]);
    }

    public static function present(TenantRepository $t, array $p, ?array $locationIds = null, bool $perLocation = false): array
    {
        $id = (int) $p['id'];
        $out = [
            'id'                    => $id,
            'sku'                   => $p['sku'],
            'barcode'               => $p['barcode'],
            'name'                  => $p['name'],
            'category_id'           => $p['category_id'] !== null ? (int) $p['category_id'] : null,
            'category'              => $p['category_name'] ?? ($p['category_id'] !== null ? $t->value('SELECT name FROM categories WHERE shop_id = :shop_id AND id = :id', ['id' => (int) $p['category_id']]) : null),
            'unit'                  => $p['unit'],
            'is_weighed'            => (bool) $p['is_weighed'],
            'plu_code'              => $p['plu_code'],
            'buy_price'             => Money::toPesewas((string) $p['buy_price']),
            'sell_price'            => Money::toPesewas((string) $p['sell_price']),
            'tax_class_id'          => (int) $p['tax_class_id'],
            'description'           => $p['description'],
            'status'                => $p['status'],
            'allow_discount'        => (bool) $p['allow_discount'],
            'default_reorder_level' => Money::milliToQty(Money::qtyToMilli((string) $p['default_reorder_level'])),
            'image_url'             => $p['image_path'],
            'catalog_version'       => (int) $p['catalog_version'],
            'row_version'           => (int) $p['row_version'],
            'updated_at'            => Clock::iso($p['updated_at'] ?? $p['created_at']),
        ];
        if (array_key_exists('stock_qty', $p)) {
            $out['stock'] = Money::milliToQty(Money::qtyToMilli((string) ($p['stock_qty'] ?? '0')));
            $out['reorder_level'] = Money::milliToQty(Money::qtyToMilli((string) ($p['stock_reorder'] ?? $p['default_reorder_level'])));
            $out['stock_status'] = self::stockStatus(Money::qtyToMilli((string) ($p['stock_qty'] ?? '0')), Money::qtyToMilli((string) ($p['stock_reorder'] ?? $p['default_reorder_level'])));
        }
        if ($perLocation) {
            $params = ['p' => $id];
            $filter = '';
            if ($locationIds !== null) {
                [$in, $lp] = DB::inList($locationIds ?: [0], 'lx');
                $filter = " AND l.id IN $in";
                $params += $lp;
            }
            $out['locations'] = array_map(static fn (array $r): array => [
                'location_id' => (int) $r['id'], 'name' => $r['name'], 'code' => $r['code'], 'type' => $r['type'],
                'qty' => Money::milliToQty(Money::qtyToMilli((string) ($r['qty'] ?? '0'))),
                'reorder_level' => Money::milliToQty(Money::qtyToMilli((string) ($r['reorder_level'] ?? $p['default_reorder_level']))),
                'status' => self::stockStatus(Money::qtyToMilli((string) ($r['qty'] ?? '0')), Money::qtyToMilli((string) ($r['reorder_level'] ?? $p['default_reorder_level']))),
            ], $t->all("SELECT l.id, l.name, l.code, l.type, ps.qty, ps.reorder_level FROM locations l
                          LEFT JOIN product_stock ps ON ps.location_id = l.id AND ps.product_id = :p AND ps.shop_id = l.shop_id
                         WHERE l.shop_id = :shop_id AND l.deleted_at IS NULL AND l.is_active = 1$filter
                         ORDER BY FIELD(l.type,'main_warehouse','branch','branch_warehouse'), l.name", $params));
        }
        return $out;
    }

    public static function stockStatus(int $qtyMilli, int $reorderMilli): string
    {
        if ($qtyMilli <= 0) {
            return 'out';
        }
        return $reorderMilli > 0 && $qtyMilli <= $reorderMilli ? 'low' : 'in_stock';
    }

    private static function assertRefs(TenantRepository $t, array $in): void
    {
        if (!empty($in['category_id']) && $t->find('categories', (int) $in['category_id']) === null) {
            throw ValidationException::field('category_id', 'Pick a category from this shop.');
        }
        if (!empty($in['tax_class_id']) && $t->find('tax_classes', (int) $in['tax_class_id']) === null) {
            throw ValidationException::field('tax_class_id', 'Pick a tax class from this shop.');
        }
    }

    private static function uniqueGuard(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (PDOException $e) {
            if (DB::isDuplicateKey($e, 'uq_products_barcode')) {
                throw new ConflictException('Another product already uses this barcode.', 'BARCODE_TAKEN');
            }
            if (DB::isDuplicateKey($e, 'uq_products_sku')) {
                throw new ConflictException('Another product already uses this SKU.', 'SKU_TAKEN');
            }
            if (DB::isDuplicateKey($e, 'uq_products_plu')) {
                throw new ConflictException('Another product already uses this PLU code.', 'PLU_TAKEN');
            }
            throw $e;
        }
    }

    public static function create(AuthContext $ctx, array $in, string $source = 'manual'): array
    {
        $t = $ctx->tenant();
        self::assertRefs($t, $in);
        if ($in['barcode'] !== null && !$ctx->can('barcode.change')) {
            throw new ForbiddenException('Only owners and shop admins can set a custom barcode. Leave it empty to use the SKU.', 'BARCODE_RESTRICTED');
        }
        $taxClass = $in['tax_class_id'] ?? (int) $t->value('SELECT id FROM tax_classes WHERE shop_id = :shop_id AND is_default = 1 AND deleted_at IS NULL LIMIT 1');
        if (!$taxClass) {
            throw ValidationException::field('tax_class_id', 'Pick a tax class.');
        }
        return DB::transaction(static function () use ($ctx, $t, $in, $taxClass, $source): array {
            $sku = $in['sku'] ?? SequenceService::nextSku($ctx->shopId);
            $version = self::bumpCatalog($t);
            $id = self::uniqueGuard(static fn (): int => $t->insert('products', [
                'sku' => $sku, 'barcode' => $in['barcode'] ?? $sku, 'name' => $in['name'], 'category_id' => $in['category_id'],
                'unit' => $in['unit'] ?? 'pcs', 'is_weighed' => !empty($in['is_weighed']) ? 1 : 0, 'plu_code' => $in['plu_code'],
                'buy_price' => $in['buy_price'] ?? '0.00', 'sell_price' => $in['sell_price'], 'tax_class_id' => $taxClass,
                'description' => $in['description'], 'status' => $in['status'] ?? 'active',
                'allow_discount' => ($in['allow_discount'] ?? true) ? 1 : 0, 'default_reorder_level' => $in['default_reorder_level'] ?? '0.000',
                'catalog_version' => $version, 'created_by' => $ctx->userId, 'updated_by' => $ctx->userId,
            ]));
            $t->insert('price_history', [
                'product_id' => $id, 'old_buy' => null, 'new_buy' => $in['buy_price'] ?? '0.00', 'old_sell' => null, 'new_sell' => $in['sell_price'],
                'source' => $source, 'reason' => 'Product created', 'changed_by' => $ctx->userId,
            ]);
            $opening = [];
            foreach ($in['opening_stock'] ?? [] as $o) {
                $ctx->requireLocation((int) $o['location_id']);
                $opening[] = ['product_id' => $id, 'location_id' => (int) $o['location_id'], 'qty_milli' => Money::qtyToMilli($o['qty']),
                              'unit_cost' => Money::toPesewas($in['buy_price'] ?? '0.00')];
            }
            if ($opening) {
                StockService::move($ctx->shopId, $opening, 'opening', 'opening', $id, $ctx->userId, $ctx->deviceId, 'Opening stock');
            }
            AuditService::log($ctx, 'product.created', 'product', $id, null,
                ['sku' => $sku, 'name' => $in['name'], 'sell_price' => $in['sell_price'], 'buy_price' => $in['buy_price'] ?? '0.00', 'opening_lines' => count($opening)]);
            return self::present($t, $t->findOrFail('products', $id), $ctx->locationIds(), true);
        });
    }

    public static function update(AuthContext $ctx, int $id, array $in, ?int $version): array
    {
        $t = $ctx->tenant();
        $p = $t->findOrFail('products', $id, 'Product');
        self::assertRefs($t, $in);
        $priceKeys = ['buy_price', 'sell_price'];
        $touchesPrice = array_intersect_key($in, array_flip($priceKeys)) !== [];
        $touchesOther = array_diff_key($in, array_flip(array_merge($priceKeys, ['reason']))) !== [];
        if ($touchesOther) {
            $ctx->require('product.edit');
        }
        if ($touchesPrice) {
            $ctx->require('price.edit');
            if (isset($in['buy_price']) && !$ctx->can('cost.view')) {
                throw new ForbiddenException('You cannot change the cost price.', 'COST_RESTRICTED');
            }
        }
        $reason = $in['reason'] ?? null;
        unset($in['reason']);
        return DB::transaction(static function () use ($ctx, $t, $id, $in, $version, $p, $reason): array {
            $data = $in;
            if (isset($data['is_weighed'])) {
                $data['is_weighed'] = $data['is_weighed'] ? 1 : 0;
            }
            if (isset($data['allow_discount'])) {
                $data['allow_discount'] = $data['allow_discount'] ? 1 : 0;
            }
            foreach (['name', 'unit', 'sell_price', 'buy_price', 'tax_class_id', 'status', 'default_reorder_level'] as $k) {
                if (array_key_exists($k, $data) && $data[$k] === null) {
                    unset($data[$k]);
                }
            }
            $catalogKeys = ['name', 'sell_price', 'tax_class_id', 'status', 'category_id', 'unit', 'is_weighed', 'plu_code', 'allow_discount', 'description'];
            if (array_intersect_key($data, array_flip($catalogKeys)) !== []) {
                $data['catalog_version'] = self::bumpCatalog($t);
            }
            $data['updated_by'] = $ctx->userId;
            self::uniqueGuard(static fn () => $t->updateVersioned('products', $id, $data, $version));
            $new = $t->findOrFail('products', $id);
            $buyChanged = Money::toPesewas((string) $new['buy_price']) !== Money::toPesewas((string) $p['buy_price']);
            $sellChanged = Money::toPesewas((string) $new['sell_price']) !== Money::toPesewas((string) $p['sell_price']);
            if ($buyChanged || $sellChanged) {
                $t->insert('price_history', [
                    'product_id' => $id, 'old_buy' => $p['buy_price'], 'new_buy' => $new['buy_price'],
                    'old_sell' => $p['sell_price'], 'new_sell' => $new['sell_price'], 'source' => 'manual', 'reason' => $reason, 'changed_by' => $ctx->userId,
                ]);
            }
            AuditService::log($ctx, $buyChanged || $sellChanged ? 'product.price_changed' : 'product.updated', 'product', $id, $p, $new, $reason);
            return self::present($t, $new, $ctx->locationIds(), true);
        });
    }

    public static function changeBarcode(AuthContext $ctx, int $id, ?string $barcode, ?string $reason): array
    {
        $t = $ctx->tenant();
        $p = $t->findOrFail('products', $id, 'Product');
        $barcode ??= $p['sku'];
        if ($barcode === $p['barcode']) {
            throw ValidationException::field('barcode', 'That is already the barcode.');
        }
        return DB::transaction(static function () use ($ctx, $t, $id, $p, $barcode, $reason): array {
            $version = self::bumpCatalog($t);
            self::uniqueGuard(static fn () => $t->updateVersioned('products', $id, ['barcode' => $barcode, 'catalog_version' => $version, 'updated_by' => $ctx->userId], null));
            $t->insert('barcode_history', ['product_id' => $id, 'old_barcode' => $p['barcode'], 'new_barcode' => $barcode, 'reason' => $reason, 'changed_by' => $ctx->userIdOrFail()]);
            AuditService::log($ctx, 'product.barcode_changed', 'product', $id, ['barcode' => $p['barcode']], ['barcode' => $barcode], $reason);
            return self::present($t, $t->findOrFail('products', $id), $ctx->locationIds(), true);
        });
    }

    public static function delete(AuthContext $ctx, int $id): void
    {
        $t = $ctx->tenant();
        $p = $t->findOrFail('products', $id, 'Product');
        $units = (string) $t->value('SELECT COALESCE(SUM(ABS(qty)),0) FROM product_stock WHERE shop_id = :shop_id AND product_id = :p', ['p' => $id]);
        if (Money::qtyToMilli($units) !== 0) {
            throw new ConflictException('This product still has stock. Adjust it to zero first, or mark it inactive instead.', 'PRODUCT_HAS_STOCK');
        }
        DB::transaction(static function () use ($ctx, $t, $id, $p): void {
            $version = self::bumpCatalog($t);
            $t->exec('UPDATE products SET deleted_at = :n, status = \'inactive\', barcode = NULL, plu_code = NULL, catalog_version = :v, row_version = row_version + 1
                       WHERE shop_id = :shop_id AND id = :id', ['n' => Clock::now(), 'v' => $version, 'id' => $id]);
            if ($p['barcode'] !== null) {
                $t->insert('barcode_history', ['product_id' => $id, 'old_barcode' => $p['barcode'], 'new_barcode' => null, 'reason' => 'Product deleted', 'changed_by' => $ctx->userIdOrFail()]);
            }
            AuditService::log($ctx, 'product.deleted', 'product', $id, ['sku' => $p['sku'], 'name' => $p['name']], null);
        });
    }
}
