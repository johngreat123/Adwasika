<?php
/**
 * The one cron entry point. cPanel → Cron Jobs, every minute:
 *   * * * * *  /usr/local/bin/php /home/USER/pos_app/cron/run.php >> /home/USER/pos_app/storage/logs/cron.log 2>&1
 *
 * Options:
 *   --only=outbox,sms     run just these jobs (names in JobRunner::JOBS)
 *   --force               ignore run windows (run now; used by tests and after an outage)
 *   --quiet               print nothing unless a job failed
 * Refuses to run from the web: it must be invoked by PHP CLI.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/bootstrap.php';

$opts = getopt('', ['only::', 'force', 'quiet']);
if (defined('POS_CRON_ONLY')) {
    $opts['only'] = POS_CRON_ONLY;
}
$only = isset($opts['only']) && $opts['only'] !== false ? array_values(array_filter(array_map('trim', explode(',', (string) $opts['only'])))) : [];
$unknown = array_diff($only, array_keys(JobRunner::JOBS));
if ($unknown !== []) {
    fwrite(STDERR, 'Unknown job(s): ' . implode(', ', $unknown) . "\nKnown: " . implode(', ', array_keys(JobRunner::JOBS)) . "\n");
    exit(2);
}

try {
    $report = (new JobRunner())->tick($only, isset($opts['force']));
} catch (Throwable $e) {
    Logger::exception($e, ['where' => 'cron/run.php']);
    fwrite(STDERR, '[' . gmdate('c') . '] cron failed: ' . $e->getMessage() . "\n");
    exit(1);
}
$failed = array_filter($report, static fn ($r): bool => is_array($r) && ($r['status'] ?? '') === 'failed');
if (!isset($opts['quiet']) || $failed !== []) {
    echo '[' . gmdate('c') . '] ' . Json::encode($report) . "\n";
}
exit($failed === [] ? 0 : 1);
