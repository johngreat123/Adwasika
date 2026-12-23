<?php
/**
 * Field-level redaction in the serializer (Section 3, 11F C-2):
 *  - cost.view   : buy_price, unit_cost, cost*, profit*, margin*, value_at_cost, supplier prices
 *  - customer.view_phone : full customer phones are masked (233*****1234)
 * Applied recursively to arrays of rows / nested objects.
 */

declare(strict_types=1);

final class Redactor
{
    private const COST_KEYS = ['buy_price', 'unit_cost', 'cost_total', 'cost', 'profit', 'profit_total', 'margin', 'margin_pct',
        'value_at_cost', 'old_buy', 'new_buy', 'stock_value_cost', 'valuation_cost', 'avg_cost', 'gross_profit', 'net_profit',
        'line_total_cost', 'total_cost'];
    private const PHONE_KEYS = ['customer_phone', 'phone', 'payer_phone'];

    public static function forContext(AuthContext $ctx, array $data, bool $customerContext = false): array
    {
        $stripCost = !$ctx->can('cost.view');
        $maskPhone = $customerContext && !$ctx->can('customer.view_phone');
        if (!$stripCost && !$maskPhone) {
            return $data;
        }
        return self::walk($data, $stripCost, $maskPhone);
    }

    public static function stripCost(array $data): array
    {
        return self::walk($data, true, false);
    }

    private static function walk(array $data, bool $stripCost, bool $maskPhone): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            if (is_string($k)) {
                if ($stripCost && (in_array($k, self::COST_KEYS, true) || str_starts_with($k, 'cost_') || str_starts_with($k, 'profit') || str_starts_with($k, 'margin'))) {
                    continue;
                }
                if ($maskPhone && in_array($k, self::PHONE_KEYS, true) && is_string($v)) {
                    $out[$k] = LogScrubber::maskPhone($v);
                    continue;
                }
            }
            $out[$k] = is_array($v) ? self::walk($v, $stripCost, $maskPhone) : $v;
        }
        return $out;
    }
}
