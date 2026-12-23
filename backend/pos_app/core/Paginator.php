<?php
/**
 * Pagination / sorting / search parameters for list endpoints.
 *   ?page=1&per_page=25&sort=-created_at&q=milo
 * Sort keys are whitelisted (key => SQL column) so user input never reaches ORDER BY raw.
 */

declare(strict_types=1);

final class Paginator
{
    public function __construct(
        public readonly int $page,
        public readonly int $perPage,
        public readonly string $orderBy,
        public readonly ?string $search
    ) {
    }

    public static function fromRequest(Request $req, array $sortable, string $default = '-id', int $maxPerPage = 100): self
    {
        $page = max(1, (int) ($req->queryInt('page') ?? 1));
        $perPage = min($maxPerPage, max(1, (int) ($req->queryInt('per_page') ?? 25)));
        $sort = (string) ($req->query('sort') ?: $default);
        $dir = str_starts_with($sort, '-') ? 'DESC' : 'ASC';
        $key = ltrim($sort, '-');
        if (!isset($sortable[$key])) {
            $key = ltrim($default, '-');
            $dir = str_starts_with($default, '-') ? 'DESC' : 'ASC';
        }
        $col = $sortable[$key] ?? 'id';
        $search = $req->query('q');
        $search = is_string($search) && $search !== '' ? mb_substr($search, 0, 100) : null;
        return new self($page, $perPage, $col . ' ' . $dir, $search);
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }

    public function limitSql(): string
    {
        return ' LIMIT ' . $this->perPage . ' OFFSET ' . $this->offset();
    }

    /** "%term%" with LIKE wildcards escaped. */
    public function like(): ?string
    {
        if ($this->search === null) {
            return null;
        }
        return '%' . addcslashes($this->search, '%_\\') . '%';
    }

    /**
     * Run a paginated query. $baseSql is "FROM … WHERE …" (no SELECT/ORDER/LIMIT).
     * Executed through the tenant repository, so the shop_id guard applies.
     */
    public function run(TenantRepository $t, string $select, string $baseSql, array $params): array
    {
        $total = (int) $t->value('SELECT COUNT(*) ' . $baseSql, $params);
        $rows = $t->all('SELECT ' . $select . ' ' . $baseSql . ' ORDER BY ' . $this->orderBy . $this->limitSql(), $params);
        return [$rows, $total];
    }

    public function response(array $rows, int $total, array $extraMeta = []): Response
    {
        return Response::paginated($rows, $this->page, $this->perPage, $total, $extraMeta);
    }
}
