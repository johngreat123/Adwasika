<?php
/** Runs only the "recon_15min" job (same run-window rules as cron/run.php). Separate cPanel cron line or manual run: php cron/jobs/recon_15min.php [--force] */
declare(strict_types=1);
define('POS_CRON_ONLY', 'recon_15min');
require dirname(__DIR__) . '/run.php';
