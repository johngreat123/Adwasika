<?php
/**
 * Manager override tokens (Section 3A.3, 6.3): 60-second, single-use pos_ot tokens bound
 * to ONE action hash = sha256(action | canonical_json(params)), the till and the shop.
 * Services call consume() INSIDE their transaction, so a rolled-back action does not
 * burn the token and a committed action can never reuse it.
 */

declare(strict_types=1);

final class OverrideService
{
    /** action => permission the APPROVER must hold (in addition to pos.override_approve) */
    public const ACTIONS = [
        'sale.void'          => 'pos.void',
        'sale.refund'        => 'pos.refund',
        'pos.discount'       => 'pos.discount_override',
        'pos.price_override' => 'pos.price_override',
        'pos.no_sale'        => 'pos.no_sale',
        'pos.credit_limit'   => 'pos.discount_override',
        'shift.signoff'      => 'shift.signoff',
        'shift.payout'       => 'pos.no_sale',
        'shift.extend'       => 'shift.view_all',
    ];

    public static function actionHash(string $action, array $params): string
    {
        return hash('sha256', $action . '|' . Json::canonical($params));
    }

    /**
     * Consume an override token for exactly this action + params.
     * @return array{token_id:int, approver_user_id:int}
     */
    public static function consume(AuthContext $ctx, ?string $token, string $action, array $params): array
    {
        $p = TokenService::parse($token);
        if ($p === null || $p['prefix'] !== 'pos_ot') {
            throw new ForbiddenException('A manager override is required for this action.', 'OVERRIDE_REQUIRED', ['action' => $action, 'params' => $params]);
        }
        $row = DB::one("SELECT * FROM one_time_tokens WHERE selector = :s AND purpose = 'manager_override'", ['s' => $p['selector']]);
        if ($row === null || !TokenService::verifierMatches($p, $row['verifier_hash'])) {
            throw new ForbiddenException('The manager override is not valid.', 'OVERRIDE_INVALID');
        }
        $hash = self::actionHash($action, $params);
        if ((int) $row['shop_id'] !== $ctx->shopId() || !hash_equals((string) $row['action_hash'], $hash)) {
            throw new ForbiddenException('The manager override was approved for a different action.', 'OVERRIDE_ACTION_MISMATCH', ['action' => $action, 'params' => $params]);
        }
        if ($row['device_id'] !== null && (int) $row['device_id'] !== (int) $ctx->deviceId) {
            throw new ForbiddenException('The manager override was approved on a different till.', 'OVERRIDE_DEVICE_MISMATCH');
        }
        $n = DB::exec("UPDATE one_time_tokens SET consumed_at = :now, consumed_by_grant_id = :g
                        WHERE id = :id AND consumed_at IS NULL AND expires_at > :now2 AND action_hash = :h",
            ['now' => Clock::now(), 'g' => $ctx->grantId, 'id' => (int) $row['id'], 'now2' => Clock::now(), 'h' => $hash]);
        if ($n !== 1) {
            throw new ForbiddenException('The manager override has expired or was already used. Ask the manager again.', 'OVERRIDE_EXPIRED');
        }
        return ['token_id' => (int) $row['id'], 'approver_user_id' => (int) $row['approver_user_id']];
    }
}
