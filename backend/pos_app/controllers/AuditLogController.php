<?php
/** The shop's tamper-evident audit log: browse with filters, verify the hash chain end to end, export CSV, and security events. */

declare(strict_types=1);

final class AuditLogController extends Controller
{
    private function filters(Request $req): array
    {
        $where = 'FROM audit_logs a LEFT JOIN users u ON a.actor_type = \'user\' AND u.id = a.actor_id WHERE a.shop_id = :shop_id';
        $params = [];
        if (($act = $req->query('action')) && is_string($act) && preg_match('/^[a-z_.]+$/', $act)) {
            $where .= ' AND a.action LIKE :act';
            $params['act'] = $act . '%';
        }
        if (($et = $req->query('entity_type')) && is_string($et) && preg_match('/^[a-z_]+$/', $et)) {
            $where .= ' AND a.entity_type = :et';
            $params['et'] = $et;
            if ($eid = $req->queryInt('entity_id')) {
                $where .= ' AND a.entity_id = :eid';
                $params['eid'] = $eid;
            }
        }
        if ($uid = $req->queryInt('user_id')) {
            $where .= " AND a.actor_type = 'user' AND a.actor_id = :uid";
            $params['uid'] = $uid;
        }
        foreach (['from' => '>=', 'to' => '<='] as $k => $op) {
            $v = $req->query($k);
            if (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                $where .= " AND a.created_at $op :$k";
                $params[$k] = $v . ($k === 'from' ? ' 00:00:00' : ' 23:59:59');
            }
        }
        if (is_string($q = $req->query('q')) && trim($q) !== '') {
            $where .= ' AND (a.reason LIKE :q OR a.action LIKE :q2)';
            $params += ['q' => '%' . trim($q) . '%', 'q2' => '%' . trim($q) . '%'];
        }
        return [$where, $params];
    }

    private static function present(array $a): array
    {
        return ['id' => (int) $a['id'], 'seq' => (int) $a['chain_seq'], 'action' => $a['action'], 'entity_type' => $a['entity_type'],
            'entity_id' => $a['entity_id'] !== null ? (int) $a['entity_id'] : null, 'actor_type' => $a['actor_type'],
            'actor' => $a['actor_type'] === 'user' ? ($a['user_name'] ?? ('#' . $a['actor_id'])) : ($a['actor_type'] === 'platform_admin' ? 'Platform support' : 'System'),
            'impersonated' => $a['impersonated_by'] !== null, 'old_values' => Json::tryDecode($a['old_values'], null), 'new_values' => Json::tryDecode($a['new_values'], null),
            'reason' => $a['reason'], 'ip' => $a['ip'], 'request_id' => $a['request_id'], 'created_at' => Clock::iso($a['created_at']), 'hash' => substr((string) $a['row_hash'], 0, 12)];
    }

    public function index(Request $req): Response
    {
        $t = $this->tenant($req);
        $pg = Paginator::fromRequest($req, ['created_at' => 'a.id'], '-created_at');
        [$where, $params] = $this->filters($req);
        [$rows, $total] = $pg->run($t, 'a.*, u.name user_name', $where, $params);
        return $pg->response(array_map([self::class, 'present'], $rows), $total);
    }

    public function verify(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $res = AuditService::verify('shop:' . $ctx->shopId);
        if (!$res['ok']) {
            SecurityEventService::record('audit_chain_broken', 'critical', ['shop_id' => $ctx->shopId, 'user_id' => $ctx->userId], $res);
        }
        return $this->ok($res + ['verified_at' => Clock::iso(Clock::now())], $res['ok'] ? 'The audit log is intact' : 'The audit log has been tampered with');
    }

    public function export(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        [$where, $params] = $this->filters($req);
        AuditService::log($ctx, 'auditlog.exported', 'audit_log', null, null, ['filters' => array_keys($params)]);
        return Response::stream(static function () use ($t, $where, $params): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['seq', 'time', 'actor', 'action', 'entity', 'entity_id', 'reason', 'old_values', 'new_values', 'ip', 'row_hash'], ',', '"', '\\');
            $last = PHP_INT_MAX;
            while (true) {
                $rows = $t->all("SELECT a.*, u.name user_name $where AND a.id < :last ORDER BY a.id DESC LIMIT 1000", $params + ['last' => $last]);
                if (!$rows) {
                    break;
                }
                foreach ($rows as $a) {
                    $p = self::present($a);
                    fputcsv($out, [$p['seq'], $a['created_at'], $p['actor'], $p['action'], $p['entity_type'], $p['entity_id'], $p['reason'],
                        $a['old_values'], $a['new_values'], $a['ip'], $a['row_hash']], ',', '"', '\\');
                    $last = (int) $a['id'];
                }
                flush();
            }
            fclose($out);
        }, 'text/csv; charset=utf-8', 'audit-log-' . Clock::today() . '.csv');
    }

    public function securityEvents(Request $req): Response
    {
        $t = $this->tenant($req);
        $pg = Paginator::fromRequest($req, ['created_at' => 'e.id'], '-created_at');
        $where = 'FROM security_events e LEFT JOIN users u ON u.id = e.user_id LEFT JOIN devices d ON d.id = e.device_id WHERE e.shop_id = :shop_id';
        $params = [];
        if (($sev = $req->query('severity')) && in_array($sev, ['info', 'warning', 'critical'], true)) {
            $where .= ' AND e.severity = :sev';
            $params['sev'] = $sev;
        }
        [$rows, $total] = $pg->run($t, 'e.*, u.name user_name, d.name device_name', $where, $params);
        return $pg->response(array_map(static fn (array $e): array => ['id' => (int) $e['id'], 'event_type' => $e['event_type'], 'severity' => $e['severity'],
            'user' => $e['user_name'], 'device' => $e['device_name'], 'ip' => $e['ip'], 'user_agent' => $e['user_agent'],
            'details' => Json::tryDecode($e['details'], null), 'created_at' => Clock::iso($e['created_at'])], $rows), $total);
    }
}
