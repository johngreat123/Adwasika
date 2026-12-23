<?php
/** Runs only the "recon_hourly" job (same run-window rules as cron/run.php). Separate cPanel cron line or manual run: php cron/jobs/recon_hourly.php [--force] */
declare(strict_types=1);
define('POS_CRON_ONLY', 'recon_hourly');
require dirname(__DIR__) . '/run.php';
