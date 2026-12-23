<?php
/**
 * Tenant-scoped query helper (Section 3: "make a query without that scope impossible
 * to write by accident").
 *
 * Every statement run through this class MUST reference the placeholder ":shop_id"
 * in a shop_id predicate (e.g. "WHERE p.shop_id = :shop_id"). The value is ALWAYS
 * forced to the authenticated shop — a caller-supplied shop_id parameter is overwritten.
 * Inserts set shop_id automatically.
 */

declare(strict_types=1);

final class TenantRepository
{
    public function __construct(public readonly int $shopId)
    {
        if ($shopId <= 0) {
            throw new LogicException('TenantRepository needs a shop id');
        }
    }

    public function one(string $sql, array $params = []): ?array
    {
        return DB::one($this->guard($sql), $this->bind($params));
    }

    public function all(string $sql, array $params = []): array
    {
        return DB::all($this->guard($sql), $this->bind($params));
    }

    public function value(string $sql, array $params = []): mixed
    {
        return DB::value($this->guard($sql), $this->bind($params));
    }

    public function column(string $sql, array $params = []): array
    {
        return DB::column($this->guard($sql), $this->bind($params));
    }

    public function exec(string $sql, array $params = []): int
    {
        return DB::exec($this->guard($sql), $this->bind($params));
    }

    public function insert(string $table, array $data, bool $ignore = false): int
    {
        $data['shop_id'] = $this->shopId;
        return DB::insert($table, $data, $ignore);
    }

    /** Find a row by id in a tenant table or return null (never another shop's row). */
    public function find(string $table, int $id, bool $withDeleted = false, string $columns = '*'): ?array
    {
        if (!preg_match('/^[a-z_]+$/', $table)) {
            throw new LogicException('Bad table name');
        }
        $sql = "SELECT $columns FROM $table WHERE shop_id = :shop_id AND id = :id";
        if (!$withDeleted && in_array($table, self::SOFT_DELETE_TABLES, true)) {
            $sql .= ' AND deleted_at IS NULL';
        }
        return $this->one($sql, ['id' => $id]);
    }

    public function findOrFail(string $table, int $id, string $label = 'Record', bool $withDeleted = false, string $columns = '*'): array
    {
        $row = $this->find($table, $id, $withDeleted, $columns);
        if ($row === null) {
            throw new NotFoundException($label . ' not found');
        }
        return $row;
    }

    /**
     * Optimistic-concurrency update (Section 11C-4).
     * Returns the new row_version; throws 409 CONFLICT with the current record on mismatch.
     */
    public function updateVersioned(string $table, int $id, array $data, ?int $expectedVersion): int
    {
        if (!preg_match('/^[a-z_]+$/', $table)) {
            throw new LogicException('Bad table name');
        }
        if (!$data) {
            $row = $this->findOrFail($table, $id);
            return (int) $row['row_version'];
        }
        $params = DB::prefixKeys($data, 'v_');
        $params['id'] = $id;
        $sql = "UPDATE $table SET " . DB::setClause($data, 'v_') . ', row_version = row_version + 1 WHERE shop_id = :shop_id AND id = :id';
        if ($expectedVersion !== null) {
            $sql .= ' AND row_version = :expected_version';
            $params['expected_version'] = $expectedVersion;
        }
        $n = $this->exec($sql, $params);
        if ($n === 0) {
            $current = $this->find($table, $id, true);
            if ($current === null) {
                throw new NotFoundException('Record not found');
            }
            if ($expectedVersion !== null && (int) $current['row_version'] !== $expectedVersion) {
                throw new ConflictException('Someone else changed this record. Reload and try again.', 'CONFLICT', ['current' => $current]);
            }
            return (int) $current['row_version'];
        }
        return (int) $this->value("SELECT row_version FROM $table WHERE shop_id = :shop_id AND id = :id", ['id' => $id]);
    }

    public const SOFT_DELETE_TABLES = [
        'products', 'categories', 'customers', 'suppliers', 'locations', 'branches', 'roles', 'users',
        'tax_components', 'tax_classes', 'expense_categories',
    ];

    private function guard(string $sql): string
    {
        if (!preg_match('/\bshop_id\s*(=|IN\s*\(|<=>)\s*:shop_id\b/i', $sql)) {
            throw new LogicException('Unscoped tenant query refused: every tenant query must filter on shop_id = :shop_id');
        }
        return $sql;
    }

    private function bind(array $params): array
    {
        $params['shop_id'] = $this->shopId;
        return $params;
    }
}
