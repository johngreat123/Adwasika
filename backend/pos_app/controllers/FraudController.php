<?php
/** Loss-prevention alerts: list with filters, per-rule counts, and the review workflow (reviewed / dismissed / escalated). */

declare(strict_types=1);

final class FraudController extends Controller
{
    private function present(array $a): array
    {
        return [
            'id' => (int) $a['id'], 'rule_key' => $a['rule_key'], 'rule' => FraudService::RULES[$a['rule_key']] ?? str_replace('_', ' ', (string) $a['rule_key']),
            'severity' => $a['severity'], 'status' => $a['status'], 'user' => $a['user_name'] ?? null, 'user_id' => $a['user_id'] !== null ? (int) $a['user_id'] : null,
            'location' => $a['location_name'] ?? null, 'location_id' => $a['location_id'] !== null ? (int) $a['location_id'] : null, 'device' => $a['device_name'] ?? null,
            'entity_type' => $a['entity_type'], 'entity_id' => $a['entity_id'] !== null ? (int) $a['entity_id'] : null,
            'details' => Json::tryDecode($a['details'], null), 'note' => $a['note'], 'reviewed_by' => $a['reviewer'] ?? null,
            'reviewed_at' => Clock::iso($a['reviewed_at']), 'created_at' => Clock::iso($a['created_at']),
            'link' => match ($a['entity_type']) {
                'sale' => '/sales?id=' . $a['entity_id'], 'shift' => '/shifts?id=' . $a['entity_id'], 'customer' => '/customers?id=' . $a['entity_id'],
                'stock_adjustment' => '/inventory?tab=adjustments', 'inventory_audit' => '/audits?id=' . $a['entity_id'], 'security_event' => '/settings/security', default => null,
            },
        ];
    }

    private const SELECT = 'a.*, u.name user_name, l.name location_name, d.name device_name, r.name reviewer';
    private const FROM = 'FROM fraud_alerts a LEFT JOIN users u ON u.id = a.user_id LEFT JOIN locations l ON l.id = a.location_id
                          LEFT JOIN devices d ON d.id = a.device_id LEFT JOIN users r ON r.id = a.reviewed_by WHERE a.shop_id = :shop_id';

    public function index(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $pg = Paginator::fromRequest($req, ['created_at' => 'a.id', 'severity' => 'a.severity'], '-created_at');
        [$frag, $params] = $ctx->locationFilter('a.location_id');
        $where = self::FROM . " AND (a.location_id IS NULL OR $frag)";
        $status = $req->query('status', 'active');
        if ($status === 'active') {
            $where .= " AND a.status IN ('open','escalated')";
        } elseif (in_array($status, ['open', 'reviewed', 'dismissed', 'escalated'], true)) {
            $where .= ' AND a.status = :st';
            $params['st'] = $status;
        }
        if (($rule = $req->query('rule')) && is_string($rule) && preg_match('/^[a-z_]+$/', $rule)) {
            $where .= ' AND a.rule_key = :rule';
            $params['rule'] = $rule;
        }
        if (($sev = $req->query('severity')) && in_array($sev, ['info', 'warning', 'critical'], true)) {
            $where .= ' AND a.severity = :sev';
            $params['sev'] = $sev;
        }
        if ($lid = $req->queryInt('location_id')) {
            $where .= ' AND a.location_id = :lid';
            $params['lid'] = $lid;
        }
        if ($uid = $req->queryInt('user_id')) {
            $where .= ' AND a.user_id = :uid';
            $params['uid'] = $uid;
        }
        [$rows, $total] = $pg->run($t, self::SELECT, $where, $params);
        [$frag2, $p2] = $ctx->locationFilter('a.location_id', 'l2');
        $byRule = array_map(static fn (array $r): array => ['rule_key' => $r['rule_key'], 'rule' => FraudService::RULES[$r['rule_key']] ?? $r['rule_key'], 'open' => (int) $r['n']],
            $t->all("SELECT a.rule_key, COUNT(*) n FROM fraud_alerts a WHERE a.shop_id = :shop_id AND a.status IN ('open','escalated') AND (a.location_id IS NULL OR $frag2)
                     GROUP BY a.rule_key ORDER BY n DESC", $p2));
        return $pg->response(array_map(fn (array $a): array => $this->present($a), $rows), $total, ['by_rule' => $byRule]);
    }

    public function review(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $a = $t->findOrFail('fraud_alerts', $req->paramInt('id'), 'Alert');
        if ($a['location_id'] !== null) {
            $ctx->requireLocation((int) $a['location_id']);
        }
        $in = $this->validate($req, ['status' => 'required|string|in:reviewed,dismissed,escalated', 'note' => 'required|string|min:3|max:500']);
        if ((int) ($a['user_id'] ?? 0) === $ctx->userIdOrFail()) {
            throw new ForbiddenException('This alert is about you, so someone else must review it.', 'MAKER_CHECKER');
        }
        DB::transaction(function () use ($ctx, $t, $a, $in): void {
            StateMachine::transition($t, 'fraud_alerts', (int) $a['id'], (string) $a['status'], $in['status'],
                ['reviewed_by' => $ctx->userIdOrFail(), 'reviewed_at' => Clock::now(), 'note' => $in['note']]);
            AuditService::log($ctx, 'fraud.' . $in['status'], 'fraud_alert', (int) $a['id'], ['status' => $a['status']], ['status' => $in['status']], $in['note']);
            if ($in['status'] === 'escalated') {
                $owner = (int) DB::value('SELECT owner_user_id FROM shops WHERE id = :s', ['s' => $ctx->shopId]);
                NotificationService::toUsers($ctx->shopId, [$owner], 'fraud.escalated', 'Alert escalated: ' . (FraudService::RULES[$a['rule_key']] ?? $a['rule_key']), $in['note'],
                    'fraud_alert', (int) $a['id'], '/controls?tab=fraud', 'fraud_esc:' . $a['id']);
            }
        });
        $row = $t->one('SELECT ' . self::SELECT . ' ' . self::FROM . ' AND a.id = :id', ['id' => (int) $a['id']]);
        return $this->ok($this->present($row), 'Alert ' . $in['status']);
    }
}
