<?php
/** Runs only the "data_export" job (same run-window rules as cron/run.php). Separate cPanel cron line or manual run: php cron/jobs/data_export.php [--force] */
declare(strict_types=1);
define('POS_CRON_ONLY', 'data_export');
require dirname(__DIR__) . '/run.php';
