<?php
/**
 * Maintenance mode (Section 11C-13): 503 + Retry-After. Toggled in config or from the
 * Super Admin panel (platform_settings.maintenance_mode). Health, super-admin and
 * operator IPs pass, so the operator can switch it off again. The offline POS keeps
 * selling and queues sales meanwhile.
 */

declare(strict_types=1);

final class MaintenanceMiddleware implements Middleware
{
    public function handle(Request $req, callable $next): Response
    {
        $on = (bool) Config::get('maintenance.enabled', false) || Settings::platform('maintenance_mode', false) === true;
        if ($on && !$this->bypass($req)) {
            $retry = (int) Config::get('maintenance.retry_after', 600);
            throw new ServiceUnavailableException((string) Settings::platform('maintenance_message', 'Scheduled maintenance. Please try again shortly.'),
                'MAINTENANCE', ['retry_after' => $retry], ['Retry-After' => (string) $retry]);
        }
        return $next($req);
    }

    private function bypass(Request $req): bool
    {
        if (str_starts_with($req->path, '/v1/admin/') || $req->path === '/v1/health' || str_starts_with($req->path, '/v1/webhooks/')) {
            return true;
        }
        return in_array($req->ip, (array) Config::get('maintenance.allow_ips', []), true);
    }
}
