<?php
/**
 * Cron job runner (one cPanel cron line, every minute: php cron/run.php).
 *
 * Every scheduled job has a run window (e.g. "2026-12-22T10:15" for a 15-minute job, "2026-12-22" for a daily job).
 * jobs(job_name, run_window) is UNIQUE, so a window runs at most once even if two cron processes overlap.
 * A global lock in job_locks stops two ticks running at the same time; a stale lock (crashed tick) expires after lock_ttl_seconds.
 * Each tick is time-boxed (jobs.max_runtime_seconds) so shared hosting never kills it half-way.
 * A failed window is retried on the next tick, up to 3 attempts.
 */

declare(strict_types=1);

final class JobRunner
{
    /** name => [schedule, method]. Schedules: "every:N" minutes, or "daily:HH:MM" (Africa/Accra = UTC). */
    public const JOBS = [
        'outbox'            => ['every:1',      'outbox'],
        'sms'               => ['every:1',      'sms'],
        'data_export'       => ['manual',       'exports'],
        'recon_15min'       => ['every:15',     'recon15'],
        'fraud_scan'        => ['every:15',     'fraud'],
        'recon_hourly'      => ['every:60',     'reconHourly'],
        'billing_sweep'     => ['every:60',     'billing'],
        'export_expire'     => ['every:60',     'exportExpire'],
        'recon_daily'       => ['daily:01:00',  'reconDaily'],
        'backup'            => ['daily:01:30',  'backup'],
        'recon_nightly'     => ['daily:02:00',  'reconNightly'],
        'cleanup'           => ['daily:03:00',  'cleanup'],
        'debt_reminders'    => ['daily:08:00',  'debtReminders'],
    ];

    private const MAX_ATTEMPTS = 3;

    private float $deadline;
    private string $owner;
    /** @var array<string,array> */
    private array $report = [];

    public function __construct(?float $maxSeconds = null)
    {
        $this->deadline = microtime(true) + ($maxSeconds ?? (float) Config::get('jobs.max_runtime_seconds', 50));
        $this->owner = gethostname() . ':' . getmypid() . ':' . bin2hex(random_bytes(3));
    }

    public function timeLeft(): float
    {
        return $this->deadline - microtime(true);
    }

    /** Run everything that is due. $only limits the tick to some job names (used by the per-job cron scripts and tests). */
    public function tick(array $only = [], bool $force = false): array
    {
        if (!$this->lock('cron_tick')) {
            return ['skipped' => 'another tick is running'];
        }
        try {
            foreach (self::JOBS as $name => [$schedule, $method]) {
                if ($only !== [] && !in_array($name, $only, true)) {
                    continue;
                }
                if ($this->timeLeft() < 3) {
                    $this->report[$name] = ['status' => 'deferred'];
                    continue;
                }
                if ($schedule === 'manual') {
                    $this->runManual($name, $method);
                    continue;
                }
                $window = $force ? 'forced:' . gmdate('Ymd\THis') . ':' . bin2hex(random_bytes(3)) : self::window($schedule, Clock::ts());
                if ($window === null) {
                    continue;
                }
                $this->runWindow($name, $window, $method);
                $this->heartbeatLock('cron_tick');
            }
        } finally {
            $this->unlock('cron_tick');
        }
        return $this->report;
    }

    /** The current run window for a schedule, or null when a daily job is not yet due today. */
    public static function window(string $schedule, int $ts): ?string
    {
        [$kind, $arg] = explode(':', $schedule, 2) + [1 => ''];
        if ($kind === 'every') {
            $n = max(1, (int) $arg) * 60;
            return gmdate('Y-m-d\TH:i', intdiv($ts, $n) * $n);
        }
        if ($kind === 'daily') {
            $at = strtotime(gmdate('Y-m-d', $ts) . ' ' . $arg . ':00 UTC');
            return $ts >= $at ? gmdate('Y-m-d', $ts) : null;
        }
        return null;
    }

    // ------------------------------------------------------------------ claiming

    private function claim(string $name, string $window): ?int
    {
        $now = Clock::now();
        $id = DB::insert('jobs', ['job_name' => $name, 'run_window' => $window, 'status' => 'running', 'attempts' => 1, 'started_at' => $now], true);
        if ($id > 0) {
            return $id;
        }
        $row = DB::one('SELECT id, status, attempts, started_at FROM jobs WHERE job_name = :n AND run_window = :w', ['n' => $name, 'w' => $window]);
        if ($row === null || (int) $row['attempts'] >= self::MAX_ATTEMPTS) {
            return null;
        }
        $staleBefore = Clock::plus(-(int) Config::get('jobs.lock_ttl_seconds', 120));
        $n = DB::exec("UPDATE jobs SET status = 'running', attempts = attempts + 1, started_at = :now, error = NULL
                       WHERE id = :id AND (status IN ('pending','failed') OR (status = 'running' AND started_at < :stale))",
            ['now' => $now, 'id' => (int) $row['id'], 'stale' => $staleBefore]);
        return $n === 1 ? (int) $row['id'] : null;
    }

    private function finish(int $jobId, string $status, mixed $output, ?string $error = null, ?string $cursor = null): void
    {
        $started = DB::value('SELECT started_at FROM jobs WHERE id = :id', ['id' => $jobId]);
        $ms = $started !== null ? max(0, (int) round((microtime(true) - (float) Clock::toTs((string) $started)) * 1000)) : null;
        DB::exec('UPDATE jobs SET status = :s, output = :o, error = :e, cursor_state = :c, finished_at = :f, duration_ms = :d WHERE id = :id', [
            's' => $status, 'o' => $output === null ? null : mb_substr(Json::encode($output), 0, 60000), 'e' => $error !== null ? mb_substr($error, 0, 1000) : null,
            'c' => $cursor, 'f' => Clock::now(), 'd' => $ms, 'id' => $jobId,
        ]);
    }

    private function runWindow(string $name, string $window, string $method): void
    {
        $jobId = $this->claim($name, $window);
        if ($jobId === null) {
            return;
        }
        $this->execute($name, $jobId, fn (): mixed => $this->{$method}());
    }

    /** Manually queued jobs (data exports): pending rows, oldest first, resumable across ticks via cursor_state. */
    private function runManual(string $name, string $method): void
    {
        $rows = DB::all("SELECT id, run_window FROM jobs WHERE job_name = :n AND (status = 'pending' OR (status = 'failed' AND attempts < :m)) ORDER BY id LIMIT 3",
            ['n' => $name, 'm' => self::MAX_ATTEMPTS]);
        foreach ($rows as $r) {
            if ($this->timeLeft() < 5) {
                break;
            }
            $jobId = $this->claim($name, (string) $r['run_window']);
            if ($jobId === null) {
                continue;
            }
            $this->execute($name . '#' . $jobId, $jobId, fn (): mixed => $this->{$method}($jobId));
        }
    }

    private function execute(string $label, int $jobId, callable $fn): void
    {
        try {
            $out = $fn();
            if (is_array($out) && ($out['__resume'] ?? false) === true) {
                // Not finished inside this tick: hand back to the queue without using up an attempt.
                DB::exec("UPDATE jobs SET status = 'pending', attempts = GREATEST(attempts - 1, 0), output = :o WHERE id = :id",
                    ['o' => Json::encode($out), 'id' => $jobId]);
                $this->report[$label] = ['status' => 'resume', 'output' => $out];
                return;
            }
            $this->finish($jobId, 'succeeded', $out);
            $this->report[$label] = ['status' => 'succeeded', 'output' => $out];
        } catch (Throwable $e) {
            if (DB::inTransaction()) {
                DB::pdo()->rollBack();
            }
            Logger::exception($e, ['job' => $label]);
            $this->finish($jobId, 'failed', null, get_class($e) . ': ' . $e->getMessage());
            $this->report[$label] = ['status' => 'failed', 'error' => $e->getMessage()];
        }
    }

    // ------------------------------------------------------------------ locks

    private function lock(string $name): bool
    {
        $ttl = (int) Config::get('jobs.lock_ttl_seconds', 120);
        $now = Clock::now();
        DB::exec('DELETE FROM job_locks WHERE lock_name = :n AND expires_at < :now', ['n' => $name, 'now' => $now]);
        DB::exec('INSERT IGNORE INTO job_locks (lock_name, owner, acquired_at, expires_at, heartbeat_at) VALUES (:n, :o, :a, :e, :a)',
            ['n' => $name, 'o' => $this->owner, 'a' => $now, 'e' => Clock::plus($ttl)]);
        return DB::value('SELECT owner FROM job_locks WHERE lock_name = :n', ['n' => $name]) === $this->owner;
    }

    private function heartbeatLock(string $name): void
    {
        DB::exec('UPDATE job_locks SET heartbeat_at = :h, expires_at = :e WHERE lock_name = :n AND owner = :o',
            ['h' => Clock::now(), 'e' => Clock::plus((int) Config::get('jobs.lock_ttl_seconds', 120)), 'n' => $name, 'o' => $this->owner]);
    }

    private function unlock(string $name): void
    {
        DB::exec('DELETE FROM job_locks WHERE lock_name = :n AND owner = :o', ['n' => $name, 'o' => $this->owner]);
    }

    // ------------------------------------------------------------------ jobs

    private function outbox(): array
    {
        return OutboxWorker::run((int) Config::get('jobs.outbox_batch', 20), $this->deadline - 2, $this->owner);
    }

    private function sms(): array
    {
        [$sent, $failed] = SmsService::sendDue(50);
        return ['sent' => $sent, 'failed' => $failed];
    }

    private function exports(int $jobId): array
    {
        $payload = Json::decode((string) DB::value('SELECT payload FROM jobs WHERE id = :id', ['id' => $jobId])) ?? [];
        $exportId = (int) ($payload['export_id'] ?? 0);
        if ($exportId <= 0) {
            throw new RuntimeException('Export job has no export_id');
        }
        $done = ExportService::build($exportId, $this->deadline - 3);
        return $done ? ['export_id' => $exportId, 'done' => true] : ['export_id' => $exportId, '__resume' => true];
    }

    private function recon15(): array
    {
        return ReconciliationService::runSchedule('15min');
    }

    private function reconHourly(): array
    {
        return ReconciliationService::runSchedule('hourly');
    }

    private function reconDaily(): array
    {
        return ReconciliationService::runSchedule('daily');
    }

    private function reconNightly(): array
    {
        return ReconciliationService::runSchedule('nightly');
    }

    private function fraud(): array
    {
        $out = [];
        foreach (array_map('intval', DB::column("SELECT id FROM shops WHERE status = 'active' ORDER BY id")) as $sid) {
            if ($this->timeLeft() < 3) {
                $out['deferred_from_shop'] = $sid;
                break;
            }
            $r = FraudService::scan($sid);
            $out[$sid] = is_array($r) ? ($r['created'] ?? $r) : $r;
        }
        return $out;
    }

    private function billing(): array
    {
        return BillingService::sweep();
    }

    private function exportExpire(): array
    {
        return ['expired' => ExportService::expire()];
    }

    private function backup(): array
    {
        if (!Config::get('backup.enabled', true)) {
            return ['skipped' => 'backups disabled in config'];
        }
        return BackupService::run();
    }

    private function cleanup(): array
    {
        $now = Clock::now();
        $keepGrants = (int) Config::get('jobs.cleanup_keep_revoked_grants_days', 90);
        $hb = (int) Config::get('jobs.heartbeats_keep_days', 7);
        $n = [];
        $n['auth_nonces'] = DB::exec('DELETE FROM auth_nonces WHERE expires_at < :n', ['n' => $now]);
        $n['idempotency_keys'] = DB::exec('DELETE FROM idempotency_keys WHERE expires_at < :n', ['n' => $now]);
        $n['one_time_tokens'] = DB::exec('DELETE FROM one_time_tokens WHERE expires_at < :d', ['d' => Clock::plus(-7 * 86400)]);
        $n['rate_limits'] = DB::exec('DELETE FROM rate_limits WHERE updated_at < :d AND (blocked_until IS NULL OR blocked_until < :n)',
            ['d' => Clock::plus(-86400), 'n' => $now]);
        $n['auth_tokens'] = DB::exec('DELETE FROM auth_tokens WHERE (revoked_at IS NOT NULL AND revoked_at < :d) OR absolute_expires_at < :d',
            ['d' => Clock::plus(-$keepGrants * 86400)]);
        $n['device_heartbeats'] = DB::exec('DELETE FROM device_heartbeats WHERE received_at < :d', ['d' => Clock::plus(-$hb * 86400)]);
        $n['outbox'] = DB::exec("DELETE FROM outbox WHERE status = 'sent' AND sent_at < :d", ['d' => Clock::plus(-30 * 86400)]);
        $n['notifications'] = DB::exec('DELETE FROM notifications WHERE read_at IS NOT NULL AND read_at < :d', ['d' => Clock::plus(-90 * 86400)]);
        $n['jobs'] = DB::exec("DELETE FROM jobs WHERE finished_at IS NOT NULL AND finished_at < :d AND job_name IN ('outbox','sms','recon_15min','fraud_scan')",
            ['d' => Clock::plus(-14 * 86400)]);
        $n['jobs_old'] = DB::exec('DELETE FROM jobs WHERE finished_at IS NOT NULL AND finished_at < :d', ['d' => Clock::plus(-120 * 86400)]);
        // Temporary upload/export work files older than a day.
        $tmp = (string) Config::get('app.private_path') . '/tmp';
        $removed = 0;
        if (is_dir($tmp)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
                if ($f->isFile() && $f->getMTime() < time() - 86400) {
                    @unlink($f->getPathname());
                    $removed++;
                }
            }
        }
        $n['tmp_files'] = $removed;
        return $n;
    }

    /**
     * Debt reminders by SMS (shop setting debt_reminders): N days before the due date, on the due date,
     * then every N days while overdue, at most max_reminders per debt cycle. The oldest unpaid debt (FIFO) sets the due date.
     */
    private function debtReminders(): array
    {
        $today = Clock::today();
        $queued = 0;
        $skipped = 0;
        $shops = DB::all("SELECT id, name, phone FROM shops WHERE status = 'active' ORDER BY id");
        foreach ($shops as $shop) {
            $sid = (int) $shop['id'];
            $cfg = (array) Settings::get($sid, 'debt_reminders', Settings::DEFAULTS['debt_reminders']) + Settings::DEFAULTS['debt_reminders'];
            $sms = (array) Settings::get($sid, 'sms', Settings::DEFAULTS['sms']);
            if (empty($cfg['enabled']) || empty($sms['enabled'])) {
                continue;
            }
            $customers = DB::all('SELECT id, name, phone, debt_balance FROM customers WHERE shop_id = :s AND deleted_at IS NULL AND debt_balance > 0 AND phone IS NOT NULL', ['s' => $sid]);
            foreach ($customers as $c) {
                $due = self::oldestUnpaidDue($sid, (int) $c['id'], Money::toPesewas($c['debt_balance']));
                if ($due === null) {
                    continue;
                }
                $days = (int) round((strtotime($today . ' UTC') - strtotime($due . ' UTC')) / 86400);
                $send = ($days === -(int) $cfg['days_before'])
                    || ($days === 0 && !empty($cfg['on_due_date']))
                    || ($days > 0 && (int) $cfg['every_n_days_overdue'] > 0 && $days % (int) $cfg['every_n_days_overdue'] === 0);
                if (!$send) {
                    continue;
                }
                $sentBefore = (int) DB::value("SELECT COUNT(*) FROM sms_queue WHERE shop_id = :s AND purpose = 'debt_reminder' AND dedupe_key LIKE :k",
                    ['s' => $sid, 'k' => 'debt_rem:' . $sid . ':' . $c['id'] . ':' . $due . ':%']);
                if ($sentBefore >= (int) $cfg['max_reminders']) {
                    $skipped++;
                    continue;
                }
                $amount = Money::format(Money::toPesewas($c['debt_balance']));
                $when = $days < 0 ? 'due on ' . date('j M', strtotime($due)) : ($days === 0 ? 'due today' : 'overdue since ' . date('j M', strtotime($due)));
                $msg = 'Dear ' . mb_substr((string) $c['name'], 0, 30) . ', your balance with ' . $shop['name'] . ' is GHS ' . $amount . ', ' . $when
                    . '. Please pay at our warehouse or by MoMo.' . ($shop['phone'] ? ' Call ' . $shop['phone'] . '.' : '') . ' Thank you.';
                try {
                    SmsService::queue($sid, (string) $c['phone'], $msg, 'debt_reminder', 'customer', (int) $c['id'], 'debt_rem:' . $sid . ':' . $c['id'] . ':' . $due . ':' . $today);
                    $queued++;
                } catch (ValidationException | UnprocessableException) {
                    $skipped++;
                }
            }
        }
        return ['queued' => $queued, 'skipped' => $skipped];
    }

    /** Walk the customer's debts oldest-due first; payments clear the oldest first. Returns the due date still (partly) unpaid. */
    public static function oldestUnpaidDue(int $shopId, int $customerId, int $balancePesewas): ?string
    {
        $debts = DB::all('SELECT amount, due_date FROM customer_debts WHERE shop_id = :s AND customer_id = :c ORDER BY due_date, id', ['s' => $shopId, 'c' => $customerId]);
        $total = array_sum(array_map(static fn (array $d): int => Money::toPesewas($d['amount']), $debts));
        $paid = max(0, $total - $balancePesewas);
        foreach ($debts as $d) {
            $amt = Money::toPesewas($d['amount']);
            if ($paid >= $amt) {
                $paid -= $amt;
                continue;
            }
            return (string) $d['due_date'];
        }
        return null;
    }
}
