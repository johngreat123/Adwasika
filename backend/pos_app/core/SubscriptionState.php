<?php
/**
 * Effective subscription status, computed from dates so the API is correct even if the
 * state cron has not run yet (Section 4.2-4).
 *   trial   → until trial_ends_at, then grace (if grace_ends_at in future) else expired
 *   active  → until current_period_end, then grace until grace_ends_at, then expired
 *   grace   → until grace_ends_at, then expired
 *   pending_payment / expired / suspended / cancelled → blocked
 */

declare(strict_types=1);

final class SubscriptionState
{
    public const ALLOWED = ['trial', 'active', 'grace'];

    public static function effective(?array $sub): string
    {
        if ($sub === null || !isset($sub['status'])) {
            return 'expired';
        }
        $status = (string) $sub['status'];
        $graceOk = Clock::isFuture($sub['grace_ends_at'] ?? null);
        switch ($status) {
            case 'trial':
                if (Clock::isFuture($sub['trial_ends_at'] ?? null)) {
                    return 'trial';
                }
                return $graceOk ? 'grace' : 'expired';
            case 'active':
                if (($sub['current_period_end'] ?? null) === null || Clock::isFuture($sub['current_period_end'])) {
                    return 'active';
                }
                return $graceOk ? 'grace' : 'expired';
            case 'grace':
                return $graceOk ? 'grace' : 'expired';
            default:
                return $status;
        }
    }

    public static function isUsable(?array $sub): bool
    {
        return in_array(self::effective($sub), self::ALLOWED, true);
    }

    public static function daysLeft(?array $sub): ?int
    {
        if ($sub === null) {
            return null;
        }
        $eff = self::effective($sub);
        $end = match ($eff) {
            'trial'  => $sub['trial_ends_at'] ?? null,
            'active' => $sub['current_period_end'] ?? null,
            'grace'  => $sub['grace_ends_at'] ?? null,
            default  => null,
        };
        $ts = Clock::toTs($end);
        return $ts === null ? null : max(0, (int) ceil(($ts - Clock::ts()) / 86400));
    }
}
