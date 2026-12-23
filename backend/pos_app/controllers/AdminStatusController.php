<?php
/** Super Admin system status: health, jobs, outbox (with retry), security events, maintenance, audit log. */

declare(strict_types=1);

final class AdminStatusController extends Controller
{
    public function index(Request $req): Response
    {
        $t0 = microtime(true);
        DB::value('SELECT 1');
        $dbMs = (int) round((microtime(true) - $t0) * 1000);
        $storage = (string) Config::get('app.storage_path');
        $free = @disk_free_space($storage);
        $total = @disk_total_space($storage);
        $lastCron = DB::value("SELECT MAX(finished_at) FROM jobs WHERE status IN ('succeeded','skipped')");
        $cronAge = $lastCron ? Clock::ts() - (int) Clock::toTs((string) $lastCron) : null;
        $ob = DB::one("SELECT SUM(status = 'pending') pending, SUM(status = 'pending' AND next_attempt_at <= :n) due, SUM(status = 'dead_letter') dead,
                              SUM(status = 'sent' AND sent_at >= :d) sent24, MIN(CASE WHEN status = 'pending' THEN next_attempt_at END) oldest FROM outbox",
            ['n' => Clock::now(), 'd' => Clock::plus(-86400)]);
        $jobs = DB::all("SELECT job_name, MAX(CASE WHEN status = 'succeeded' THEN finished_at END) last_ok, MAX(CASE WHEN status = 'failed' THEN finished_at END) last_fail,
                                SUM(status = 'failed' AND created_at >= :d) fails24 FROM jobs GROUP BY job_name ORDER BY job_name", ['d' => Clock::plus(-86400)]);
        return $this->ok([
            'time' => Clock::iso(Clock::now()), 'php' => PHP_VERSION, 'env' => Config::get('app.env'), 'version' => (string) Config::get('app.version', '1.0.0'),
            'database' => ['ok' => true, 'latency_ms' => $dbMs, 'server' => (string) DB::value('SELECT VERSION()')],
            'disk' => ['free_bytes' => $free !== false ? (int) $free : null, 'total_bytes' => $total !== false ? (int) $total : null,
                       'used_percent' => ($free !== false && $total) ? (int) round(100 - $free / $total * 100) : null, 'storage_writable' => is_writable($storage)],
            'cron' => ['last_success_at' => $lastCron ? Clock::iso((string) $lastCron) : null, 'age_seconds' => $cronAge, 'ok' => $cronAge !== null && $cronAge < 900],
            'outbox' => ['pending' => (int) $ob['pending'], 'due' => (int) $ob['due'], 'dead_letter' => (int) $ob['dead'], 'sent_24h' => (int) $ob['sent24'],
                         'oldest_pending_at' => $ob['oldest'] ? Clock::iso($ob['oldest']) : null],
            'jobs' => array_map(static fn (array $j): array => ['job' => $j['job_name'], 'last_success_at' => Clock::iso($j['last_ok']),
                'last_failure_at' => Clock::iso($j['last_fail']), 'failures_24h' => (int) $j['fails24']], $jobs),
            'maintenance' => ['enabled' => Settings::platform('maintenance_mode', false) === true, 'message' => Settings::platform('maintenance_message', null)],
            'extensions' => ['sodium' => extension_loaded('sodium'), 'bcmath' => extension_loaded('bcmath'), 'gd' => extension_loaded('gd'),
                             'intl' => extension_loaded('intl'), 'apcu' => extension_loaded('apcu'), 'openssl' => extension_loaded('openssl')],
            'open_reconciliation_exceptions' => (int) DB::value("SELECT COUNT(*) FROM reconciliation_exceptions WHERE status IN ('open','investigating')"),
        ]);
    }

    private function page(Request $req): array
    {
        $page = max(1, (int) ($req->queryInt('page') ?? 1));
        $per = min(200, max(1, (int) ($req->queryInt('per_page') ?? 50)));
        return [$page, $per, ' LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per)];
    }

    public function jobs(Request $req): Response
    {
        [$page, $per, $limit] = $this->page($req);
        $where = 'WHERE 1=1';
        $params = [];
        if (($s = $req->query('status')) && in_array($s, ['pending', 'running', 'succeeded', 'failed', 'skipped'], true)) {
            $where .= ' AND status = :s';
            $params['s'] = $s;
        }
        if (($n = $req->query('job')) && is_string($n)) {
            $where .= ' AND job_name = :j';
            $params['j'] = $n;
        }
        $total = (int) DB::value("SELECT COUNT(*) FROM jobs $where", $params);
        $rows = DB::all("SELECT id, job_name, run_window, shop_id, status, attempts, error, started_at, finished_at, duration_ms, created_at FROM jobs $where ORDER BY id DESC$limit", $params);
        return Response::paginated(array_map(static fn (array $j): array => [
            'id' => (int) $j['id'], 'job' => $j['job_name'], 'run_window' => $j['run_window'], 'shop_id' => $j['shop_id'] !== null ? (int) $j['shop_id'] : null,
            'status' => $j['status'], 'attempts' => (int) $j['attempts'], 'error' => $j['error'], 'started_at' => Clock::iso($j['started_at']),
            'finished_at' => Clock::iso($j['finished_at']), 'duration_ms' => $j['duration_ms'] !== null ? (int) $j['duration_ms'] : null,
        ], $rows), $page, $per, $total);
    }

    public function outbox(Request $req): Response
    {
        [$page, $per, $limit] = $this->page($req);
        $where = 'WHERE 1=1';
        $params = [];
        if (($s = $req->query('status')) && in_array($s, ['pending', 'processing', 'sent', 'failed', 'dead_letter'], true)) {
            $where .= ' AND status = :s';
            $params['s'] = $s;
        }
        $total = (int) DB::value("SELECT COUNT(*) FROM outbox $where", $params);
        $rows = DB::all("SELECT id, shop_id, topic, status, attempts, max_attempts, next_attempt_at, last_error, created_at, sent_at FROM outbox $where ORDER BY id DESC$limit", $params);
        // Payloads are never returned (they can hold personal data and sealed links).
        return Response::paginated(array_map(static fn (array $o): array => [
            'id' => (int) $o['id'], 'shop_id' => $o['shop_id'] !== null ? (int) $o['shop_id'] : null, 'topic' => $o['topic'], 'status' => $o['status'],
            'attempts' => (int) $o['attempts'], 'max_attempts' => (int) $o['max_attempts'], 'next_attempt_at' => Clock::iso($o['next_attempt_at']),
            'last_error' => $o['last_error'], 'created_at' => Clock::iso($o['created_at']), 'sent_at' => Clock::iso($o['sent_at']),
        ], $rows), $page, $per, $total);
    }

    public function retryOutbox(Request $req): Response
    {
        $id = $req->paramInt('id');
        $adminId = $this->ctx($req)->adminId;
        DB::transaction(static function () use ($id, $adminId): void {
            $n = DB::exec("UPDATE outbox SET status = 'pending', attempts = 0, next_attempt_at = :n, claimed_by = NULL, claimed_until = NULL
                            WHERE id = :id AND status IN ('dead_letter','failed')", ['n' => Clock::now(), 'id' => $id]);
            if ($n === 0) {
                throw new ConflictException('Only failed or dead-letter messages can be retried.', 'STATE_CONFLICT');
            }
            AuditService::logAs('platform_admin', $adminId, null, 'outbox.retried', 'outbox', $id);
        });
        return $this->ok(['id' => $id, 'status' => 'pending'], 'Queued for another attempt');
    }

    public function securityEvents(Request $req): Response
    {
        [$page, $per, $limit] = $this->page($req);
        $where = 'WHERE 1=1';
        $params = [];
        if (($s = $req->query('severity')) && in_array($s, ['info', 'warning', 'critical'], true)) {
            $where .= ' AND e.severity = :s';
            $params['s'] = $s;
        }
        if ($shop = $req->queryInt('shop_id')) {
            $where .= ' AND e.shop_id = :sh';
            $params['sh'] = $shop;
        }
        if (($type = $req->query('type')) && is_string($type)) {
            $where .= ' AND e.event_type = :t';
            $params['t'] = $type;
        }
        $total = (int) DB::value("SELECT COUNT(*) FROM security_events e $where", $params);
        $rows = DB::all("SELECT e.*, s.name shop_name, u.name user_name FROM security_events e LEFT JOIN shops s ON s.id = e.shop_id LEFT JOIN users u ON u.id = e.user_id
                          $where ORDER BY e.id DESC$limit", $params);
        return Response::paginated(array_map(static fn (array $e): array => [
            'id' => (int) $e['id'], 'type' => $e['event_type'], 'severity' => $e['severity'], 'shop' => $e['shop_name'],
            'shop_id' => $e['shop_id'] !== null ? (int) $e['shop_id'] : null, 'user' => $e['user_name'], 'ip' => $e['ip'],
            'details' => Json::tryDecode($e['details'], null), 'created_at' => Clock::iso($e['created_at']),
        ], $rows), $page, $per, $total);
    }

    public function reconciliation(Request $req): Response
    {
        $rows = DB::all("SELECT e.shop_id, s.name shop, e.severity, COUNT(*) n FROM reconciliation_exceptions e JOIN shops s ON s.id = e.shop_id
                          WHERE e.status IN ('open','investigating') GROUP BY e.shop_id, s.name, e.severity ORDER BY n DESC LIMIT 200");
        $runs = DB::all('SELECT r.*, s.name shop FROM reconciliation_runs r LEFT JOIN shops s ON s.id = r.shop_id ORDER BY r.id DESC LIMIT 50');
        return $this->ok([
            'open_by_shop' => array_map(static fn (array $r): array => ['shop_id' => (int) $r['shop_id'], 'shop' => $r['shop'], 'severity' => $r['severity'], 'count' => (int) $r['n']], $rows),
            'recent_runs' => array_map(static fn (array $r): array => [
                'id' => (int) $r['id'], 'shop' => $r['shop'], 'check' => $r['type'], 'status' => $r['status'],
                'started_at' => Clock::iso($r['started_at'] ?? null), 'finished_at' => Clock::iso($r['finished_at'] ?? null),
            ], $runs),
        ]);
    }

    public function maintenance(Request $req): Response
    {
        $in = $this->validate($req, ['enabled' => 'required|boolean', 'message' => 'nullable|string|max:255']);
        $adminId = $this->ctx($req)->adminId;
        DB::transaction(static function () use ($in, $adminId): void {
            Settings::setPlatform('maintenance_mode', $in['enabled'], $adminId);
            Settings::setPlatform('maintenance_message', $in['message'], $adminId);
            AuditService::logAs('platform_admin', $adminId, null, $in['enabled'] ? 'platform.maintenance_on' : 'platform.maintenance_off', 'platform', null, null, $in);
        });
        return $this->ok(['enabled' => $in['enabled'], 'message' => $in['message']], $in['enabled'] ? 'Maintenance mode is ON' : 'Maintenance mode is OFF');
    }

    /** Emergency: sign out every tenant user on the platform (not the admins). */
    public function revokeAllGrants(Request $req): Response
    {
        $in = $this->validate($req, ['reason' => 'required|string|min:5|max:255', 'confirm' => 'required|string|in:SIGN OUT EVERYONE']);
        $adminId = $this->ctx($req)->adminId;
        $n = DB::transaction(static function () use ($in, $adminId): int {
            $n = 0;
            foreach (DB::column('SELECT id FROM shops') as $shopId) {
                $n += TokenService::revokeShopGrants((int) $shopId, null, 'platform_revoke_all');
            }
            AuditService::logAs('platform_admin', $adminId, null, 'platform.grants_revoked', 'platform', null, null, ['grants_revoked' => $n], $in['reason']);
            SecurityEventService::record('platform_revoke_all', 'critical', ['platform_admin_id' => $adminId], ['grants_revoked' => $n, 'reason' => $in['reason']]);
            return $n;
        });
        return $this->ok(['grants_revoked' => $n], "Signed out $n session(s) across all shops");
    }

    public function auditLogs(Request $req): Response
    {
        [$page, $per, $limit] = $this->page($req);
        $where = 'WHERE 1=1';
        $params = [];
        $chain = $req->query('chain', 'platform');
        if ($chain === 'platform') {
            $where .= " AND a.chain_key = 'platform'";
        } elseif ($chain === 'shop') {
            $where .= " AND a.chain_key <> 'platform'";
        }
        if ($chain !== 'platform' && ($shop = $req->queryInt('shop_id'))) {
            $where .= ' AND a.shop_id = :sh';
            $params['sh'] = $shop;
        }
        if (($act = $req->query('action')) && is_string($act)) {
            $where .= ' AND a.action LIKE :a';
            $params['a'] = addcslashes($act, '%_\\') . '%';
        }
        $total = (int) DB::value("SELECT COUNT(*) FROM audit_logs a $where", $params);
        $rows = DB::all("SELECT a.*, s.name shop_name FROM audit_logs a LEFT JOIN shops s ON s.id = a.shop_id $where ORDER BY a.id DESC$limit", $params);
        $names = [];
        foreach ($rows as $r) {
            $k = $r['actor_type'] . ':' . $r['actor_id'];
            if (!isset($names[$k]) && $r['actor_id'] !== null) {
                $names[$k] = match ($r['actor_type']) {
                    'platform_admin' => DB::value('SELECT name FROM platform_admins WHERE id = :id', ['id' => (int) $r['actor_id']]),
                    'user'           => DB::value('SELECT name FROM users WHERE id = :id', ['id' => (int) $r['actor_id']]),
                    default          => null,
                };
            }
        }
        return Response::paginated(array_map(static fn (array $a): array => [
            'id' => (int) $a['id'], 'chain' => $a['chain_key'], 'shop' => $a['shop_name'], 'actor_type' => $a['actor_type'],
            'actor' => $names[$a['actor_type'] . ':' . $a['actor_id']] ?? null, 'impersonated_by' => $a['impersonated_by'] !== null ? (int) $a['impersonated_by'] : null,
            'action' => $a['action'], 'entity_type' => $a['entity_type'], 'entity_id' => $a['entity_id'] !== null ? (int) $a['entity_id'] : null,
            'old' => Json::tryDecode($a['old_values'], null), 'new' => Json::tryDecode($a['new_values'], null), 'reason' => $a['reason'],
            'ip' => $a['ip'], 'created_at' => Clock::iso($a['created_at']),
        ], $rows), $page, $per, $total);
    }
}
