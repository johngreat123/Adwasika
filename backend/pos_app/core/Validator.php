<?php
/**
 * Input validation with field-level errors (HTTP 422).
 *
 *   $data = Validator::make($req->json(), [
 *       'name'        => 'required|string|max:150',
 *       'sell_price'  => 'required|money',
 *       'category_id' => 'nullable|id',
 *       'items'       => 'required|list|min:1|max:200',
 *   ]);
 *
 * Returns ONLY the keys named in $rules (mass-assignment safe), cast to their types:
 *   integer/id → int · money → "12.50" · qty → "1.000" · percent → "10.00" · boolean → bool
 *   phone → "233XXXXXXXXX" · email → lower-case · string → trimmed
 * Unknown keys are dropped. "sometimes" fields are validated only when present.
 */

declare(strict_types=1);

final class Validator
{
    public static function make(array $data, array $rules, string $prefix = ''): array
    {
        $out = [];
        $errors = [];
        foreach ($rules as $field => $ruleStr) {
            $rules_ = is_array($ruleStr) ? $ruleStr : explode('|', $ruleStr);
            $present = array_key_exists($field, $data);
            $value = $present ? $data[$field] : null;
            if (is_string($value) && !in_array('raw', $rules_, true)) {
                $value = trim($value);
            }
            $nullable = in_array('nullable', $rules_, true);
            $required = in_array('required', $rules_, true);
            $sometimes = in_array('sometimes', $rules_, true);
            $name = $prefix . $field;

            if (!$present && $sometimes) {
                continue;
            }
            $empty = $value === null || $value === '' || (is_array($value) && $value === [] && !in_array('list', $rules_, true) && !in_array('array', $rules_, true));
            if ($empty) {
                if ($required) {
                    $errors[$name][] = 'This field is required.';
                    continue;
                }
                // Absent or empty optional field → null (a "sometimes" field that is absent was skipped above).
                $out[$field] = null;
                continue;
            }
            try {
                $out[$field] = self::apply($value, $rules_);
            } catch (InvalidArgumentException $e) {
                $errors[$name][] = $e->getMessage();
            }
        }
        if ($errors) {
            throw new ValidationException($errors);
        }
        return $out;
    }

    /** Validate every element of a list with the same rules; errors are keyed "items.3.qty". */
    public static function each(array $list, array $rules, string $prefix): array
    {
        $out = [];
        $errors = [];
        foreach (array_values($list) as $i => $item) {
            if (!is_array($item)) {
                $errors[$prefix . '.' . $i][] = 'Must be an object.';
                continue;
            }
            try {
                $out[] = self::make($item, $rules, $prefix . '.' . $i . '.');
            } catch (ValidationException $e) {
                $errors += (array) $e->errors;
            }
        }
        if ($errors) {
            throw new ValidationException($errors);
        }
        return $out;
    }

    private static function apply(mixed $value, array $rules): mixed
    {
        $type = null;
        foreach ($rules as $rule) {
            $r = explode(':', $rule, 2)[0];
            if (in_array($r, ['string', 'integer', 'id', 'numeric', 'money', 'signed_money', 'qty', 'signed_qty', 'percent', 'boolean',
                'array', 'list', 'email', 'phone', 'uuid', 'date', 'datetime', 'pin', 'hex_color', 'slug', 'period', 'time'], true)) {
                $type = $r;
                $value = self::cast($value, $r);
            }
        }
        foreach ($rules as $rule) {
            $parts = explode(':', $rule, 2);
            $r = $parts[0];
            $arg = $parts[1] ?? null;
            switch ($r) {
                case 'min':
                    self::checkSize($value, $type, (float) $arg, true);
                    break;
                case 'max':
                    self::checkSize($value, $type, (float) $arg, false);
                    break;
                case 'in':
                    $allowed = explode(',', (string) $arg);
                    if (!in_array((string) (is_bool($value) ? (int) $value : $value), $allowed, true)) {
                        throw new InvalidArgumentException('Must be one of: ' . implode(', ', $allowed) . '.');
                    }
                    break;
                case 'regex':
                    if (!is_string($value) || !preg_match((string) $arg, $value)) {
                        throw new InvalidArgumentException('Invalid format.');
                    }
                    break;
                case 'positive':
                    if (($type === 'money' || $type === 'qty' || $type === 'signed_qty' || $type === 'signed_money') ? (float) $value <= 0 : $value <= 0) {
                        throw new InvalidArgumentException('Must be greater than zero.');
                    }
                    break;
                case 'nonzero':
                    if ((float) $value == 0.0) {
                        throw new InvalidArgumentException('Must not be zero.');
                    }
                    break;
                case 'after_or_today':
                    if (is_string($value) && $value < Clock::today()) {
                        throw new InvalidArgumentException('Must be today or later.');
                    }
                    break;
            }
        }
        return $value;
    }

    private static function cast(mixed $v, string $type): mixed
    {
        switch ($type) {
            case 'string':
                if (!is_string($v) && !is_int($v) && !is_float($v)) {
                    throw new InvalidArgumentException('Must be text.');
                }
                $s = (string) $v;
                if (!mb_check_encoding($s, 'UTF-8')) {
                    throw new InvalidArgumentException('Invalid characters.');
                }
                // Strip control characters except newline/tab.
                return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? '';
            case 'integer':
                if (is_int($v)) {
                    return $v;
                }
                if (is_string($v) && preg_match('/^-?\d{1,18}$/', $v)) {
                    return (int) $v;
                }
                throw new InvalidArgumentException('Must be a whole number.');
            case 'id':
                if (is_int($v) && $v > 0) {
                    return $v;
                }
                if (is_string($v) && preg_match('/^[1-9]\d{0,17}$/', $v)) {
                    return (int) $v;
                }
                throw new InvalidArgumentException('Must be a valid id.');
            case 'numeric':
                if (is_int($v) || is_float($v) || (is_string($v) && is_numeric($v))) {
                    return $v + 0;
                }
                throw new InvalidArgumentException('Must be a number.');
            case 'money':
            case 'signed_money':
                if (!(is_int($v) || is_float($v) || (is_string($v) && preg_match('/^-?\d{1,10}(\.\d{1,2})?$/', $v)))) {
                    throw new InvalidArgumentException('Must be an amount with at most 2 decimals.');
                }
                $p = Money::toPesewas($v);
                if ($type === 'money' && $p < 0) {
                    throw new InvalidArgumentException('Must not be negative.');
                }
                if (abs($p) > 999999999999) {
                    throw new InvalidArgumentException('Amount is too large.');
                }
                return Money::format($p);
            case 'qty':
            case 'signed_qty':
                if (!(is_int($v) || is_float($v) || (is_string($v) && preg_match('/^-?\d{1,9}(\.\d{1,3})?$/', $v)))) {
                    throw new InvalidArgumentException('Must be a quantity with at most 3 decimals.');
                }
                $m = Money::qtyToMilli($v);
                if ($type === 'qty' && $m < 0) {
                    throw new InvalidArgumentException('Must not be negative.');
                }
                return Money::milliToQty($m);
            case 'percent':
                if (!(is_int($v) || is_float($v) || (is_string($v) && preg_match('/^\d{1,3}(\.\d{1,4})?$/', $v)))) {
                    throw new InvalidArgumentException('Must be a percentage.');
                }
                $f = (float) $v;
                if ($f < 0 || $f > 100) {
                    throw new InvalidArgumentException('Must be between 0 and 100.');
                }
                return number_format(round($f, 4), 4, '.', '');
            case 'boolean':
                if (is_bool($v)) {
                    return $v;
                }
                if (in_array($v, [1, '1', 'true', 'on', 'yes'], true)) {
                    return true;
                }
                if (in_array($v, [0, '0', 'false', 'off', 'no'], true)) {
                    return false;
                }
                throw new InvalidArgumentException('Must be true or false.');
            case 'array':
                if (!is_array($v)) {
                    throw new InvalidArgumentException('Must be an object.');
                }
                return $v;
            case 'list':
                if (!is_array($v) || !array_is_list($v)) {
                    throw new InvalidArgumentException('Must be a list.');
                }
                return $v;
            case 'email':
                $e = strtolower((string) $v);
                if (strlen($e) > 190 || !filter_var($e, FILTER_VALIDATE_EMAIL)) {
                    throw new InvalidArgumentException('Must be a valid e-mail address.');
                }
                return $e;
            case 'phone':
                $p = Phone::normalize((string) $v);
                if ($p === null) {
                    throw new InvalidArgumentException('Must be a valid Ghana phone number (e.g. 024 123 4567).');
                }
                return $p;
            case 'uuid':
                if (!Uuid::isValid((string) $v)) {
                    throw new InvalidArgumentException('Must be a UUID.');
                }
                return strtolower((string) $v);
            case 'date':
                $d = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $v);
                if (!$d || $d->format('Y-m-d') !== $v) {
                    throw new InvalidArgumentException('Must be a date (YYYY-MM-DD).');
                }
                return $v;
            case 'datetime':
                $t = strtotime((string) $v);
                if ($t === false) {
                    throw new InvalidArgumentException('Must be a date and time.');
                }
                return gmdate('Y-m-d H:i:s', $t);
            case 'time':
                if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', (string) $v)) {
                    throw new InvalidArgumentException('Must be a time (HH:MM).');
                }
                return strlen((string) $v) === 5 ? $v . ':00' : $v;
            case 'pin':
                if (!is_string($v) && !is_int($v)) {
                    throw new InvalidArgumentException('PIN must be 4–6 digits.');
                }
                $pin = (string) $v;
                $min = (int) Config::get('auth.pin_min_length', 4);
                $max = (int) Config::get('auth.pin_max_length', 6);
                if (!preg_match('/^\d{' . $min . ',' . $max . '}$/', $pin)) {
                    throw new InvalidArgumentException("PIN must be $min–$max digits.");
                }
                return $pin;
            case 'hex_color':
                if (!preg_match('/^#[0-9A-Fa-f]{6}$/', (string) $v)) {
                    throw new InvalidArgumentException('Must be a colour like #1B7A3A.');
                }
                return strtoupper((string) $v);
            case 'slug':
                $s = strtolower((string) $v);
                if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{1,62}[a-z0-9])?$/', $s)) {
                    throw new InvalidArgumentException('Only lower-case letters, digits and dashes.');
                }
                return $s;
            case 'period':
                if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $v)) {
                    throw new InvalidArgumentException('Must be a month (YYYY-MM).');
                }
                return $v;
        }
        return $v;
    }

    private static function checkSize(mixed $value, ?string $type, float $limit, bool $isMin): void
    {
        if (is_string($value) && in_array($type, ['money', 'signed_money', 'qty', 'signed_qty', 'percent'], true)) {
            $size = (float) $value;
            $unit = '';
        } elseif (is_string($value)) {
            $size = mb_strlen($value);
            $unit = ' characters';
        } elseif (is_array($value)) {
            $size = count($value);
            $unit = ' items';
        } else {
            $size = (float) $value;
            $unit = '';
        }
        if ($isMin && $size < $limit) {
            throw new InvalidArgumentException('Must be at least ' . self::fmt($limit) . $unit . '.');
        }
        if (!$isMin && $size > $limit) {
            throw new InvalidArgumentException('Must be at most ' . self::fmt($limit) . $unit . '.');
        }
    }

    private static function fmt(float $n): string
    {
        return floor($n) == $n ? (string) (int) $n : (string) $n;
    }
}
