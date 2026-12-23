<?php
/**
 * Enterprise API keys (Section 3A.3): pos_ak tokens, read-mostly scopes, optional IP allow-list,
 * own rate limit, optional expiry, shown ONCE on creation. Only GET routes marked opts.api
 * accept them (ScopeMiddleware). Keys never receive cost.view, so cost and profit are redacted.
 */

declare(strict_types=1);

final class ApiKeyService
{
    /** scope => permission keys it grants */
    public const SCOPES = [
        'catalog'   => ['product.view', 'location.view', 'supplier.view'],
        'stock'     => ['stock.view', 'location.view'],
        'sales'     => ['report.sales'],
        'customers' => ['customer.view'],
        'reports'   => ['report.sales', 'report.stock'],
        // Power BI / Excel Power Query feed: every report read-only, incl. profit, P&L and tax.
        'analytics' => ['report.sales', 'report.stock', 'report.profit', 'report.financial', 'report.tax'],
    ];

    public const MAX_ACTIVE_KEYS = 20;

    /** @return string[] */
    public static function permissionsForScopes(array $scopes): array
    {
        $perms = [];
        foreach ($scopes as $s) {
            if ($s === 'read') {                       // legacy/default scope = catalog + stock
                $perms = array_merge($perms, self::SCOPES['catalog'], self::SCOPES['stock']);
                continue;
            }
            $perms = array_merge($perms, self::SCOPES[$s] ?? []);
        }
        return array_values(array_unique($perms));
    }

    public static function list(AuthContext $ctx): array
    {
        $rows = $ctx->tenant()->all(
            'SELECT k.id, k.name, k.selector, k.scopes, k.ip_allowlist, k.rate_limit_per_min, k.last_used_at, k.last_used_ip,
                    k.expires_at, k.revoked_at, k.created_at, u.name AS created_by_name
               FROM api_keys k LEFT JOIN users u ON u.id = k.created_by
              WHERE k.shop_id = :shop_id ORDER BY k.revoked_at IS NULL DESC, k.id DESC');
        return array_map([self::class, 'present'], $rows);
    }

    /** @return array{api_key: array, token: string} */
    public static function create(AuthContext $ctx, array $data): array
    {
        $in = Validator::make($data, [
            'name'               => 'required|string|min:2|max:80',
            'scopes'             => 'required|list|min:1',
            'ip_allowlist'       => 'nullable|list|max:20',
            'rate_limit_per_min' => 'nullable|integer|min:1|max:600',
            'expires_at'         => 'nullable|date|after_or_today',
        ]);
        $scopes = array_values(array_unique(array_map('strval', $in['scopes'])));
        foreach ($scopes as $s) {
            if (!isset(self::SCOPES[$s])) {
                throw ValidationException::field('scopes', 'Unknown scope "' . $s . '". Allowed: ' . implode(', ', array_keys(self::SCOPES)) . '.');
            }
        }
        $allow = [];
        foreach ($in['ip_allowlist'] ?? [] as $i => $entry) {
            $entry = trim((string) $entry);
            if (!self::validIpOrCidr($entry)) {
                throw ValidationException::field("ip_allowlist.$i", 'Enter an IP address or CIDR range, e.g. 41.66.0.0/16.');
            }
            $allow[] = $entry;
        }
        $t = $ctx->tenant();
        return DB::transaction(static function () use ($ctx, $t, $in, $scopes, $allow): array {
            $active = (int) $t->value('SELECT COUNT(*) FROM api_keys WHERE shop_id = :shop_id AND revoked_at IS NULL');
            if ($active >= self::MAX_ACTIVE_KEYS) {
                throw new UnprocessableException('You have reached the maximum of ' . self::MAX_ACTIVE_KEYS . ' active API keys. Revoke one first.', 'API_KEY_LIMIT');
            }
            $tok = TokenService::generate('pos_ak');
            $id = $t->insert('api_keys', [
                'name'               => $in['name'],
                'selector'           => $tok['selector'],
                'verifier_hash'      => $tok['verifier_hash'],
                'scopes'             => implode(',', $scopes),
                'ip_allowlist'       => $allow === [] ? null : Json::encode($allow),
                'rate_limit_per_min' => $in['rate_limit_per_min'] ?? 60,
                'created_by'         => $ctx->userIdOrFail(),
                'expires_at'         => $in['expires_at'] !== null ? $in['expires_at'] . ' 23:59:59' : null,
            ]);
            $row = $t->find('api_keys', $id);
            AuditService::log($ctx, 'api_key.create', 'api_key', $id, null,
                ['name' => $in['name'], 'scopes' => $scopes, 'ip_allowlist' => $allow, 'expires_at' => $row['expires_at']]);
            SecurityEventService::record('api_key_created', 'info', ['shop_id' => $ctx->shopId, 'user_id' => $ctx->userId], ['api_key_id' => $id]);
            return ['api_key' => self::present($row), 'token' => $tok['token']];
        });
    }

    public static function revoke(AuthContext $ctx, int $id): array
    {
        $t = $ctx->tenant();
        return DB::transaction(static function () use ($ctx, $t, $id): array {
            $row = $t->one('SELECT * FROM api_keys WHERE shop_id = :shop_id AND id = :id FOR UPDATE', ['id' => $id]);
            if ($row === null) {
                throw new NotFoundException('API key not found.');
            }
            if ($row['revoked_at'] !== null) {
                return self::present($row);
            }
            $t->exec('UPDATE api_keys SET revoked_at = :n, revoked_by = :u WHERE shop_id = :shop_id AND id = :id',
                ['n' => Clock::now(), 'u' => $ctx->userId, 'id' => $id]);
            AuditService::log($ctx, 'api_key.revoke', 'api_key', $id, ['revoked_at' => null], ['revoked_at' => Clock::now()]);
            return self::present($t->find('api_keys', $id));
        });
    }

    public static function present(array $k): array
    {
        return [
            'id'                 => (int) $k['id'],
            'name'               => $k['name'],
            'prefix'             => 'pos_ak_' . $k['selector'] . '…',
            'scopes'             => array_values(array_filter(explode(',', (string) $k['scopes']))),
            'ip_allowlist'       => Json::tryDecode($k['ip_allowlist'] ?? null, []) ?: [],
            'rate_limit_per_min' => (int) $k['rate_limit_per_min'],
            'last_used_at'       => $k['last_used_at'] ? Clock::iso($k['last_used_at']) : null,
            'last_used_ip'       => $k['last_used_ip'] ?? null,
            'expires_at'         => $k['expires_at'] ? Clock::iso($k['expires_at']) : null,
            'revoked_at'         => $k['revoked_at'] ? Clock::iso($k['revoked_at']) : null,
            'status'             => $k['revoked_at'] !== null ? 'revoked' : (($k['expires_at'] !== null && Clock::isPast($k['expires_at'])) ? 'expired' : 'active'),
            'created_by_name'    => $k['created_by_name'] ?? null,
            'created_at'         => Clock::iso($k['created_at']),
        ];
    }

    public static function validIpOrCidr(string $v): bool
    {
        if (filter_var($v, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        if (!str_contains($v, '/')) {
            return false;
        }
        [$ip, $bits] = explode('/', $v, 2);
        if (!ctype_digit($bits)) {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return (int) $bits <= 32;
        }
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false && (int) $bits <= 128;
    }
}
