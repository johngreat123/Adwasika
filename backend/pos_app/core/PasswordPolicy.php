<?php
/**
 * Password and PIN rules (Section 11F C-5, 3A.6).
 * Password: ≥ 10 characters, not on the bundled common-password list, not the user's e-mail/name/shop.
 * PIN: 4–6 digits, not all the same digit, not an ascending/descending run, not a known trivial PIN.
 */

declare(strict_types=1);

final class PasswordPolicy
{
    private const TRIVIAL_PINS = ['1212', '1122', '2121', '1010', '2020', '6969', '1004', '2000', '4444', '7777',
        '112233', '121212', '123123', '654321', '696969', '101010', '111222', '000111'];

    /** Returns null when OK, otherwise a human message. */
    public static function passwordProblem(string $password, array $context = []): ?string
    {
        $min = (int) Config::get('auth.password_min_length', 10);
        if (mb_strlen($password) < $min) {
            return "Password must be at least $min characters.";
        }
        if (mb_strlen($password) > 200) {
            return 'Password is too long.';
        }
        $lower = mb_strtolower($password);
        if (self::isCommon($lower)) {
            return 'This password is too common. Choose something harder to guess.';
        }
        foreach ($context as $c) {
            $c = mb_strtolower(trim((string) $c));
            if ($c === '') {
                continue;
            }
            if (str_contains($c, '@')) {
                $c = explode('@', $c)[0];
            }
            if (mb_strlen($c) >= 4 && str_contains($lower, $c)) {
                return 'Password must not contain your name, e-mail or shop name.';
            }
        }
        if (count(array_unique(mb_str_split($password))) < 4) {
            return 'Password needs more variety of characters.';
        }
        return null;
    }

    public static function assertPassword(string $password, array $context = [], string $field = 'password'): void
    {
        $p = self::passwordProblem($password, $context);
        if ($p !== null) {
            throw ValidationException::field($field, $p);
        }
    }

    public static function pinProblem(string $pin): ?string
    {
        if (!preg_match('/^\d{4,6}$/', $pin)) {
            return 'PIN must be 4–6 digits.';
        }
        if (count(array_unique(str_split($pin))) === 1) {
            return 'PIN cannot be the same digit repeated.';
        }
        $asc = true;
        $desc = true;
        for ($i = 1, $n = strlen($pin); $i < $n; $i++) {
            $d = (int) $pin[$i] - (int) $pin[$i - 1];
            if ($d !== 1 && $d !== -9) {
                $asc = false;
            }
            if ($d !== -1 && $d !== 9) {
                $desc = false;
            }
        }
        if ($asc || $desc) {
            return 'PIN cannot be a simple sequence like 1234.';
        }
        if (in_array($pin, self::TRIVIAL_PINS, true)) {
            return 'This PIN is too easy to guess.';
        }
        return null;
    }

    public static function assertPin(string $pin, string $field = 'pin'): void
    {
        $p = self::pinProblem($pin);
        if ($p !== null) {
            throw ValidationException::field($field, $p);
        }
    }

    private static function isCommon(string $lower): bool
    {
        static $list = null;
        if ($list === null) {
            $list = [];
            $file = (string) Config::get('auth.common_passwords_file', POS_APP_ROOT . '/resources/common-passwords.txt');
            if (is_file($file)) {
                foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                    $line = trim($line);
                    if ($line !== '' && $line[0] !== '#') {
                        $list[mb_strtolower($line)] = true;
                    }
                }
            }
        }
        if (isset($list[$lower])) {
            return true;
        }
        // Common base + digits/symbol suffix, e.g. "password2024!".
        $base = preg_replace('/[\d!@#$%^&*.]+$/', '', $lower) ?? $lower;
        return $base !== $lower && isset($list[$base]) && mb_strlen($base) >= 6;
    }
}
