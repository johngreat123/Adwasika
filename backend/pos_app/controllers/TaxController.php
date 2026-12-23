<?php
/**
 * Tax components (VAT, NHIL, GETF, …) and tax classes (standard / exempt / zero rated / custom).
 * Changing tax bumps the catalogue version so tills pick up the new rates.
 */

declare(strict_types=1);

final class TaxController extends Controller
{
    private static function presentComponent(array $c): array
    {
        return ['id' => (int) $c['id'], 'code' => $c['code'], 'name' => $c['name'], 'rate' => $c['rate'], 'calc_base' => $c['calc_base'],
            'compound_on_id' => $c['compound_on_id'] !== null ? (int) $c['compound_on_id'] : null, 'sort_order' => (int) $c['sort_order'],
            'is_active' => (bool) (int) $c['is_active'], 'row_version' => (int) $c['row_version']];
    }

    private static function bumpCatalog(int $shopId): void
    {
        DB::exec('UPDATE shops SET catalog_version = catalog_version + 1 WHERE id = :id', ['id' => $shopId]);
    }

    public function components(Request $req): Response
    {
        $rows = $this->tenant($req)->all('SELECT * FROM tax_components WHERE shop_id = :shop_id AND deleted_at IS NULL ORDER BY sort_order, id');
        return $this->ok(array_map([self::class, 'presentComponent'], $rows));
    }

    public function storeComponent(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $in = $this->validate($req, ['code' => 'required|string|max:16|regex:/^[A-Z0-9_]+$/', 'name' => 'required|string|max:80', 'rate' => 'required|percent',
            'calc_base' => 'nullable|string|in:net,compound', 'compound_on_id' => 'nullable|id', 'sort_order' => 'nullable|integer', 'is_active' => 'nullable|boolean']);
        if ($t->value('SELECT id FROM tax_components WHERE shop_id = :shop_id AND code = :c', ['c' => $in['code']]) !== null) {
            throw ValidationException::field('code', 'This code is already used.');
        }
        if (($in['calc_base'] ?? 'net') === 'compound') {
            if ($in['compound_on_id'] === null) {
                throw ValidationException::field('compound_on_id', 'Choose the tax this compounds on.');
            }
            $t->findOrFail('tax_components', $in['compound_on_id'], 'Tax');
        }
        $id = DB::transaction(function () use ($ctx, $t, $in): int {
            $id = $t->insert('tax_components', ['code' => $in['code'], 'name' => $in['name'], 'rate' => $in['rate'], 'calc_base' => $in['calc_base'] ?? 'net',
                'compound_on_id' => ($in['calc_base'] ?? 'net') === 'compound' ? $in['compound_on_id'] : null, 'sort_order' => $in['sort_order'] ?? 0,
                'is_active' => ($in['is_active'] ?? true) ? 1 : 0]);
            self::bumpCatalog($ctx->shopId());
            AuditService::log($ctx, 'tax.component_created', 'tax_component', $id, null, $in);
            return $id;
        });
        return $this->created($req, self::presentComponent($t->findOrFail('tax_components', $id)), 'tax_component', $id, 'Tax added');
    }

    public function updateComponent(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $c = $t->findOrFail('tax_components', $req->paramInt('id'), 'Tax');
        $in = $this->validate($req, ['name' => 'nullable|string|max:80', 'rate' => 'nullable|percent', 'sort_order' => 'nullable|integer',
            'is_active' => 'nullable|boolean', 'row_version' => 'nullable|integer']);
        $data = array_filter(['name' => $in['name'], 'rate' => $in['rate'], 'sort_order' => $in['sort_order']], static fn ($v) => $v !== null);
        if ($in['is_active'] !== null) {
            $data['is_active'] = $in['is_active'] ? 1 : 0;
        }
        DB::transaction(function () use ($ctx, $t, $c, $data, $in, $req): void {
            $t->updateVersioned('tax_components', (int) $c['id'], $data, $in['row_version'] ?? $req->ifMatchVersion());
            self::bumpCatalog($ctx->shopId());
            [$old, $new] = AuditService::diff($c, $data);
            AuditService::log($ctx, 'tax.component_updated', 'tax_component', (int) $c['id'], $old, $new);
        });
        return $this->ok(self::presentComponent($t->findOrFail('tax_components', (int) $c['id'])), 'Tax updated');
    }

    public function destroyComponent(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $c = $t->findOrFail('tax_components', $req->paramInt('id'), 'Tax');
        if ((int) $t->value('SELECT COUNT(*) FROM tax_class_components WHERE shop_id = :shop_id AND tax_component_id = :id', ['id' => (int) $c['id']]) > 0) {
            throw new ConflictException('This tax is used by a tax class. Remove it from the class first, or switch it off.', 'TAX_IN_USE');
        }
        DB::transaction(function () use ($ctx, $t, $c): void {
            $t->exec('UPDATE tax_components SET deleted_at = :now, is_active = 0 WHERE shop_id = :shop_id AND id = :id', ['now' => Clock::now(), 'id' => (int) $c['id']]);
            self::bumpCatalog($ctx->shopId());
            AuditService::log($ctx, 'tax.component_deleted', 'tax_component', (int) $c['id'], ['code' => $c['code']], null);
        });
        return $this->ok(['id' => (int) $c['id']], 'Tax removed');
    }

    public function classes(Request $req): Response
    {
        $t = $this->tenant($req);
        $out = [];
        foreach ($t->all('SELECT * FROM tax_classes WHERE shop_id = :shop_id AND deleted_at IS NULL ORDER BY is_default DESC, id') as $c) {
            $comps = $t->all('SELECT tc.id, tc.code, tc.rate FROM tax_class_components x JOIN tax_components tc ON tc.id = x.tax_component_id
                              WHERE x.shop_id = :shop_id AND x.tax_class_id = :c ORDER BY tc.sort_order', ['c' => (int) $c['id']]);
            $out[] = ['id' => (int) $c['id'], 'code' => $c['code'], 'name' => $c['name'], 'treatment' => $c['treatment'], 'is_default' => (bool) (int) $c['is_default'],
                'component_ids' => array_map(static fn ($x) => (int) $x['id'], $comps), 'components' => $comps,
                'products' => (int) $t->value('SELECT COUNT(*) FROM products WHERE shop_id = :shop_id AND tax_class_id = :c AND deleted_at IS NULL', ['c' => (int) $c['id']]),
                'row_version' => (int) $c['row_version']];
        }
        return $this->ok($out);
    }

    private function saveComponents(TenantRepository $t, int $classId, array $ids): void
    {
        $t->exec('DELETE FROM tax_class_components WHERE shop_id = :shop_id AND tax_class_id = :c', ['c' => $classId]);
        foreach (array_unique(array_map('intval', $ids)) as $cid) {
            $t->findOrFail('tax_components', $cid, 'Tax');
            $t->exec('INSERT INTO tax_class_components (shop_id, tax_class_id, tax_component_id) VALUES (:shop_id, :c, :t)', ['c' => $classId, 't' => $cid]);
        }
    }

    public function storeClass(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $in = $this->validate($req, ['code' => 'required|string|max:24|regex:/^[a-z0-9_]+$/', 'name' => 'required|string|max:80',
            'treatment' => 'required|string|in:taxable,exempt,zero_rated', 'component_ids' => 'nullable|list', 'is_default' => 'nullable|boolean']);
        if ($t->value('SELECT id FROM tax_classes WHERE shop_id = :shop_id AND code = :c', ['c' => $in['code']]) !== null) {
            throw ValidationException::field('code', 'This code is already used.');
        }
        $id = DB::transaction(function () use ($ctx, $t, $in): int {
            if (!empty($in['is_default'])) {
                $t->exec('UPDATE tax_classes SET is_default = 0 WHERE shop_id = :shop_id');
            }
            $id = $t->insert('tax_classes', ['code' => $in['code'], 'name' => $in['name'], 'treatment' => $in['treatment'], 'is_default' => !empty($in['is_default']) ? 1 : 0]);
            $this->saveComponents($t, $id, $in['treatment'] === 'taxable' ? ($in['component_ids'] ?? []) : []);
            self::bumpCatalog($ctx->shopId());
            AuditService::log($ctx, 'tax.class_created', 'tax_class', $id, null, $in);
            return $id;
        });
        $this->resource($req, 'tax_class', $id);
        return $this->classes($req);
    }

    public function updateClass(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $c = $t->findOrFail('tax_classes', $req->paramInt('id'), 'Tax class');
        $in = $this->validate($req, ['name' => 'nullable|string|max:80', 'treatment' => 'nullable|string|in:taxable,exempt,zero_rated',
            'component_ids' => 'nullable|list', 'is_default' => 'nullable|boolean', 'row_version' => 'nullable|integer']);
        DB::transaction(function () use ($ctx, $t, $c, $in, $req): void {
            $data = array_filter(['name' => $in['name'], 'treatment' => $in['treatment']], static fn ($v) => $v !== null);
            if ($in['is_default'] === true) {
                $t->exec('UPDATE tax_classes SET is_default = 0 WHERE shop_id = :shop_id');
                $data['is_default'] = 1;
            }
            if ($data) {
                $t->updateVersioned('tax_classes', (int) $c['id'], $data, $in['row_version'] ?? $req->ifMatchVersion());
            }
            $treat = $in['treatment'] ?? $c['treatment'];
            if ($in['component_ids'] !== null || $treat !== 'taxable') {
                $this->saveComponents($t, (int) $c['id'], $treat === 'taxable' ? ($in['component_ids'] ?? []) : []);
            }
            self::bumpCatalog($ctx->shopId());
            AuditService::log($ctx, 'tax.class_updated', 'tax_class', (int) $c['id'], ['treatment' => $c['treatment']], $in);
        });
        return $this->classes($req);
    }
}
