<?php
/**
 * Shift times. A manager defines the shop's shifts (settings.shift_templates, e.g. Morning
 * 07:00-15:00) and gives each cashier one (users.shift_template). When the cashier opens a
 * shift the server fixes its window (scheduled_start .. scheduled_end) in the shop's time zone.
 * The till counts down to scheduled_end and signs the cashier out at zero; the server refuses
 * online sales after scheduled_end + grace, so changing the till's clock does not help.
 * A manager can extend a running shift (directly, or by approving on the till with their PIN).
 */

declare(strict_types=1);

final class ShiftSchedule
{
    public const MAX_TEMPLATES = 12;

    /** Validate and normalise the template list sent to PATCH /settings. */
    public static function cleanTemplates(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException('Must be a list of shifts.');
        }
        if (count($value) > self::MAX_TEMPLATES) {
            throw new InvalidArgumentException('At most ' . self::MAX_TEMPLATES . ' shift times.');
        }
        $out = [];
        $seen = [];
        foreach ($value as $i => $tpl) {
            $n = $i + 1;
            if (!is_array($tpl)) {
                throw new InvalidArgumentException("Shift $n is not valid.");
            }
            $name = trim((string) ($tpl['name'] ?? ''));
            if (mb_strlen($name) < 2 || mb_strlen($name) > 40) {
                throw new InvalidArgumentException("Shift $n: give it a name (2-40 letters).");
            }
            $start = self::hhmm($tpl['start'] ?? null);
            $end = self::hhmm($tpl['end'] ?? null);
            if ($start === null || $end === null) {
                throw new InvalidArgumentException("Shift $n ($name): times must look like 07:00.");
            }
            if ($start === $end) {
                throw new InvalidArgumentException("Shift $n ($name): start and end cannot be the same.");
            }
            $key = strtolower(trim((string) ($tpl['key'] ?? '')));
            if ($key === '') {
                $key = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($name)), '_');
            }
            if (!preg_match('/^[a-z0-9_]{1,32}$/', $key)) {
                throw new InvalidArgumentException("Shift $n ($name): the code may use a-z, 0-9 and _ only.");
            }
            if (isset($seen[$key])) {
                throw new InvalidArgumentException("Two shifts use the code \"$key\".");
            }
            $seen[$key] = true;
            $out[] = ['key' => $key, 'name' => $name, 'start' => $start, 'end' => $end];
        }
        return $out;
    }

    private static function hhmm(mixed $v): ?string
    {
        if (!is_string($v) || !preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($v), $m)) {
            return null;
        }
        return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
    }

    /** @return list<array{key:string,name:string,start:string,end:string}> */
    public static function templates(int $shopId): array
    {
        $list = Settings::get($shopId, 'shift_templates');
        return is_array($list) && array_is_list($list) ? $list : [];
    }

    public static function template(int $shopId, ?string $key): ?array
    {
        if ($key === null || $key === '') {
            return null;
        }
        foreach (self::templates($shopId) as $tpl) {
            if (($tpl['key'] ?? null) === $key) {
                return $tpl;
            }
        }
        return null;
    }

    public static function timer(int $shopId): array
    {
        $t = Settings::get($shopId, 'shift_timer');
        $t = is_array($t) ? $t : [];
        return [
            'enabled'            => (bool) ($t['enabled'] ?? true),
            'auto_logout'        => (bool) ($t['auto_logout'] ?? true),
            'warn_minutes'       => max(0, (int) ($t['warn_minutes'] ?? 15)),
            'grace_minutes'      => max(0, (int) ($t['grace_minutes'] ?? 5)),
            'require_shift_time' => (bool) ($t['require_shift_time'] ?? true),
            'early_minutes'      => max(0, (int) ($t['early_minutes'] ?? 60)),
        ];
    }

    private static function zone(int $shopId): DateTimeZone
    {
        $tz = (string) (DB::value('SELECT timezone FROM shops WHERE id = :id', ['id' => $shopId]) ?: 'Africa/Accra');
        try {
            return new DateTimeZone($tz);
        } catch (Exception) {
            return new DateTimeZone('Africa/Accra');
        }
    }

    /**
     * The window of a template that is running now or is next today.
     * Overnight shifts (22:00-06:00) end the next morning.
     * @return array{start:int,end:int,ended:bool}
     */
    public static function window(int $shopId, array $tpl, ?int $now = null): array
    {
        $now ??= Clock::ts();
        $zone = self::zone($shopId);
        $today = (new DateTimeImmutable('@' . $now))->setTimezone($zone)->setTime(0, 0);
        [$sh, $sm] = array_map('intval', explode(':', $tpl['start']));
        [$eh, $em] = array_map('intval', explode(':', $tpl['end']));
        $last = null;
        // Yesterday's window first: an overnight shift that began last night is still running.
        foreach (['-1 day', '+0 day'] as $shift) {
            $day = $today->modify($shift);
            $s = $day->setTime($sh, $sm);
            $e = $day->setTime($eh, $em);
            if ($e <= $s) {
                $e = $e->modify('+1 day');
            }
            $last = ['start' => $s->getTimestamp(), 'end' => $e->getTimestamp()];
            if ($last['end'] > $now) {
                return $last + ['ended' => false];
            }
        }
        return $last + ['ended' => true];
    }

    /** The template whose window contains now; when several overlap, the one that started last. */
    public static function runningNow(int $shopId, ?int $now = null): ?array
    {
        $now ??= Clock::ts();
        $best = null;
        $bestStart = null;
        foreach (self::templates($shopId) as $tpl) {
            $w = self::window($shopId, $tpl, $now);
            if (!$w['ended'] && $w['start'] <= $now && ($bestStart === null || $w['start'] > $bestStart)) {
                $best = $tpl;
                $bestStart = $w['start'];
            }
        }
        return $best;
    }

    public static function label(array $tpl): string
    {
        return $tpl['name'] . ' (' . $tpl['start'] . '–' . $tpl['end'] . ')';
    }

    /**
     * Decide the template and window for a shift being opened.
     * @return array{shift_template:?string,shift_name:?string,scheduled_start:?string,scheduled_end:?string}
     */
    public static function forOpening(AuthContext $ctx, ?string $requested): array
    {
        $shopId = $ctx->shopId();
        $none = ['shift_template' => null, 'shift_name' => null, 'scheduled_start' => null, 'scheduled_end' => null];
        $timer = self::timer($shopId);
        if (!$timer['enabled'] || self::templates($shopId) === []) {
            return $none;
        }
        $manager = $ctx->can('shift.view_all');
        $assigned = DB::value('SELECT shift_template FROM users WHERE shop_id = :s AND id = :u', ['s' => $shopId, 'u' => $ctx->userIdOrFail()]);
        $assignedTpl = self::template($shopId, $assigned !== null ? (string) $assigned : null);
        $requested = $requested !== null && $requested !== '' ? $requested : null;

        if ($assignedTpl !== null && !$manager) {
            if ($requested !== null && $requested !== $assignedTpl['key']) {
                throw ValidationException::field('shift_template', 'Your manager gave you the ' . self::label($assignedTpl) . ' shift.');
            }
            $tpl = $assignedTpl;
        } elseif ($requested !== null) {
            $tpl = self::template($shopId, $requested);
            if ($tpl === null) {
                throw ValidationException::field('shift_template', 'Choose one of the shop\'s shift times.');
            }
        } elseif ($assignedTpl !== null) {
            $tpl = $assignedTpl;
        } elseif ($timer['require_shift_time'] && !$manager) {
            // Nothing assigned or chosen: use the shift running now (the one that started last).
            $tpl = self::runningNow($shopId);
            if ($tpl === null) {
                throw ValidationException::field('shift_template', 'Choose your shift time. No shift time is running now.');
            }
        } else {
            return $none;
        }

        $w = self::window($shopId, $tpl);
        $fmt = static fn (int $ts): string => gmdate('H:i', $ts + self::zone($shopId)->getOffset(new DateTimeImmutable('@' . $ts)));
        if ($w['ended'] && !$manager) {
            throw new ConflictException('Your ' . self::label($tpl) . ' shift has already ended for today. Ask a manager.', 'SHIFT_TIME_OVER',
                ['shift_template' => $tpl['key'], 'ended_at' => gmdate('Y-m-d\TH:i:s\Z', $w['end'])]);
        }
        if ($w['ended']) {
            // A manager opening a finished shift gets the same length starting now.
            $len = $w['end'] - $w['start'];
            $w = ['start' => Clock::ts(), 'end' => Clock::ts() + $len, 'ended' => false];
        }
        $early = $w['start'] - $timer['early_minutes'] * 60;
        if (Clock::ts() < $early && !$manager) {
            throw new ConflictException('Your ' . self::label($tpl) . ' shift has not started. You can open it from ' . $fmt($early) . '.', 'SHIFT_NOT_STARTED',
                ['shift_template' => $tpl['key'], 'opens_at' => gmdate('Y-m-d\TH:i:s\Z', $early)]);
        }
        return [
            'shift_template'  => $tpl['key'],
            'shift_name'      => $tpl['name'],
            'scheduled_start' => gmdate('Y-m-d H:i:s', $w['start']),
            'scheduled_end'   => gmdate('Y-m-d H:i:s', $w['end']),
        ];
    }

    /** Timer block for the API (null when the shift has no fixed time). */
    public static function state(int $shopId, array $shift): ?array
    {
        if (empty($shift['scheduled_end'])) {
            return null;
        }
        $end = (int) Clock::toTs((string) $shift['scheduled_end']);
        $start = (int) Clock::toTs((string) ($shift['scheduled_start'] ?? $shift['opened_at']));
        $timer = self::timer($shopId);
        $now = Clock::ts();
        return [
            'template'          => $shift['shift_template'],
            'name'              => $shift['shift_name'],
            'start'             => gmdate('Y-m-d\TH:i:s\Z', $start),
            'end'               => gmdate('Y-m-d\TH:i:s\Z', $end),
            'extended_minutes'  => (int) ($shift['extended_minutes'] ?? 0),
            'remaining_seconds' => max(0, $end - $now),
            'time_over'         => $shift['status'] === 'open' && $now >= $end,
            'time_up_at'        => Clock::iso($shift['time_up_at'] ?? null),
            'server_time'       => gmdate('Y-m-d\TH:i:s\Z', $now),
            'warn_minutes'      => $timer['warn_minutes'],
            'auto_logout'       => $timer['auto_logout'],
            'grace_minutes'     => $timer['grace_minutes'],
        ];
    }

    /** True when an ONLINE sale on this shift must be refused (time over plus grace). */
    public static function isPastGrace(int $shopId, array $shift, ?int $at = null): bool
    {
        if (empty($shift['scheduled_end'])) {
            return false;
        }
        $end = (int) Clock::toTs((string) $shift['scheduled_end']);
        return ($at ?? Clock::ts()) > $end + self::timer($shopId)['grace_minutes'] * 60;
    }
}
