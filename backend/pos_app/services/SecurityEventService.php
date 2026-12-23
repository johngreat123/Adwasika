<?php
/**
 * security_events: refresh-token reuse, PIN brute force, new device, bad device signature,
 * revoked-device use, step-up failures, impersonation start/stop …
 * Critical events also alert the shop owner (in-app + outbox e-mail) and the Super Admin.
 */

declare(strict_types=1);

final class SecurityEventService
{
    public static function record(string $type, string $severity, array $who = [], array $details = []): void
    {
        try {
            DB::insert('security_events', [
                'shop_id'           => $who['shop_id'] ?? null,
                'user_id'           => $who['user_id'] ?? null,
                'platform_admin_id' => $who['platform_admin_id'] ?? null,
                'device_id'         => $who['device_id'] ?? null,
                'grant_id'          => $who['grant_id'] ?? null,
                'event_type'        => $type,
                'severity'          => $severity,
                'ip'                => Current::ip(),
                'user_agent'        => Current::userAgent(),
                'details'           => $details ? Json::encode(LogScrubber::scrub($details)) : null,
                'request_id'        => Current::requestId(),
            ]);
        } catch (Throwable $e) {
            Logger::exception($e, ['where' => 'security_event', 'type' => $type]);
        }
        Logger::warning('security_event', ['type' => $type, 'severity' => $severity] + $who);
        if ($severity === 'critical') {
            self::alert($type, $who, $details);
        }
    }

    private static function alert(string $type, array $who, array $details): void
    {
        $shopId = $who['shop_id'] ?? null;
        $title = match ($type) {
            'refresh_reuse'        => 'A sign-in token was reused — the session was signed out',
            'pin_bruteforce'       => 'Repeated wrong PIN attempts on a till',
            'bad_device_signature' => 'A sale with an invalid device signature was rejected',
            'audit_chain_broken'   => 'Audit log tampering detected',
            default                => 'Security alert: ' . str_replace('_', ' ', $type),
        };
        try {
            if ($shopId !== null) {
                $owner = DB::one('SELECT owner_user_id FROM shops WHERE id = :s', ['s' => $shopId]);
                $targets = array_filter([(int) ($owner['owner_user_id'] ?? 0), (int) ($who['user_id'] ?? 0)]);
                NotificationService::toUsers((int) $shopId, array_values(array_unique($targets)), 'security.' . $type, $title,
                    'Review active sign-ins under Settings → Security.', 'security_event', null, '/settings/security',
                    'sec:' . $type . ':' . ($who['grant_id'] ?? $who['device_id'] ?? '') . ':' . gmdate('YmdH'));
            }
            OutboxService::enqueue($shopId, 'email.security_alert',
                'sec_alert:' . $type . ':' . ($shopId ?? 'p') . ':' . ($who['grant_id'] ?? $who['device_id'] ?? $who['user_id'] ?? '') . ':' . gmdate('YmdH'),
                ['shop_id' => $shopId, 'user_id' => $who['user_id'] ?? null, 'type' => $type, 'title' => $title, 'details' => LogScrubber::scrub($details)]);
        } catch (Throwable $e) {
            Logger::exception($e, ['where' => 'security_alert']);
        }
    }
}
