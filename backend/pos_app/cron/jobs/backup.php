<?php
/** Runs only the "backup" job (same run-window rules as cron/run.php). Separate cPanel cron line or manual run: php cron/jobs/backup.php [--force] */
declare(strict_types=1);
define('POS_CRON_ONLY', 'backup');
require dirname(__DIR__) . '/run.php';
