<?php
/**
 * Delivers transactional-outbox rows (Section 11C-7): e-mails through Mailer, SMS through the SMS queue,
 * webhooks through HttpClient. Claim → deliver → mark sent, or back off 1m, 5m, 30m, 2h, 12h, then dead_letter.
 * Payload fields ending in _enc (links holding one-time tokens) are decrypted only here, just before sending.
 */

declare(strict_types=1);

final class OutboxWorker
{
    public static function run(int $batch, float $deadline, string $owner): array
    {
        $now = Clock::now();
        // Rows claimed by a crashed worker become due again when their claim expires.
        DB::exec("UPDATE outbox SET status = 'pending', claimed_by = NULL WHERE status = 'processing' AND claimed_until < :n", ['n' => $now]);
        DB::exec("UPDATE outbox SET status = 'processing', claimed_by = :o, claimed_until = :u
                  WHERE status IN ('pending','failed') AND next_attempt_at <= :n ORDER BY id LIMIT " . max(1, $batch),
            ['o' => $owner, 'u' => Clock::plus(300), 'n' => $now]);
        $rows = DB::all("SELECT * FROM outbox WHERE claimed_by = :o AND status = 'processing' ORDER BY id", ['o' => $owner]);
        $out = ['sent' => 0, 'retry' => 0, 'dead' => 0, 'deferred' => 0];
        $backoff = (array) Config::get('jobs.outbox_backoff_seconds', [60, 300, 1800, 7200, 43200]);
        foreach ($rows as $r) {
            if (microtime(true) > $deadline) {
                DB::exec("UPDATE outbox SET status = 'pending', claimed_by = NULL WHERE id = :id", ['id' => (int) $r['id']]);
                $out['deferred']++;
                continue;
            }
            try {
                self::deliver($r);
                DB::exec("UPDATE outbox SET status = 'sent', sent_at = :n, attempts = attempts + 1, last_error = NULL, claimed_by = NULL WHERE id = :id",
                    ['n' => Clock::now(), 'id' => (int) $r['id']]);
                $out['sent']++;
            } catch (Throwable $e) {
                $attempts = (int) $r['attempts'] + 1;
                $dead = $attempts >= (int) $r['max_attempts'] || $e instanceof OutboxPermanentFailure;
                $delay = (int) ($backoff[min($attempts - 1, count($backoff) - 1)] ?? 43200);
                DB::exec('UPDATE outbox SET status = :s, attempts = :a, last_error = :e, next_attempt_at = :n, claimed_by = NULL WHERE id = :id', [
                    's' => $dead ? 'dead_letter' : 'failed', 'a' => $attempts, 'e' => mb_substr(LogScrubber::scrubString($e->getMessage()), 0, 1000),
                    'n' => Clock::plus($delay), 'id' => (int) $r['id'],
                ]);
                $out[$dead ? 'dead' : 'retry']++;
                if ($dead) {
                    Logger::warning('Outbox message dead-lettered', ['outbox_id' => (int) $r['id'], 'topic' => $r['topic']]);
                }
            }
        }
        return $out;
    }

    private static function deliver(array $r): void
    {
        $payload = OutboxService::unseal((array) (Json::decode((string) $r['payload']) ?? []));
        $topic = (string) $r['topic'];
        $shopId = $r['shop_id'] !== null ? (int) $r['shop_id'] : null;
        [$channel, $kind] = explode('.', $topic, 2) + [1 => ''];
        if ($channel === 'email') {
            $to = (string) ($payload['to_email'] ?? '');
            if ($to === '' && !empty($payload['user_id'])) {
                $to = (string) DB::value('SELECT email FROM users WHERE id = :id', ['id' => (int) $payload['user_id']]);
            }
            if ($to === '' && $kind === 'security_alert' && $shopId !== null) {
                $to = (string) DB::value('SELECT u.email FROM shops s JOIN users u ON u.id = s.owner_user_id WHERE s.id = :s', ['s' => $shopId]);
            }
            if ($to === '') {
                throw new OutboxPermanentFailure('No e-mail address for this message');
            }
            [$subject, $body] = self::emailText($kind, $payload, $shopId);
            if (!Mailer::send($to, $subject, $body)) {
                throw new RuntimeException('Mail transport refused the message');
            }
            return;
        }
        if ($channel === 'sms') {
            $phone = (string) ($payload['to_phone'] ?? '');
            if ($phone === '' && !empty($payload['user_id'])) {
                $phone = (string) DB::value('SELECT phone FROM users WHERE id = :id', ['id' => (int) $payload['user_id']]);
            }
            if ($phone === '') {
                throw new OutboxPermanentFailure('No phone number for this message');
            }
            $purpose = match ($kind) { 'invite' => 'invite', 'debt_reminder' => 'debt_reminder', 'sale_receipt' => 'receipt', 'password_reset' => 'otp', default => 'other' };
            try {
                SmsService::queue($shopId, $phone, self::smsText($kind, $payload), $purpose, null, null, 'outbox:' . $r['id']);
            } catch (ValidationException | UnprocessableException $e) {
                throw new OutboxPermanentFailure($e->getMessage());
            }
            return;
        }
        if ($channel === 'webhook') {
            $url = (string) ($payload['url'] ?? '');
            if (!preg_match('#^https://#', $url)) {
                throw new OutboxPermanentFailure('Webhook URL must be https');
            }
            $res = HttpClient::postJson($url, (array) ($payload['body'] ?? []), ['X-Outbox-Id' => (string) $r['id']], 10);
            if (($res['status'] ?? 0) < 200 || ($res['status'] ?? 0) >= 300) {
                throw new RuntimeException('Webhook answered HTTP ' . (int) ($res['status'] ?? 0));
            }
            return;
        }
        if ($channel === 'notify') {
            // In-app notifications are written directly by NotificationService; a notify.* row only needs acknowledging.
            return;
        }
        throw new OutboxPermanentFailure('Unknown outbox topic ' . $topic);
    }

    /** @return array{0:string,1:string} */
    private static function emailText(string $kind, array $p, ?int $shopId): array
    {
        $shopName = (string) ($p['shop_name'] ?? ($shopId !== null ? DB::value('SELECT name FROM shops WHERE id = :s', ['s' => $shopId]) : 'SaaS POS'));
        $name = (string) ($p['name'] ?? 'there');
        $sign = "\n\n— $shopName (SaaS POS Ghana)";
        return match ($kind) {
            'password_reset' => ["Reset your password — $shopName",
                "Hello $name,\n\nSomeone asked to reset your password. Open this link within 30 minutes:\n" . ($p['link'] ?? '') . "\n\nIf this was not you, ignore this e-mail; your password stays the same." . $sign],
            'invite' => ["You are invited to $shopName",
                "Hello $name,\n\n" . ($p['invited_by'] ?? 'Your manager') . " invited you to join $shopName on SaaS POS.\nAccept the invitation here (valid for 72 hours):\n" . ($p['link'] ?? '') . $sign],
            'new_device' => ["New sign-in to your $shopName account",
                "Hello,\n\nYour account was used on a new device at " . ($p['at'] ?? Clock::now()) . " UTC.\nBrowser: " . mb_substr((string) ($p['user_agent'] ?? 'unknown'), 0, 160)
                . "\n\nIf this was not you, sign out all devices under Settings → Security and change your password now." . $sign],
            'security_alert' => ['Security alert: ' . ($p['title'] ?? 'unusual activity'),
                "Hello,\n\n" . ($p['title'] ?? 'We noticed unusual activity on your shop.') . "\nType: " . ($p['type'] ?? '') . "\n\nReview active sign-ins under Settings → Security." . $sign],
            default => [(string) ($p['subject'] ?? $p['title'] ?? "Message from $shopName"), (string) ($p['body'] ?? $p['text'] ?? '') . $sign],
        };
    }

    private static function smsText(string $kind, array $p): string
    {
        $shop = mb_substr((string) ($p['shop_name'] ?? 'SaaS POS'), 0, 30);
        return match ($kind) {
            'password_reset' => "$shop: reset your password here (30 min): " . ($p['link'] ?? ''),
            'invite' => "$shop: you are invited to join the team. Accept: " . ($p['link'] ?? ''),
            default => (string) ($p['message'] ?? $p['text'] ?? $p['body'] ?? ''),
        };
    }
}

/** Retrying will never help (no address, bad topic, SMS switched off): go straight to dead_letter. */
final class OutboxPermanentFailure extends RuntimeException
{
}
