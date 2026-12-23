<?php
/** Runs only the "fraud_scan" job (same run-window rules as cron/run.php). Separate cPanel cron line or manual run: php cron/jobs/fraud_scan.php [--force] */
declare(strict_types=1);
define('POS_CRON_ONLY', 'fraud_scan');
require dirname(__DIR__) . '/run.php';
