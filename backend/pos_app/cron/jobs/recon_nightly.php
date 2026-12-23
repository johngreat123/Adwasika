<?php
/** Runs only the "recon_nightly" job (same run-window rules as cron/run.php). Separate cPanel cron line or manual run: php cron/jobs/recon_nightly.php [--force] */
declare(strict_types=1);
define('POS_CRON_ONLY', 'recon_nightly');
require dirname(__DIR__) . '/run.php';
