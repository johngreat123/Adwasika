<?php
/** Reconciliation dashboard: summary, runs, on-demand run, exceptions with drill-down and the resolution workflow. */

declare(strict_types=1);

final class ReconciliationController extends Controller
{
    /** Where the UI should send the user to see the source record. */
    private static function link(array $e): ?string
    {
        $id = $e['entity_id'];
        return match ($e['entity_type']) {
            'sale' => '/sales?id=' . $id,
            'shift' => '/shifts?id=' . $id,
            'product_stock' => '/inventory?product=' . $id . '&location=' . $e['location_id'],
            'stock_transfer' => '/transfers?id=' . $id,
            'customer' => '/customers?id=' . $id,
            'supplier_invoice' => '/purchasing?invoice=' . $id,
            'device' => '/settings/devices',
            'provider_statement_line', 'sale_payment' => '/controls?tab=settlement',
            'daily_sales_summary' => '/reports?key=sales_summary',
            default => null,
        };
    }

    private function present(array $e): array
    {
        return [
            'id' => (int) $e['id'], 'run_id' => $e['run_id'] !== null ? (int) $e['run_id'] : null, 'type' => $e['type'],
            'type_label' => ReconciliationService::TYPES[$e['type']][1] ?? $e['type'], 'number' => ReconciliationService::TYPES[$e['type']][0] ?? null,
            'severity' => $e['severity'], 'entity_type' => $e['entity_type'], 'entity_id' => $e['entity_id'] !== null ? (int) $e['entity_id'] : null,
            'location_id' => $e['location_id'] !== null ? (int) $e['location_id'] : null, 'location' => $e['location'] ?? null,
            'expected' => $e['expected'], 'actual' => $e['actual'], 'difference' => $e['difference'], 'details' => Json::tryDecode($e['details'], null),
            'status' => $e['status'], 'resolution_note' => $e['resolution_note'], 'resolved_by' => $e['resolver'] ?? null, 'resolved_at' => Clock::iso($e['resolved_at']),
            'resolution_ref_type' => $e['resolution_ref_type'], 'resolution_ref_id' => $e['resolution_ref_id'] !== null ? (int) $e['resolution_ref_id'] : null,
            'first_seen_at' => Clock::iso($e['first_seen_at']), 'last_seen_at' => Clock::iso($e['last_seen_at']),
            'age_days' => (int) floor((Clock::ts() - (int) Clock::toTs((string) $e['first_seen_at'])) / 86400), 'link' => self::link($e),
        ];
    }

    public function summary(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        [$frag, $p] = $ctx->locationFilter('e.location_id');
        $scope = "(e.location_id IS NULL OR $frag)";
        $byType = [];
        foreach (ReconciliationService::TYPES as $type => [$n, $label, $sched]) {
            $byType[$type] = ['type' => $type, 'number' => $n, 'label' => $label, 'schedule' => $sched, 'open' => 0, 'critical' => 0, 'warning' => 0, 'info' => 0,
                'last_run' => null];
        }
        foreach ($t->all("SELECT e.type, e.severity, COUNT(*) n FROM reconciliation_exceptions e WHERE e.shop_id = :shop_id AND e.status IN ('open','investigating') AND $scope
                          GROUP BY e.type, e.severity", $p) as $r) {
            if (isset($byType[$r['type']])) {
                $byType[$r['type']][$r['severity']] += (int) $r['n'];
                $byType[$r['type']]['open'] += (int) $r['n'];
            }
        }
        foreach ($t->all('SELECT r.type, r.status, r.finished_at, r.checked_count, r.exception_count FROM reconciliation_runs r
                          JOIN (SELECT type, MAX(id) id FROM reconciliation_runs WHERE shop_id = :shop_id GROUP BY type) x ON x.id = r.id WHERE r.shop_id = :shop_id') as $r) {
            if (isset($byType[$r['type']])) {
                $byType[$r['type']]['last_run'] = ['status' => $r['status'], 'finished_at' => Clock::iso($r['finished_at']), 'checked' => (int) $r['checked_count'], 'exceptions' => (int) $r['exception_count']];
            }
        }
        $ageing = $t->one("SELECT SUM(e.first_seen_at >= :d1) d0_1, SUM(e.first_seen_at < :d1b AND e.first_seen_at >= :d7) d1_7, SUM(e.first_seen_at < :d7b) d7_plus
                           FROM reconciliation_exceptions e WHERE e.shop_id = :shop_id AND e.status IN ('open','investigating') AND $scope",
            $p + ['d1' => Clock::plus(-86400), 'd1b' => Clock::plus(-86400), 'd7' => Clock::plus(-7 * 86400), 'd7b' => Clock::plus(-7 * 86400)]);
        $byLocation = array_map(static fn (array $r): array => ['location_id' => $r['location_id'] !== null ? (int) $r['location_id'] : null, 'location' => $r['name'] ?? 'Shop-wide', 'open' => (int) $r['n']],
            $t->all("SELECT e.location_id, l.name, COUNT(*) n FROM reconciliation_exceptions e LEFT JOIN locations l ON l.id = e.location_id
                     WHERE e.shop_id = :shop_id AND e.status IN ('open','investigating') AND $scope GROUP BY e.location_id, l.name ORDER BY n DESC", $p));
        return $this->ok([
            'types' => array_values($byType),
            'open_total' => array_sum(array_column($byType, 'open')), 'critical_total' => array_sum(array_column($byType, 'critical')),
            'ageing' => ['under_1_day' => (int) ($ageing['d0_1'] ?? 0), 'days_1_7' => (int) ($ageing['d1_7'] ?? 0), 'over_7_days' => (int) ($ageing['d7_plus'] ?? 0)],
            'by_location' => $byLocation,
            'fraud_open' => (int) $t->value("SELECT COUNT(*) FROM fraud_alerts WHERE shop_id = :shop_id AND status IN ('open','escalated')"),
        ]);
    }

    public function runs(Request $req): Response
    {
        $t = $this->tenant($req);
        $pg = Paginator::fromRequest($req, ['started_at' => 'r.id'], '-started_at');
        $where = 'FROM reconciliation_runs r LEFT JOIN users u ON u.id = r.triggered_user_id WHERE r.shop_id = :shop_id';
        $params = [];
        if (($type = $req->query('type')) && isset(ReconciliationService::TYPES[$type])) {
            $where .= ' AND r.type = :type';
            $params['type'] = $type;
        }
        [$rows, $total] = $pg->run($t, 'r.*, u.name user_name', $where, $params);
        return $pg->response(array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'type' => $r['type'], 'label' => ReconciliationService::TYPES[$r['type']][1] ?? $r['type'], 'status' => $r['status'],
            'checked' => (int) $r['checked_count'], 'exceptions' => (int) $r['exception_count'], 'triggered_by' => $r['triggered_by'], 'user' => $r['user_name'],
            'started_at' => Clock::iso($r['started_at']), 'finished_at' => Clock::iso($r['finished_at']), 'error' => $r['error'],
        ], $rows), $total);
    }

    public function run(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $in = $this->validate($req, ['type' => 'nullable|string|max:48', 'days' => 'nullable|integer|min:1|max:400']);
        $types = $in['type'] !== null ? [$in['type']] : array_keys(array_filter(ReconciliationService::TYPES, static fn ($v, $k) => $k !== 'subscription_payments', ARRAY_FILTER_USE_BOTH));
        $out = [];
        foreach ($types as $type) {
            if (!isset(ReconciliationService::TYPES[$type]) || $type === 'subscription_payments') {
                throw ValidationException::field('type', 'Unknown or platform-only reconciliation.');
            }
            $out[] = ['type' => $type] + ReconciliationService::run($ctx->shopId, $type, 'user', $ctx->userIdOrFail(), $in['days'] !== null ? ['days' => $in['days']] : []);
        }
        AuditService::log($ctx, 'recon.run', 'reconciliation', null, null, ['types' => $types]);
        return $this->ok($out, count($out) === 1 ? 'Check finished' : 'All checks finished');
    }

    public function exceptions(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $pg = Paginator::fromRequest($req, ['last_seen' => 'e.last_seen_at', 'first_seen' => 'e.first_seen_at', 'severity' => 'e.severity'], '-last_seen');
        [$frag, $params] = $ctx->locationFilter('e.location_id');
        $where = "FROM reconciliation_exceptions e LEFT JOIN locations l ON l.id = e.location_id LEFT JOIN users u ON u.id = e.resolved_by
                  WHERE e.shop_id = :shop_id AND (e.location_id IS NULL OR $frag)";
        $status = $req->query('status', 'active');
        if ($status === 'active') {
            $where .= " AND e.status IN ('open','investigating')";
        } elseif (in_array($status, ['open', 'investigating', 'resolved', 'ignored'], true)) {
            $where .= ' AND e.status = :st';
            $params['st'] = $status;
        }
        if (($type = $req->query('type')) && isset(ReconciliationService::TYPES[$type])) {
            $where .= ' AND e.type = :type';
            $params['type'] = $type;
        }
        if (($sev = $req->query('severity')) && in_array($sev, ['info', 'warning', 'critical'], true)) {
            $where .= ' AND e.severity = :sev';
            $params['sev'] = $sev;
        }
        if ($lid = $req->queryInt('location_id')) {
            $where .= ' AND e.location_id = :lid';
            $params['lid'] = $lid;
        }
        [$rows, $total] = $pg->run($t, 'e.*, l.name location, u.name resolver', $where, $params);
        return $pg->response(array_map(fn (array $e): array => $this->present($e), $rows), $total);
    }

    public function exception(Request $req): Response
    {
        $t = $this->tenant($req);
        $e = $t->one('SELECT e.*, l.name location, u.name resolver FROM reconciliation_exceptions e LEFT JOIN locations l ON l.id = e.location_id
                      LEFT JOIN users u ON u.id = e.resolved_by WHERE e.shop_id = :shop_id AND e.id = :id', ['id' => $req->paramInt('id')]);
        if ($e === null) {
            throw new NotFoundException('Exception not found');
        }
        if ($e['location_id'] !== null) {
            $this->ctx($req)->requireLocation((int) $e['location_id']);
        }
        return $this->ok($this->present($e));
    }

    public function setStatus(Request $req): Response
    {
        $ctx = $this->ctx($req);
        $t = $this->tenant($req);
        $e = $t->findOrFail('reconciliation_exceptions', $req->paramInt('id'), 'Exception');
        $in = $this->validate($req, ['status' => 'required|string|in:open,investigating,resolved,ignored', 'note' => 'nullable|string|max:500',
            'resolution_ref_type' => 'nullable|string|max:32', 'resolution_ref_id' => 'nullable|id']);
        if (in_array($in['status'], ['resolved', 'ignored'], true) && ($in['note'] === null || mb_strlen($in['note']) < 5)) {
            throw ValidationException::field('note', 'Explain how it was resolved (for example the adjustment or reversal that corrected it).');
        }
        DB::transaction(function () use ($ctx, $t, $e, $in): void {
            $closing = in_array($in['status'], ['resolved', 'ignored'], true);
            $extra = ['resolution_note' => $in['note'] ?? $e['resolution_note']];
            if ($closing) {
                $extra += ['resolved_by' => $ctx->userIdOrFail(), 'resolved_at' => Clock::now(), 'open_marker' => null,
                    'resolution_ref_type' => $in['resolution_ref_type'], 'resolution_ref_id' => $in['resolution_ref_id']];
            } elseif ($in['status'] === 'open' && $e['status'] === 'ignored') {
                // Re-opening: only one open exception per fingerprint may exist.
                if ($t->value('SELECT id FROM reconciliation_exceptions WHERE shop_id = :shop_id AND fingerprint = :f AND open_marker = 1', ['f' => $e['fingerprint']]) !== null) {
                    throw new ConflictException('A newer open exception already tracks this issue.', 'ALREADY_OPEN');
                }
                $extra += ['open_marker' => 1, 'resolved_by' => null, 'resolved_at' => null];
            }
            StateMachine::transition($t, 'reconciliation_exceptions', (int) $e['id'], (string) $e['status'], $in['status'], $extra);
            AuditService::log($ctx, 'recon.exception_' . $in['status'], 'reconciliation_exception', (int) $e['id'], ['status' => $e['status']], ['status' => $in['status']], $in['note']);
        });
        $row = $t->one('SELECT e.*, l.name location, u.name resolver FROM reconciliation_exceptions e LEFT JOIN locations l ON l.id = e.location_id
                        LEFT JOIN users u ON u.id = e.resolved_by WHERE e.shop_id = :shop_id AND e.id = :id', ['id' => (int) $e['id']]);
        return $this->ok($this->present($row), 'Exception updated');
    }
}
