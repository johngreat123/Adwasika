<?php
/** Product categories (one level of nesting is enough for most shops; parent_id allows more). */

declare(strict_types=1);

final class CategoryController extends Controller
{
    public function index(Request $req): Response
    {
        $t = $this->tenant($req);
        $rows = $t->all('SELECT c.*, (SELECT COUNT(*) FROM products p WHERE p.shop_id = c.shop_id AND p.category_id = c.id AND p.deleted_at IS NULL) product_count
                           FROM categories c WHERE c.shop_id = :shop_id AND c.deleted_at IS NULL ORDER BY c.sort_order, c.name');
        return $this->ok(array_map(static fn (array $c): array => [
            'id' => (int) $c['id'], 'name' => $c['name'], 'parent_id' => $c['parent_id'] !== null ? (int) $c['parent_id'] : null,
            'sort_order' => (int) $c['sort_order'], 'product_count' => (int) $c['product_count'], 'row_version' => (int) $c['row_version'],
        ], $rows));
    }

    public function store(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $in = $this->validate($req, ['name' => 'required|string|min:2|max:100', 'parent_id' => 'nullable|id', 'sort_order' => 'nullable|integer']);
        $this->assertName($t, $in['name'], null);
        if ($in['parent_id'] !== null) {
            $t->findOrFail('categories', $in['parent_id'], 'Parent category');
        }
        $id = DB::transaction(function () use ($ctx, $t, $in): int {
            $id = $t->insert('categories', ['name' => $in['name'], 'parent_id' => $in['parent_id'], 'sort_order' => $in['sort_order'] ?? 0]);
            ProductService::bumpCatalog($t);
            AuditService::log($ctx, 'category.created', 'category', $id, null, ['name' => $in['name']]);
            return $id;
        });
        return $this->created($req, ['id' => $id, 'name' => $in['name'], 'parent_id' => $in['parent_id'], 'sort_order' => $in['sort_order'] ?? 0, 'product_count' => 0], 'category', $id, 'Category created');
    }

    public function update(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $id = $req->paramInt('id');
        $old = $t->findOrFail('categories', $id, 'Category');
        $in = $this->validate($req, ['name' => 'sometimes|string|min:2|max:100', 'parent_id' => 'sometimes|nullable|id', 'sort_order' => 'sometimes|integer']);
        if (isset($in['name'])) {
            $this->assertName($t, $in['name'], $id);
        }
        if (array_key_exists('parent_id', $in) && $in['parent_id'] !== null) {
            if ($in['parent_id'] === $id) {
                throw ValidationException::field('parent_id', 'A category cannot be its own parent.');
            }
            $t->findOrFail('categories', $in['parent_id'], 'Parent category');
        }
        DB::transaction(function () use ($ctx, $t, $id, $in, $old, $req): void {
            $t->updateVersioned('categories', $id, $in, $req->ifMatchVersion());
            ProductService::bumpCatalog($t);
            AuditService::log($ctx, 'category.updated', 'category', $id, $old, $t->findOrFail('categories', $id));
        });
        $c = $t->findOrFail('categories', $id);
        return $this->ok(['id' => $id, 'name' => $c['name'], 'parent_id' => $c['parent_id'] !== null ? (int) $c['parent_id'] : null, 'sort_order' => (int) $c['sort_order']], 'Category saved');
    }

    public function destroy(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $id = $req->paramInt('id');
        $c = $t->findOrFail('categories', $id, 'Category');
        $n = (int) $t->value('SELECT COUNT(*) FROM products WHERE shop_id = :shop_id AND category_id = :c AND deleted_at IS NULL', ['c' => $id]);
        $kids = (int) $t->value('SELECT COUNT(*) FROM categories WHERE shop_id = :shop_id AND parent_id = :c AND deleted_at IS NULL', ['c' => $id]);
        if ($n > 0 || $kids > 0) {
            throw new ConflictException("Move the $n product(s) and $kids sub-categories out of this category first.", 'CATEGORY_IN_USE');
        }
        DB::transaction(function () use ($ctx, $t, $id, $c): void {
            $t->exec('UPDATE categories SET deleted_at = :n WHERE shop_id = :shop_id AND id = :id', ['n' => Clock::now(), 'id' => $id]);
            ProductService::bumpCatalog($t);
            AuditService::log($ctx, 'category.deleted', 'category', $id, ['name' => $c['name']], null);
        });
        return $this->ok(null, 'Category deleted');
    }

    private function assertName(TenantRepository $t, string $name, ?int $exceptId): void
    {
        $id = $t->value('SELECT id FROM categories WHERE shop_id = :shop_id AND LOWER(name) = LOWER(:n) AND deleted_at IS NULL', ['n' => $name]);
        if ($id !== null && (int) $id !== $exceptId) {
            throw ValidationException::field('name', 'A category with this name already exists.');
        }
    }
}
