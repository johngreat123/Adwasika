<?php
/**
 * Live updates over server-sent events (see services/LiveEvents.php).
 *
 *   POST /v1/events/ticket          → { ticket, expires_at, last_id }   (bearer + device proof)
 *   GET  /v1/events/stream?ticket=  → text/event-stream                  (ticket only)
 *
 * Shared hosting friendly: each connection lives for at most `sse.max_seconds` (default 25),
 * checking the database every `sse.poll_seconds` (default 2), then ends with "retry"; the browser's
 * EventSource reconnects by itself and sends Last-Event-ID, so nothing is missed between connections.
 */

declare(strict_types=1);

final class EventStreamController extends Controller
{
    public function ticket(Request $req): Response
    {
        return $this->ok(LiveEvents::ticket($this->ctx($req)));
    }

    public function stream(Request $req): Response
    {
        $t = LiveEvents::verify((string) $req->query('ticket', ''));
        $cursor = LiveEvents::parseCursor($req->header('last-event-id')) ?? LiveEvents::parseCursor((string) $req->query('last_id', ''));
        if ($cursor === null) {
            [$a, $n] = array_map('intval', explode(':', LiveEvents::cursor($t['shop'], $t['user'])));
        } else {
            [$a, $n] = $cursor;
        }
        $maxSeconds = max(5, min(55, (int) Config::get('sse.max_seconds', 25)));
        $poll = max(1, min(10, (int) Config::get('sse.poll_seconds', 2)));

        // Raw streaming response: headers now, then events as they happen.
        @set_time_limit($maxSeconds + 15);
        ignore_user_abort(false);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code(200);
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-store, no-transform');
        header('X-Accel-Buffering: no');           // nginx
        header('X-Content-Type-Options: nosniff');
        header('Connection: keep-alive');
        if (function_exists('apache_setenv')) {
            @apache_setenv('no-gzip', '1');        // Apache mod_deflate would buffer the stream
        }
        @ini_set('zlib.output_compression', '0');
        $send = static function (string $chunk): void {
            echo $chunk;
            @flush();
        };
        // Padding defeats proxies that wait for the first 2 KB; retry tells the browser when to reconnect.
        $send(':' . str_repeat(' ', 2048) . "\nretry: 3000\n\n");
        $send('event: hello' . "\n" . 'id: ' . $a . ':' . $n . "\n" . 'data: ' . Json::encode(['cursor' => "$a:$n", 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $t['exp'])]) . "\n\n");

        $end = microtime(true) + $maxSeconds;
        $lastBeat = microtime(true);
        while (microtime(true) < $end && !connection_aborted()) {
            $r = LiveEvents::poll($t['shop'], $t['user'], $a, $n);
            $a = $r['audit'];
            $n = $r['notif'];
            foreach ($r['events'] as $e) {
                $send('event: ' . $e['type'] . "\nid: $a:$n\ndata: " . Json::encode($e['data']) . "\n\n");
            }
            if ($r['events'] === [] && microtime(true) - $lastBeat >= 15) {
                $send(": ping\n\n");             // keeps idle connections open through proxies
                $lastBeat = microtime(true);
            } elseif ($r['events'] !== []) {
                $lastBeat = microtime(true);
            }
            if ($t['exp'] < Clock::ts()) {
                $send("event: expired\ndata: {}\n\n");
                break;
            }
            sleep($poll);
        }
        $send("id: $a:$n\nevent: bye\ndata: {}\n\n");
        exit;
    }
}
