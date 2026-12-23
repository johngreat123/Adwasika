<?php
/**
 * Live updates (SSE): ticket, stream, a change made elsewhere arrives as an event, bad/expired
 * tickets refused, revoked sign-in refused, no values leak.
 *
 *   php tests/smoke/live_events.php [api-base]
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap.php';
require __DIR__ . '/ApiClient.php';
require __DIR__ . '/Smoke.php';

$base = $argv[1] ?? 'http://localhost/pos/backend/public_html/api';
$shop = 'melcom-demo';
DB::exec("DELETE FROM rate_limits WHERE bucket LIKE 'login%' OR bucket = 'fail:login'");

function login(string $base, string $shop, string $email): ApiClient
{
    $c = new ApiClient($base);
    $r = $c->call('POST', '/v1/auth/login', ['shop' => $shop, 'identifier' => $email, 'password' => 'Password@123', 'device' => $c->device()]);
    $d = $r['body']['data'] ?? [];
    Smoke::check("login $email", isset($d['access_token']), $r['raw']);
    $c->token = $d['access_token'] ?? null;
    return $c;
}

/** Read the stream for up to $seconds while $during() runs once after the first event. */
function readStream(string $url, int $seconds, ?callable $during = null): array
{
    $buf = '';
    $fired = false;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_TIMEOUT => $seconds, CURLOPT_HTTPHEADER => ['Accept: text/event-stream'],
        CURLOPT_WRITEFUNCTION => static function ($c, string $chunk) use (&$buf, &$fired, $during): int {
            $buf .= $chunk;
            if (!$fired && $during !== null && str_contains($buf, 'event: hello')) {
                $fired = true;
                $during();
            }
            return strlen($chunk);
        },
    ]);
    curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $events = [];
    foreach (preg_split("/\n\n/", $buf) as $block) {
        if (preg_match('/^event: (\w+)$/m', $block, $m) && preg_match('/^data: (.*)$/m', $block, $d)) {
            $events[] = ['type' => $m[1], 'data' => json_decode($d[1], true)];
        }
    }
    return ['status' => $status, 'type' => $type, 'events' => $events, 'raw' => $buf];
}

$manager = login($base, $shop, 'accra.manager@melcomdemo.test');
$other = login($base, $shop, 'warehouse@melcomdemo.test');

echo "== ticket\n";
$r = $manager->call('POST', '/v1/events/ticket', []);
Smoke::status('ticket issued', $r, 200);
$ticket = $r['body']['data']['ticket'] ?? '';
Smoke::check('ticket has cursor and expiry', preg_match('/^\d+:\d+$/', (string) ($r['body']['data']['last_id'] ?? '')) === 1 && isset($r['body']['data']['expires_at']), $r['raw']);
$r = $manager->call('POST', '/v1/events/ticket', [], ['token' => null]);
Smoke::status('ticket needs sign-in', $r, 401);

echo "== stream\n";
$url = $base . '/v1/events/stream?ticket=' . rawurlencode($ticket);
// While the manager is listening, the warehouse manager changes something (a customer note).
$cust = (int) DB::value("SELECT id FROM customers WHERE shop_id = 1 AND deleted_at IS NULL ORDER BY id LIMIT 1");
$s = readStream($url, 8, static function () use ($other, $cust): void {
    $other->call('PATCH', "/v1/customers/$cust", ['notes' => 'Prefers delivery after 4pm']);
});
Smoke::check('stream is text/event-stream', $s['status'] === 200 && str_starts_with($s['type'], 'text/event-stream'), $s['type'] . ' ' . $s['status']);
Smoke::check('hello event first', ($s['events'][0]['type'] ?? '') === 'hello', $s['raw']);
$change = null;
foreach ($s['events'] as $e) {
    if ($e['type'] === 'change' && ($e['data']['entity'] ?? '') === 'customer' && ($e['data']['id'] ?? 0) === $cust) {
        $change = $e['data'];
    }
}
Smoke::check('change made by someone else arrives live', $change !== null && $change['mine'] === false, $s['raw']);
Smoke::check('event carries no values', $change !== null && array_diff(array_keys($change), ['action', 'entity', 'id', 'mine', 'at']) === [], $change);

echo "== refused\n";
$s = readStream($base . '/v1/events/stream?ticket=' . rawurlencode(substr($ticket, 0, -3) . 'abc'), 5);
Smoke::check('tampered ticket refused', $s['status'] === 401, $s['raw']);
$s = readStream($base . '/v1/events/stream', 5);
Smoke::check('missing ticket refused', $s['status'] === 401, $s['raw']);
$r = $manager->call('POST', '/v1/auth/signout', []);
$s = readStream($url, 5);
Smoke::check('signed-out sign-in refused', $s['status'] === 401 && str_contains($s['raw'], 'TICKET_REVOKED'), $s['raw']);

Smoke::finish();
