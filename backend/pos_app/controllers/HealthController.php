<?php
/**
 * GET /v1/health — uptime probe (Section 11C-13).
 * Without ?token= (or with a wrong one): {status} only. With the configured health token:
 * DB latency, migrations, disk, cron freshness, outbox backlog, failed jobs, extensions.
 */

declare(strict_types=1);

final class HealthController extends Controller
{
    public function show(Request $req): Response
    {
        $checks = [];
        $status = 'ok';
        $t0 = microtime(true);
        try {
            DB::value('SELECT 1');
            $checks['database'] = ['ok' => true, 'latency_ms' => (int) round((microtime(true) - $t0) * 1000)];
        } catch (Throwable $e) {
            Logger::exception($e, ['where' => 'health']);
            $checks['database'] = ['ok' => false];
            $status = 'down';
        }
        $token = (string) Config::get('health.token', '');
        $given = (string) ($req->query('token') ?? $req->header('x-health-token') ?? '');
        $detailed = $token !== '' && !str_starts_with($token, 'CHANGE_ME') && $given !== '' && hash_equals($token, $given);

        if ($detailed && $status !== 'down') {
            $storage = (string) Config::get('app.storage_path');
            $free = @disk_free_space($storage);
            $total = @disk_total_space($storage);
            $usedPct = ($free !== false && $total) ? (int) round(100 - ($free / $total * 100)) : null;
            $diskWarn = (int) Config::get('health.disk_warn_percent', 85);
            $checks['disk'] = ['ok' => $usedPct === null || $usedPct < $diskWarn, 'used_percent' => $usedPct];
            $checks['storage_writable'] = ['ok' => is_writable($storage)];

            $lastCron = DB::value("SELECT MAX(finished_at) FROM jobs WHERE status IN ('succeeded','skipped')");
            $cronAge = $lastCron ? Clock::ts() - (int) Clock::toTs((string) $lastCron) : null;
            $checks['cron'] = ['ok' => $cronAge !== null && $cronAge < 900, 'last_success_at' => $lastCron ? Clock::iso((string) $lastCron) : null, 'age_seconds' => $cronAge];

            $ob = DB::one("SELECT SUM(status = 'pending' AND next_attempt_at <= :n) AS due, SUM(status = 'dead_letter') AS dead,
                                  MIN(CASE WHEN status = 'pending' THEN next_attempt_at END) AS oldest
                             FROM outbox", ['n' => Clock::now()]);
            $oldestAge = $ob['oldest'] ? max(0, Clock::ts() - (int) Clock::toTs($ob['oldest'])) : 0;
            $checks['outbox'] = ['ok' => $oldestAge < 1800 && (int) $ob['dead'] === 0, 'due' => (int) $ob['due'], 'dead_letter' => (int) $ob['dead'], 'oldest_due_age_seconds' => $oldestAge];

            $failed = (int) DB::value("SELECT COUNT(*) FROM jobs WHERE status = 'failed' AND created_at > :d", ['d' => Clock::plus(-86400)]);
            $checks['jobs'] = ['ok' => $failed === 0, 'failed_24h' => $failed];

            $checks['extensions'] = ['ok' => extension_loaded('pdo_mysql') && extension_loaded('openssl') && extension_loaded('mbstring'),
                'sodium' => extension_loaded('sodium'), 'bcmath' => extension_loaded('bcmath'), 'gd' => extension_loaded('gd'),
                'intl' => extension_loaded('intl'), 'apcu' => extension_loaded('apcu')];
            $checks['maintenance'] = ['ok' => true, 'enabled' => (bool) Config::get('maintenance.enabled', false) || Settings::platform('maintenance_mode', false) === true];

            foreach ($checks as $c) {
                if (!$c['ok']) {
                    $status = 'degraded';
                }
            }
        }
        $body = ['status' => $status, 'time' => Clock::iso(Clock::now())];
        if ($detailed) {
            $body += ['version' => (string) Config::get('app.version', '1.0.0'), 'php' => PHP_VERSION, 'env' => Config::get('app.env'), 'checks' => $checks];
        }
        return Response::json($body, $status === 'down' ? 503 : 200, $status === 'ok' ? 'OK' : ucfirst($status));
    }
}
