<?php
/**
 * Server-sent events (SSE): live "something changed" signals for dashboards, lists and the
 * notification bell, so a sale at a till shows on the owner's dashboard within seconds.
 *
 * Source: the audit log (every write is audited, e.g. sale.completed, transfer.received) and
 * the caller's own notifications. Only the action, entity type and id are sent: never old/new
 * values. Screens refetch through the normal, permission-checked API.
 *
 * Auth: EventSource cannot send headers and the app uses no cookies, so the client first asks
 * POST /v1/events/ticket (normal bearer + device proof) for a short-lived HMAC-signed ticket bound
 * to its sign-in (grant). The stream re-checks the grant on connect, so signing out or revoking
 * the sign-in ends the stream at the next reconnect.
 */

declare(strict_types=1);

final class LiveEvents
{
    public const TICKET_TTL = 3600;
    /** Actions never streamed (security events stay on the Security / Audit pages). */
    private const HIDDEN = ['auth.', 'mfa.', 'grant.', 'api_key.', 'security.', 'password.', 'pin.', 'override.', 'session.'];

    private static function key(): string
    {
        $base = base64_decode((string) Config::get('crypto.pseudonym_key', ''), true) ?: 'pos-default-pseudonym-key';
        return hash_hmac('sha256', 'sse-ticket-v1', $base, true);
    }

    /** @return array{ticket:string,expires_at:string,last_id:string} */
    public static function ticket(AuthContext $ctx): array
    {
        if ($ctx->type !== 'user' || $ctx->grantId === null) {
            throw new ForbiddenException('Live updates are for signed-in staff.', 'NOT_A_USER');
        }
        $exp = Clock::ts() + self::TICKET_TTL;
        $payload = Crypto::b64urlEncode(Json::encode(['g' => $ctx->grantId, 's' => $ctx->shopId(), 'u' => $ctx->userIdOrFail(), 'e' => $exp]));
        $sig = Crypto::b64urlEncode(hash_hmac('sha256', $payload, self::key(), true));
        return ['ticket' => $payload . '.' . $sig, 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $exp), 'last_id' => self::cursor($ctx->shopId(), $ctx->userIdOrFail())];
    }

    /** @return array{grant:int,shop:int,user:int,exp:int} */
    public static function verify(string $ticket): array
    {
        $parts = explode('.', $ticket);
        if (count($parts) !== 2) {
            throw new UnauthorizedException('The live-update ticket is not valid.', 'TICKET_INVALID');
        }
        $sig = Crypto::b64urlDecode($parts[1]);
        if ($sig === null || !hash_equals(hash_hmac('sha256', $parts[0], self::key(), true), $sig)) {
            throw new UnauthorizedException('The live-update ticket is not valid.', 'TICKET_INVALID');
        }
        $p = Json::tryDecode((string) Crypto::b64urlDecode($parts[0]));
        if (!is_array($p) || !isset($p['g'], $p['s'], $p['u'], $p['e'])) {
            throw new UnauthorizedException('The live-update ticket is not valid.', 'TICKET_INVALID');
        }
        if ((int) $p['e'] < Clock::ts()) {
            throw new UnauthorizedException('The live-update ticket has expired.', 'TICKET_EXPIRED');
        }
        $g = DB::one('SELECT g.id FROM auth_grants g JOIN users u ON u.id = g.user_id
                       WHERE g.id = :g AND g.user_id = :u AND g.shop_id = :s AND g.revoked_at IS NULL AND g.absolute_expires_at > :n AND u.status = \'active\'',
            ['g' => (int) $p['g'], 'u' => (int) $p['u'], 's' => (int) $p['s'], 'n' => Clock::now()]);
        if ($g === null) {
            throw new UnauthorizedException('This sign-in has ended.', 'TICKET_REVOKED');
        }
        return ['grant' => (int) $p['g'], 'shop' => (int) $p['s'], 'user' => (int) $p['u'], 'exp' => (int) $p['e']];
    }

    /** Cursor "auditId:notificationId" pointing at the newest rows now. */
    public static function cursor(int $shopId, int $userId): string
    {
        $a = (int) DB::value('SELECT COALESCE(MAX(id), 0) FROM audit_logs WHERE shop_id = :s', ['s' => $shopId]);
        $n = (int) DB::value('SELECT COALESCE(MAX(id), 0) FROM notifications WHERE shop_id = :s AND user_id = :u', ['s' => $shopId, 'u' => $userId]);
        return $a . ':' . $n;
    }

    /** @return array{0:int,1:int}|null */
    public static function parseCursor(?string $c): ?array
    {
        if ($c === null || !preg_match('/^(\d{1,19}):(\d{1,19})$/', $c, $m)) {
            return null;
        }
        return [(int) $m[1], (int) $m[2]];
    }

    /**
     * New events after the cursor.
     * @return array{events:list<array>,audit:int,notif:int}
     */
    public static function poll(int $shopId, int $userId, int $afterAudit, int $afterNotif, int $limit = 100): array
    {
        $events = [];
        $rows = DB::all('SELECT id, action, entity_type, entity_id, actor_type, actor_id, created_at FROM audit_logs
                          WHERE shop_id = :s AND id > :a ORDER BY id LIMIT ' . $limit, ['s' => $shopId, 'a' => $afterAudit]);
        foreach ($rows as $r) {
            $afterAudit = (int) $r['id'];
            foreach (self::HIDDEN as $h) {
                if (str_starts_with((string) $r['action'], $h)) {
                    continue 2;
                }
            }
            $events[] = ['type' => 'change', 'data' => [
                'action' => $r['action'], 'entity' => $r['entity_type'], 'id' => $r['entity_id'] !== null ? (int) $r['entity_id'] : null,
                'mine' => $r['actor_type'] === 'user' && (int) $r['actor_id'] === $userId, 'at' => Clock::iso($r['created_at']),
            ]];
        }
        $rows = DB::all('SELECT id, type, title, link, created_at FROM notifications WHERE shop_id = :s AND user_id = :u AND id > :n ORDER BY id LIMIT 20',
            ['s' => $shopId, 'u' => $userId, 'n' => $afterNotif]);
        foreach ($rows as $r) {
            $afterNotif = (int) $r['id'];
            $events[] = ['type' => 'notification', 'data' => ['id' => (int) $r['id'], 'kind' => $r['type'], 'title' => $r['title'], 'link' => $r['link'], 'at' => Clock::iso($r['created_at'])]];
        }
        return ['events' => $events, 'audit' => $afterAudit, 'notif' => $afterNotif];
    }
}
