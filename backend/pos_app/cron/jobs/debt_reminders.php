<?php
/** Runs only the "debt_reminders" job (same run-window rules as cron/run.php). Separate cPanel cron line or manual run: php cron/jobs/debt_reminders.php [--force] */
declare(strict_types=1);
define('POS_CRON_ONLY', 'debt_reminders');
require dirname(__DIR__) . '/run.php';
