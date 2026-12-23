<?php
/**
 * In-app notifications for the signed-in staff member (bell icon in the top bar).
 */

declare(strict_types=1);

final class NotificationController extends Controller
{
    public function index(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $pg = Paginator::fromRequest($req, ['id' => 'id', 'created_at' => 'created_at'], '-id', 50);
        $where = 'FROM notifications WHERE shop_id = :shop_id AND user_id = :u';
        $params = ['u' => $ctx->userIdOrFail()];
        if ($req->query('unread') === '1' || $req->query('unread') === 'true') {
            $where .= ' AND read_at IS NULL';
        }
        $type = $req->query('type');
        if (is_string($type) && preg_match('/^[a-z_.]{1,48}$/', $type)) {
            $where .= ' AND type LIKE :type';
            $params['type'] = $type . '%';
        }
        [$rows, $total] = $pg->run($t, 'id, type, title, body, entity_type, entity_id, link, read_at, created_at', $where, $params);
        $unread = (int) $t->value('SELECT COUNT(*) FROM notifications WHERE shop_id = :shop_id AND user_id = :u AND read_at IS NULL', ['u' => $ctx->userId]);
        return $pg->response(array_map([self::class, 'present'], $rows), $total, ['unread' => $unread]);
    }

    public function unreadCount(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $n = (int) $this->tenant($req)->value('SELECT COUNT(*) FROM notifications WHERE shop_id = :shop_id AND user_id = :u AND read_at IS NULL',
            ['u' => $ctx->userIdOrFail()]);
        return $this->ok(['unread' => $n]);
    }

    public function markRead(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $id = $req->paramInt('id');
        $row = $t->one('SELECT * FROM notifications WHERE shop_id = :shop_id AND id = :id AND user_id = :u', ['id' => $id, 'u' => $ctx->userIdOrFail()]);
        if ($row === null) {
            throw new NotFoundException('Notification not found');
        }
        if ($row['read_at'] === null) {
            $t->exec('UPDATE notifications SET read_at = :n WHERE shop_id = :shop_id AND id = :id', ['n' => Clock::now(), 'id' => $id]);
        }
        return $this->ok(self::present($t->find('notifications', $id)));
    }

    public function markAllRead(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $n = $this->tenant($req)->exec('UPDATE notifications SET read_at = :n WHERE shop_id = :shop_id AND user_id = :u AND read_at IS NULL',
            ['n' => Clock::now(), 'u' => $ctx->userIdOrFail()]);
        return $this->ok(['marked' => $n], 'All caught up');
    }

    public static function present(array $n): array
    {
        return [
            'id'          => (int) $n['id'],
            'type'        => $n['type'],
            'title'       => $n['title'],
            'body'        => $n['body'],
            'entity_type' => $n['entity_type'],
            'entity_id'   => $n['entity_id'] !== null ? (int) $n['entity_id'] : null,
            'link'        => $n['link'],
            'read'        => $n['read_at'] !== null,
            'read_at'     => Clock::iso($n['read_at']),
            'created_at'  => Clock::iso($n['created_at']),
        ];
    }
}
