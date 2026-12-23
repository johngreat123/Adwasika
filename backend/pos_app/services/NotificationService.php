<?php
/**
 * In-app notifications (bell, polled every 30–60 s). Inserted in the business transaction;
 * (shop_id, user_id, dedupe_key) is UNIQUE so retries never duplicate a notification.
 */

declare(strict_types=1);

final class NotificationService
{
    public static function toUsers(int $shopId, array $userIds, string $type, string $title, ?string $body = null,
                                   ?string $entityType = null, ?int $entityId = null, ?string $link = null, ?string $dedupeKey = null): int
    {
        $n = 0;
        foreach (array_unique(array_filter(array_map('intval', $userIds))) as $uid) {
            $n += DB::insert('notifications', [
                'shop_id'     => $shopId,
                'user_id'     => $uid,
                'type'        => mb_substr($type, 0, 48),
                'title'       => mb_substr($title, 0, 150),
                'body'        => $body !== null ? mb_substr($body, 0, 500) : null,
                'entity_type' => $entityType,
                'entity_id'   => $entityId,
                'link'        => $link,
                'dedupe_key'  => $dedupeKey !== null ? mb_substr($dedupeKey, 0, 191) : null,
            ], true) > 0 ? 1 : 0;
        }
        return $n;
    }

    /**
     * Notify every active user who holds $permission (owners always) and, when $locationId
     * is given, who can act on that location.
     */
    public static function toPermission(int $shopId, string $permission, ?int $locationId, string $type, string $title, ?string $body = null,
                                        ?string $entityType = null, ?int $entityId = null, ?string $link = null, ?string $dedupeKey = null, array $excludeUserIds = []): int
    {
        $ids = self::usersWithPermission($shopId, $permission, $locationId);
        $ids = array_values(array_diff($ids, array_map('intval', $excludeUserIds)));
        return self::toUsers($shopId, $ids, $type, $title, $body, $entityType, $entityId, $link, $dedupeKey);
    }

    /** @return int[] */
    public static function usersWithPermission(int $shopId, string $permission, ?int $locationId): array
    {
        $t = new TenantRepository($shopId);
        return array_map('intval', $t->column(
            "SELECT u.id FROM users u
               JOIN roles r ON r.id = u.role_id
              WHERE u.shop_id = :shop_id AND u.status = 'active' AND u.deleted_at IS NULL
                AND (r.is_owner = 1 OR EXISTS (SELECT 1 FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id
                                                WHERE rp.role_id = r.id AND p.perm_key = :perm))
                AND (:loc IS NULL OR r.location_scope = 'all'
                     OR EXISTS (SELECT 1 FROM user_locations ul WHERE ul.shop_id = u.shop_id AND ul.user_id = u.id AND ul.location_id = :loc2))",
            ['perm' => $permission, 'loc' => $locationId, 'loc2' => $locationId]
        ));
    }
}
