<?php
/**
 * Integer money maths (ADR §4). Never uses floats for amounts.
 *
 *  - Amounts are integer pesewas (₵1.00 = 100).
 *  - Quantities are integer thousandths ("milli", 1.000 = 1000).
 *  - Rates are integer parts-per-million (15 % = 150 000).
 *  - Rounding: half-up, away from zero for negatives.
 *  - Allocation: largest-remainder (Hamilton); ties go to the lower index.
 * The JS twin is frontend/src/utils/money.js; both run tests/vectors/money_tax_vectors.json.
 */

declare(strict_types=1);

final class Money
{
    public const PPM = 1000000;

    /** "12.5" | "12.50" | 12 | 12.5 → 1250. Rejects more than 2 decimals for strings. */
    public static function toPesewas(mixed $v): int
    {
        if (is_int($v)) {
            return $v * 100;
        }
        if (is_float($v)) {
            $v = number_format($v, 2, '.', '');
        }
        $s = trim((string) $v);
        if (!preg_match('/^(-)?(\d+)(?:\.(\d{0,2}))?$/', $s, $m)) {
            throw new InvalidArgumentException('Invalid money value: ' . $s);
        }
        $p = (int) $m[2] * 100 + (int) str_pad($m[3] ?? '', 2, '0');
        return ($m[1] ?? '') === '-' ? -$p : $p;
    }

    public static function format(int $p): string
    {
        $sign = $p < 0 ? '-' : '';
        $a = abs($p);
        return $sign . intdiv($a, 100) . '.' . str_pad((string) ($a % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Human display: "₵1,234.50". */
    public static function display(int $p): string
    {
        $sign = $p < 0 ? '-' : '';
        $a = abs($p);
        return $sign . '₵' . number_format(intdiv($a, 100)) . '.' . str_pad((string) ($a % 100), 2, '0', STR_PAD_LEFT);
    }

    /** "1.5" | "1.500" | 2 → milli units. Rejects more than 3 decimals. */
    public static function qtyToMilli(mixed $v): int
    {
        if (is_int($v)) {
            return $v * 1000;
        }
        if (is_float($v)) {
            $v = number_format($v, 3, '.', '');
        }
        $s = trim((string) $v);
        if (!preg_match('/^(-)?(\d+)(?:\.(\d{0,3}))?$/', $s, $m)) {
            throw new InvalidArgumentException('Invalid quantity: ' . $s);
        }
        $q = (int) $m[2] * 1000 + (int) str_pad($m[3] ?? '', 3, '0');
        return ($m[1] ?? '') === '-' ? -$q : $q;
    }

    public static function milliToQty(int $m): string
    {
        $sign = $m < 0 ? '-' : '';
        $a = abs($m);
        return $sign . intdiv($a, 1000) . '.' . str_pad((string) ($a % 1000), 3, '0', STR_PAD_LEFT);
    }

    /** Percent with up to 4 decimals ("15.0000", "2.5") → ppm (150000, 25000). */
    public static function percentToPpm(mixed $pct): int
    {
        $s = trim((string) $pct);
        if (!preg_match('/^(\d+)(?:\.(\d{0,4}))?$/', $s, $m)) {
            throw new InvalidArgumentException('Invalid percent: ' . $s);
        }
        return (int) $m[1] * 10000 + (int) str_pad($m[2] ?? '', 4, '0');
    }

    /** round(a / b) half away from zero; b > 0. */
    public static function divRound(int $a, int $b): int
    {
        if ($b <= 0) {
            throw new InvalidArgumentException('Divisor must be positive');
        }
        $q = intdiv(abs($a), $b);
        $r = abs($a) % $b;
        if ($r * 2 >= $b) {
            $q++;
        }
        return $a < 0 ? -$q : $q;
    }

    /** round(a * b / c) half away from zero, using bcmath when a*b could overflow. */
    public static function mulDiv(int $a, int $b, int $c): int
    {
        if ($c <= 0) {
            throw new InvalidArgumentException('Divisor must be positive');
        }
        if ($a === 0 || $b === 0) {
            return 0;
        }
        if (abs($a) <= intdiv(PHP_INT_MAX, abs($b))) {
            return self::divRound($a * $b, $c);
        }
        if (!function_exists('bcmul')) {
            throw new OverflowException('Amount too large');
        }
        $prod = bcmul((string) $a, (string) $b, 0);
        $neg = str_starts_with($prod, '-');
        $abs = ltrim($prod, '-');
        $q = bcdiv($abs, (string) $c, 0);
        $r = bcmod($abs, (string) $c, 0);
        if (bccomp(bcmul($r, '2', 0), (string) $c, 0) >= 0) {
            $q = bcadd($q, '1', 0);
        }
        $res = (int) $q;
        return $neg ? -$res : $res;
    }

    /** Line gross: unit price (pesewas) × qty (milli) / 1000, rounded half-up. */
    public static function lineAmount(int $unitPesewas, int $qtyMilli): int
    {
        return self::mulDiv($unitPesewas, $qtyMilli, 1000);
    }

    /**
     * Largest-remainder allocation of $total (≥ 0) across $weights (≥ 0).
     * Σ result = $total exactly. Ties go to the lower index. All-zero weights → equal split.
     *
     * @param int[] $weights
     * @return int[]
     */
    public static function allocate(int $total, array $weights): array
    {
        $n = count($weights);
        if ($n === 0) {
            return [];
        }
        $weights = array_values($weights);
        $sum = array_sum($weights);
        if ($sum <= 0) {
            $weights = array_fill(0, $n, 1);
            $sum = $n;
        }
        $neg = $total < 0;
        $t = abs($total);
        $shares = [];
        $rems = [];
        $allocated = 0;
        foreach ($weights as $i => $w) {
            if (abs($t) > 0 && $w > intdiv(PHP_INT_MAX, max(1, $t)) && function_exists('bcmul')) {
                $prod = bcmul((string) $t, (string) $w, 0);
                $q = (int) bcdiv($prod, (string) $sum, 0);
                $r = (int) bcmod($prod, (string) $sum, 0);
            } else {
                $q = intdiv($t * $w, $sum);
                $r = ($t * $w) % $sum;
            }
            $shares[$i] = $q;
            $rems[$i] = $r;
            $allocated += $q;
        }
        $left = $t - $allocated;
        if ($left > 0) {
            $order = array_keys($rems);
            usort($order, static fn ($a, $b) => $rems[$b] <=> $rems[$a] ?: $a <=> $b);
            for ($k = 0; $k < $left; $k++) {
                $shares[$order[$k % $n]]++;
            }
        }
        return $neg ? array_map(static fn ($x) => -$x, $shares) : $shares;
    }

    public static function sum(array $pesewas): int
    {
        return array_sum(array_map('intval', $pesewas));
    }
}
