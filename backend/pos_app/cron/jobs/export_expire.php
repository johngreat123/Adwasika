<?php
/** Runs only the "export_expire" job (same run-window rules as cron/run.php). Separate cPanel cron line or manual run: php cron/jobs/export_expire.php [--force] */
declare(strict_types=1);
define('POS_CRON_ONLY', 'export_expire');
require dirname(__DIR__) . '/run.php';
