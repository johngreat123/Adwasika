<?php
/**
 * Pure pricing/tax calculator (ADR §4 — identical order of operations in JS).
 *
 * Input line:
 *   [
 *     'unit_price' => int pesewas, 'qty_milli' => int,
 *     'line_discount' => null | ['type' => 'amount', 'value' => int pesewas] | ['type' => 'percent', 'ppm' => int],
 *     'allow_discount' => bool,
 *     'treatment' => 'taxable'|'exempt'|'zero_rated',
 *     'components' => [ ['id'=>int,'code'=>..,'name'=>..,'rate_ppm'=>int,'calc_base'=>'net'|'compound','compound_on_id'=>?int,'sort_order'=>int], ... ]
 *   ]
 * Cart discount: null | ['type'=>'amount','value'=>int] | ['type'=>'percent','ppm'=>int]
 *
 * Steps per sale:
 *  1. gross = round(unit × qty / 1000)
 *  2. line discount (amount or % of gross), capped at gross → after = gross − disc
 *  3. cart discount allocated pro rata to `after` (largest remainder); capped at Σ after
 *  4. A = after − alloc
 *  5. tax: inclusive → net = round(A·1e6/(1e6+R)), T = A − net split by effective ppm (largest remainder,
 *     ties to lower sort_order); exclusive → net = A, comp = round(base·r/1e6) (compound base adds the
 *     component it compounds on), total = A + Σ comp
 *  6. totals are plain sums of the lines
 */

declare(strict_types=1);

final class TaxCalculator
{
    public static function calculate(array $lines, ?array $cartDiscount, bool $pricesIncludeTax): array
    {
        $out = [];
        $afters = [];
        foreach (array_values($lines) as $i => $l) {
            $gross = Money::lineAmount((int) $l['unit_price'], (int) $l['qty_milli']);
            $disc = 0;
            $ld = $l['line_discount'] ?? null;
            if ($ld && ($l['allow_discount'] ?? true) && $gross > 0) {
                $disc = $ld['type'] === 'percent'
                    ? Money::mulDiv($gross, (int) $ld['ppm'], Money::PPM)
                    : (int) $ld['value'];
                $disc = max(0, min($disc, $gross));
            }
            $out[$i] = ['gross' => $gross, 'line_discount' => $disc];
            $afters[$i] = $gross - $disc;
        }

        // Cart discount: lines that do not allow discounts get weight 0.
        $sumAfter = array_sum($afters);
        $cartTotal = 0;
        if ($cartDiscount && $sumAfter > 0) {
            $eligible = 0;
            foreach ($afters as $i => $a) {
                if ($lines[$i]['allow_discount'] ?? true) {
                    $eligible += $a;
                }
            }
            $cartTotal = $cartDiscount['type'] === 'percent'
                ? Money::mulDiv($eligible, (int) $cartDiscount['ppm'], Money::PPM)
                : (int) $cartDiscount['value'];
            $cartTotal = max(0, min($cartTotal, $eligible));
        }
        $weights = [];
        foreach ($afters as $i => $a) {
            $weights[$i] = ($lines[$i]['allow_discount'] ?? true) ? $a : 0;
        }
        $allocs = $cartTotal > 0 ? Money::allocate($cartTotal, $weights) : array_fill(0, count($afters), 0);

        $totals = ['subtotal' => 0, 'line_discount_total' => 0, 'cart_discount_total' => 0, 'discount_total' => 0,
            'net_total' => 0, 'tax_total' => 0, 'total' => 0];
        $taxes = [];

        foreach (array_values($lines) as $i => $l) {
            $A = $afters[$i] - $allocs[$i];
            $comps = ($l['treatment'] ?? 'taxable') === 'taxable' ? self::sortComponents($l['components'] ?? []) : [];
            $lineTaxes = [];
            if (!$comps || $A === 0) {
                $net = $A;
                $tax = 0;
                $total = $A;
                foreach ($comps as $c) {
                    $lineTaxes[$c['id']] = 0;
                }
            } elseif ($pricesIncludeTax) {
                $eff = self::effectivePpm($comps);
                $R = array_sum($eff);
                $net = Money::mulDiv($A, Money::PPM, Money::PPM + $R);
                $tax = $A - $net;
                $split = Money::allocate($tax, array_values($eff));
                foreach (array_values($comps) as $k => $c) {
                    $lineTaxes[$c['id']] = $split[$k];
                }
                $total = $A;
            } else {
                $net = $A;
                $byId = [];
                foreach ($comps as $c) {
                    $base = $net;
                    if (($c['calc_base'] ?? 'net') === 'compound' && $c['compound_on_id'] !== null && isset($byId[$c['compound_on_id']])) {
                        $base += $byId[$c['compound_on_id']];
                    }
                    $byId[$c['id']] = Money::mulDiv($base, (int) $c['rate_ppm'], Money::PPM);
                }
                $lineTaxes = $byId;
                $tax = array_sum($byId);
                $total = $A + $tax;
            }

            $out[$i] += [
                'cart_discount_alloc' => $allocs[$i],
                'taxable'             => $A,
                'net'                 => $net,
                'tax'                 => $tax,
                'total'               => $total,
                'taxes'               => $lineTaxes,
            ];
            $totals['subtotal'] += $out[$i]['gross'];
            $totals['line_discount_total'] += $out[$i]['line_discount'];
            $totals['cart_discount_total'] += $allocs[$i];
            $totals['net_total'] += $net;
            $totals['tax_total'] += $tax;
            $totals['total'] += $total;
            foreach ($comps as $c) {
                $id = $c['id'];
                if (!isset($taxes[$id])) {
                    $taxes[$id] = ['component_id' => $id, 'code' => $c['code'], 'name' => $c['name'] ?? $c['code'],
                        'rate_ppm' => (int) $c['rate_ppm'], 'sort_order' => (int) ($c['sort_order'] ?? 0), 'taxable' => 0, 'tax' => 0];
                }
                $taxes[$id]['taxable'] += $net;
                $taxes[$id]['tax'] += $lineTaxes[$id] ?? 0;
            }
        }
        $totals['discount_total'] = $totals['line_discount_total'] + $totals['cart_discount_total'];
        uasort($taxes, static fn ($a, $b) => $a['sort_order'] <=> $b['sort_order'] ?: $a['component_id'] <=> $b['component_id']);

        return ['lines' => $out, 'totals' => $totals, 'taxes' => array_values($taxes)];
    }

    /** Effective ppm per component: compound adds r × r_k. Keyed in sorted order. */
    public static function effectivePpm(array $sortedComps): array
    {
        $byId = [];
        foreach ($sortedComps as $c) {
            $byId[$c['id']] = (int) $c['rate_ppm'];
        }
        $eff = [];
        foreach ($sortedComps as $c) {
            $r = (int) $c['rate_ppm'];
            if (($c['calc_base'] ?? 'net') === 'compound' && $c['compound_on_id'] !== null && isset($byId[$c['compound_on_id']])) {
                $r += Money::mulDiv($r, $byId[$c['compound_on_id']], Money::PPM);
            }
            $eff[$c['id']] = $r;
        }
        return $eff;
    }

    private static function sortComponents(array $comps): array
    {
        $comps = array_values($comps);
        usort($comps, static fn ($a, $b) => ((int) ($a['sort_order'] ?? 0)) <=> ((int) ($b['sort_order'] ?? 0)) ?: $a['id'] <=> $b['id']);
        return $comps;
    }
}
