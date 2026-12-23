<?php
/**
 * Everything the middleware chain learned about the caller, loaded LIVE from the DB on
 * every request (Section 3A.1): grant, user, shop, subscription, device, permissions and
 * location scope. Nothing here comes from the token itself.
 */

declare(strict_types=1);

final class AuthContext
{
    public string $type = 'user';            // user | admin | api_key | device
    public ?int $grantId = null;
    public ?int $tokenId = null;
    public ?int $shopId = null;
    public ?int $userId = null;
    public ?int $adminId = null;
    public ?int $apiKeyId = null;
    public ?int $deviceId = null;
    public ?int $deviceKeyId = null;
    public ?string $publicKeySpki = null;
    public ?string $deviceType = null;
    public ?int $deviceLocationId = null;
    public string $clientType = 'backoffice';
    public array $scopes = [];
    public string $authLevel = 'password';
    public ?int $pinnedLocationId = null;     // POS grants: the till's branch
    public ?string $elevatedUntil = null;
    public ?int $impersonatedBy = null;
    public ?int $roleId = null;
    public bool $isOwner = false;
    public string $locationScope = 'assigned';
    public string $userName = '';
    public ?string $staffNo = null;
    public array $shop = [];
    public array $subscription = [];
    public ?string $lastUsedAt = null;
    public string $accessToken = '';

    /** @var array<string,true> */
    private array $permissions = [];
    /** @var int[]|null null = every location of the shop */
    private ?array $locationIds = [];
    private ?array $features = null;
    private ?TenantRepository $tenant = null;

    public function setPermissions(array $keys): void
    {
        $this->permissions = array_fill_keys($keys, true);
    }

    public function permissions(): array
    {
        return array_keys($this->permissions);
    }

    public function can(string $perm): bool
    {
        if ($this->type === 'admin') {
            return false;
        }
        foreach (explode('|', $perm) as $p) {
            if (isset($this->permissions[trim($p)])) {
                return true;
            }
        }
        return false;
    }

    public function require(string $perm): void
    {
        if (!$this->can($perm)) {
            throw new ForbiddenException('You do not have permission to do this.', 'PERMISSION_DENIED', ['permission' => $perm]);
        }
    }

    public function setLocationIds(?array $ids): void
    {
        $this->locationIds = $ids === null ? null : array_values(array_unique(array_map('intval', $ids)));
    }

    /** null = all locations of the shop. */
    public function locationIds(): ?array
    {
        return $this->locationIds;
    }

    public function hasAllLocations(): bool
    {
        return $this->locationIds === null;
    }

    public function canAccessLocation(?int $locationId): bool
    {
        if ($locationId === null) {
            return true;
        }
        if ($this->locationIds !== null) {
            return in_array($locationId, $this->locationIds, true);
        }
        // "All locations" still means all of *this* shop's locations: an id from another shop is refused.
        if ($this->shopId === null) {
            return true;
        }
        return $this->ownLocations[$locationId] ??= DB::value('SELECT 1 FROM locations WHERE shop_id = :s AND id = :id',
            ['s' => $this->shopId, 'id' => $locationId]) !== null;
    }

    /** @var array<int, bool> memo for canAccessLocation() */
    private array $ownLocations = [];

    public function requireLocation(?int $locationId): void
    {
        if (!$this->canAccessLocation($locationId)) {
            throw new ForbiddenException('You do not have access to this location.', 'LOCATION_SCOPE_DENIED', ['location_id' => $locationId]);
        }
    }

    /** SQL fragment restricting a location column to the caller's scope. */
    public function locationFilter(string $column, string $paramPrefix = 'loc'): array
    {
        if ($this->locationIds === null) {
            return ['1=1', []];
        }
        [$in, $params] = DB::inList($this->locationIds ?: [0], $paramPrefix);
        return ["$column IN $in", $params];
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    public function isPosGrant(): bool
    {
        return $this->clientType === 'pos';
    }

    public function isElevated(): bool
    {
        return $this->elevatedUntil !== null && Clock::isFuture($this->elevatedUntil);
    }

    public function tenant(): TenantRepository
    {
        if ($this->shopId === null) {
            throw new ForbiddenException('This endpoint needs a shop account.', 'TENANT_REQUIRED');
        }
        return $this->tenant ??= new TenantRepository($this->shopId);
    }

    public function shopId(): int
    {
        if ($this->shopId === null) {
            throw new ForbiddenException('This endpoint needs a shop account.', 'TENANT_REQUIRED');
        }
        return $this->shopId;
    }

    /** Plan feature flags for the shop's current plan: feature_key => ['enabled'=>bool,'limit'=>?int]. */
    public function features(): array
    {
        if ($this->features === null) {
            $this->features = [];
            $planId = $this->subscription['plan_id'] ?? null;
            if ($planId !== null) {
                foreach (DB::all('SELECT feature_key, enabled, limit_value FROM plan_features WHERE plan_id = :p', ['p' => (int) $planId]) as $f) {
                    $this->features[$f['feature_key']] = ['enabled' => (bool) $f['enabled'], 'limit' => $f['limit_value'] === null ? null : (int) $f['limit_value']];
                }
            }
        }
        return $this->features;
    }

    public function hasFeature(string $key): bool
    {
        return (bool) ($this->features()[$key]['enabled'] ?? false);
    }

    /** Actor fields for audit rows. */
    public function actor(): array
    {
        return match ($this->type) {
            'admin'   => ['actor_type' => 'platform_admin', 'actor_id' => $this->adminId],
            'api_key' => ['actor_type' => 'api_key', 'actor_id' => $this->apiKeyId],
            default   => ['actor_type' => 'user', 'actor_id' => $this->userId],
        };
    }

    public function userIdOrFail(): int
    {
        if ($this->userId === null) {
            throw new ForbiddenException('This action needs a signed-in staff member.', 'USER_REQUIRED');
        }
        return $this->userId;
    }
}
