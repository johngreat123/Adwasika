<?php
/** Runs only the "billing_sweep" job (same run-window rules as cron/run.php). Separate cPanel cron line or manual run: php cron/jobs/billing_sweep.php [--force] */
declare(strict_types=1);
define('POS_CRON_ONLY', 'billing_sweep');
require dirname(__DIR__) . '/run.php';
