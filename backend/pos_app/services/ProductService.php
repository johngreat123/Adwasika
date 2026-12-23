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
        'unit'                  => 'string|min:1|max:16',          // standard or shop-added unit (CatalogSetup::assertUnit)
        'is_weighed'            => 'boolean',
        'plu_code'              => 'nullable|string|max:8|regex:/^\d{1,8}$/',
        'buy_price'             => 'money',
        'sell_price'            => 'money',
        'tax_class_id'          => 'id',
        'description'           => 'nullable|string|max:2000',
        'status'                => 'string|in:active,inactive',
        'allow_discount'        => 'boolean',
        'default_reorder_level' => 'qty',
        'attributes'            => 'array',                       // the shop's own product fields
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
            'attributes'            => self::decodeAttributes($p['attributes'] ?? null),
            'parent_id'             => isset($p['parent_id']) ? (int) $p['parent_id'] : null,
            'variant_label'         => $p['variant_label'] ?? null,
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

    public static function decodeAttributes(mixed $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $a = is_array($raw) ? $raw : json_decode((string) $raw, true);
        return is_array($a) && $a !== [] ? $a : null;
    }

    /** Unit and product-field checks shared by create, update and import. */
    private static function assertShopFields(int $shopId, array &$in): void
    {
        if (isset($in['unit'])) {
            $in['unit'] = strtolower(trim((string) $in['unit']));
            CatalogSetup::assertUnit($shopId, $in['unit']);
        }
        if (array_key_exists('attributes', $in)) {
            $a = CatalogSetup::cleanAttributes($shopId, $in['attributes']);
            $in['attributes'] = $a === null ? null : Json::encode($a);
        }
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
        self::assertShopFields($ctx->shopId, $in);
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
                'attributes' => $in['attributes'] ?? null, 'parent_id' => $in['parent_id'] ?? null, 'variant_label' => $in['variant_label'] ?? null,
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
        self::assertShopFields($ctx->shopId, $in);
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
            $catalogKeys = ['name', 'sell_price', 'tax_class_id', 'status', 'category_id', 'unit', 'is_weighed', 'plu_code', 'allow_discount', 'description', 'attributes'];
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

    /**
     * Makes variants of a product from the shop's product fields: e.g. {"colour":["Red","Blue"],
     * "bead_size":["6mm","8mm"]} → 4 products "Krobo beads — Red / 6mm" ... Each is a full product
     * with its own SKU, barcode and stock, so selling, transfers and stock counts need nothing new.
     * Combinations that already exist are skipped, so running it again only adds what is missing.
     *
     * @param array<string, list<string>> $options
     * @return array{created: list<array>, skipped: list<string>}
     */
    public static function createVariants(AuthContext $ctx, int $parentId, array $options, ?string $sellPrice, ?string $buyPrice): array
    {
        $t = $ctx->tenant();
        $parent = $t->findOrFail('products', $parentId, 'Product');
        if ($parent['parent_id'] !== null) {
            throw new ConflictException('This product is itself a variant. Add variants to its main product instead.', 'VARIANT_OF_VARIANT');
        }
        $fields = [];
        foreach (CatalogSetup::config($ctx->shopId)['fields'] as $f) {
            $fields[$f['key']] = $f;
        }
        $axes = [];
        foreach ($options as $key => $values) {
            if (!isset($fields[$key])) {
                throw ValidationException::field('options', "\"$key\" is not one of this shop's product fields. Add it in Settings → Products.");
            }
            $vals = array_values(array_unique(array_filter(array_map(static fn ($v): string => trim((string) $v), (array) $values), static fn (string $v): bool => $v !== '')));
            if ($vals === []) {
                continue;
            }
            foreach ($vals as $v) {
                CatalogSetup::cleanAttributes($ctx->shopId, [$key => $v]);   // same checks as a single product
            }
            $axes[$key] = $vals;
        }
        if ($axes === []) {
            throw ValidationException::field('options', 'Choose at least one value to make variants from.');
        }
        // Cartesian product of the chosen values, in the shop's field order.
        $combos = [[]];
        foreach ($axes as $key => $vals) {
            $next = [];
            foreach ($combos as $c) {
                foreach ($vals as $v) {
                    $next[] = $c + [$key => $v];
                }
            }
            $combos = $next;
        }
        if (count($combos) > 100) {
            throw ValidationException::field('options', 'That makes ' . count($combos) . ' variants; up to 100 at a time.');
        }
        $existing = array_flip(array_map('strval', $t->column('SELECT variant_label FROM products WHERE shop_id = :shop_id AND parent_id = :p AND deleted_at IS NULL', ['p' => $parentId])));
        $base = self::decodeAttributes($parent['attributes']) ?? [];
        $created = [];
        $skipped = [];
        foreach ($combos as $choice) {
            $label = CatalogSetup::variantLabel($choice);
            if (isset($existing[$label])) {
                $skipped[] = $label;
                continue;
            }
            $created[] = self::create($ctx, [
                'name' => mb_substr($parent['name'] . ' — ' . $label, 0, 150), 'category_id' => $parent['category_id'] !== null ? (int) $parent['category_id'] : null,
                'unit' => $parent['unit'], 'is_weighed' => (bool) $parent['is_weighed'], 'plu_code' => null, 'barcode' => null, 'sku' => null,
                'buy_price' => $buyPrice ?? (string) $parent['buy_price'], 'sell_price' => $sellPrice ?? (string) $parent['sell_price'],
                'tax_class_id' => (int) $parent['tax_class_id'], 'description' => $parent['description'], 'status' => 'active',
                'allow_discount' => (bool) $parent['allow_discount'], 'default_reorder_level' => (string) $parent['default_reorder_level'],
                'attributes' => array_merge($base, $choice), 'parent_id' => $parentId, 'variant_label' => $label,
            ], 'manual');
        }
        return ['created' => $created, 'skipped' => $skipped];
    }

    /** Variants of a product, for its detail page. */
    public static function variantsOf(TenantRepository $t, int $parentId): array
    {
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'sku' => $r['sku'], 'barcode' => $r['barcode'], 'name' => $r['name'], 'variant_label' => $r['variant_label'],
            'sell_price' => Money::toPesewas((string) $r['sell_price']), 'status' => $r['status'],
            'stock' => Money::milliToQty(Money::qtyToMilli((string) ($r['qty'] ?? '0'))),
        ], $t->all('SELECT p.id, p.sku, p.barcode, p.name, p.variant_label, p.sell_price, p.status,
                           (SELECT COALESCE(SUM(ps.qty), 0) FROM product_stock ps WHERE ps.shop_id = p.shop_id AND ps.product_id = p.id) qty
                      FROM products p WHERE p.shop_id = :shop_id AND p.parent_id = :p AND p.deleted_at IS NULL ORDER BY p.variant_label', ['p' => $parentId]));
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
