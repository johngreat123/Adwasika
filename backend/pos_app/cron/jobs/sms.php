<?php
/** Runs only the "sms" job (same run-window rules as cron/run.php). Separate cPanel cron line or manual run: php cron/jobs/sms.php [--force] */
declare(strict_types=1);
define('POS_CRON_ONLY', 'sms');
require dirname(__DIR__) . '/run.php';
