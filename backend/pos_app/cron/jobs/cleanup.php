<?php
/** Runs only the "cleanup" job (same run-window rules as cron/run.php). Separate cPanel cron line or manual run: php cron/jobs/cleanup.php [--force] */
declare(strict_types=1);
define('POS_CRON_ONLY', 'cleanup');
require dirname(__DIR__) . '/run.php';
