<?php
/**
 * SMS queue (sms_queue) and sender. Providers: 'mock' (writes to storage/logs/sms-mock.log)
 * and 'smsonlinegh'. Messages are queued inside the business transaction and sent by the
 * cron job `sms_send` (cron/run.php), so a rolled-back sale never sends an SMS.
 */

declare(strict_types=1);

final class SmsService
{
    public static function segments(string $msg): int
    {
        $len = mb_strlen($msg);
        $gsm = !preg_match('/[^\x20-\x7E\n\r]/', $msg);
        $single = $gsm ? 160 : 70;
        $multi = $gsm ? 153 : 67;
        return $len <= $single ? 1 : (int) ceil($len / $multi);
    }

    /** Queue one SMS. Returns the sms_queue id (existing id on a duplicate dedupe key). */
    public static function queue(?int $shopId, string $phone, string $message, string $purpose, ?string $entityType = null, ?int $entityId = null, ?string $dedupeKey = null): int
    {
        $to = Phone::normalize($phone);
        if ($to === null) {
            throw ValidationException::field('phone', 'Enter a valid Ghana phone number.');
        }
        if ($shopId !== null) {
            $sms = Settings::get($shopId, 'sms', Settings::DEFAULTS['sms']);
            if (empty($sms['enabled'])) {
                throw new UnprocessableException('SMS is switched off in Settings.', 'SMS_DISABLED');
            }
            if ($purpose === 'marketing') {
                $consent = DB::value('SELECT marketing_consent FROM customers WHERE shop_id = :s AND phone = :p AND opted_out_at IS NULL', ['s' => $shopId, 'p' => $to]);
                if (!(int) $consent) {
                    throw new UnprocessableException('This customer has not agreed to marketing messages.', 'NO_CONSENT');
                }
            }
        }
        $max = $purpose === 'receipt' ? (int) Config::get('sms.receipt_max_segments', 2) : 6;
        $limit = $max === 1 ? 160 : $max * 153;
        if (mb_strlen($message) > $limit) {
            $message = mb_substr($message, 0, $limit - 1) . '…';
        }
        $sender = 'SaaSPOS';
        if ($shopId !== null) {
            $sid = (string) (Settings::get($shopId, 'sms', [])['sender_id'] ?? '');
            $sender = $sid !== '' ? $sid : (string) Config::get('sms.smsonlinegh.default_sender_id', 'SaaSPOS');
        }
        $key = $dedupeKey ?? ($purpose . ':' . ($entityType ?? 'x') . ':' . ($entityId ?? 0) . ':' . $to . ':' . Clock::ts());
        $existing = DB::value('SELECT id FROM sms_queue WHERE dedupe_key = :k', ['k' => $key]);
        if ($existing !== null) {
            return (int) $existing;
        }
        return DB::insert('sms_queue', [
            'shop_id' => $shopId, 'dedupe_key' => $key, 'to_phone' => $to, 'sender_id' => mb_substr($sender, 0, 11),
            'message' => $message, 'segments' => self::segments($message), 'purpose' => $purpose, 'status' => 'queued',
            'next_attempt_at' => Clock::now(),
        ]);
    }

    /** Send due messages. Returns [sent, failed]. */
    public static function sendDue(int $batch = 50): array
    {
        $sent = 0;
        $failed = 0;
        $rows = DB::all("SELECT * FROM sms_queue WHERE status IN ('queued','failed') AND next_attempt_at <= :now ORDER BY id LIMIT " . (int) $batch, ['now' => Clock::now()]);
        foreach ($rows as $r) {
            $claimed = DB::exec("UPDATE sms_queue SET status = 'sending', attempts = attempts + 1 WHERE id = :id AND status IN ('queued','failed')", ['id' => (int) $r['id']]);
            if ($claimed !== 1) {
                continue;
            }
            $provider = $r['shop_id'] !== null ? (string) (Settings::get((int) $r['shop_id'], 'sms', [])['provider'] ?? Config::get('sms.default_provider', 'mock'))
                : (string) Config::get('sms.default_provider', 'mock');
            try {
                [$ok, $code, $summary, $msgId] = self::deliver($provider, $r);
            } catch (Throwable $e) {
                [$ok, $code, $summary, $msgId] = [false, null, mb_substr($e->getMessage(), 0, 400), null];
            }
            DB::insert('sms_logs', ['shop_id' => $r['shop_id'], 'sms_queue_id' => (int) $r['id'], 'provider' => $provider,
                'to_phone_masked' => (string) Phone::mask($r['to_phone']), 'purpose' => $r['purpose'], 'segments' => (int) $r['segments'],
                'response_code' => $code, 'response_summary' => $summary, 'provider_message_id' => $msgId, 'status' => $ok ? 'sent' : 'failed']);
            if ($ok) {
                DB::exec("UPDATE sms_queue SET status = 'sent', provider = :p, provider_message_id = :m, last_error = NULL WHERE id = :id",
                    ['p' => $provider, 'm' => $msgId, 'id' => (int) $r['id']]);
                $sent++;
            } else {
                $attempts = (int) $r['attempts'] + 1;
                $dead = $attempts >= 5;
                DB::exec('UPDATE sms_queue SET status = :s, provider = :p, last_error = :e, next_attempt_at = :n WHERE id = :id', [
                    's' => $dead ? 'dead_letter' : 'failed', 'p' => $provider, 'e' => mb_substr((string) $summary, 0, 500),
                    'n' => Clock::plus(min(3600, 60 * (2 ** $attempts))), 'id' => (int) $r['id'],
                ]);
                $failed++;
            }
        }
        return [$sent, $failed];
    }

    /** @return array{0:bool,1:?int,2:string,3:?string} */
    private static function deliver(string $provider, array $r): array
    {
        if ($provider === 'smsonlinegh') {
            $key = ($r['shop_id'] !== null ? Settings::getSecret((int) $r['shop_id'], 'sms_api_key') : null) ?: (string) Config::get('sms.smsonlinegh.api_key', '');
            if ($key === '') {
                return [false, null, 'No SMS API key configured', null];
            }
            $res = HttpClient::postJson(rtrim((string) Config::get('sms.smsonlinegh.base_url'), '/') . '/message/sms/send', [
                'text' => $r['message'], 'type' => 0, 'sender' => $r['sender_id'], 'destinations' => [$r['to_phone']],
            ], ['Authorization' => 'key ' . $key]);
            $ok = ($res['status'] ?? 0) >= 200 && ($res['status'] ?? 0) < 300;
            $body = $res['json'] ?? [];
            $msgId = $body['data']['destinations'][0]['id'] ?? null;
            return [$ok, (int) ($res['status'] ?? 0), mb_substr((string) ($res['body'] ?? ''), 0, 400), $msgId !== null ? (string) $msgId : null];
        }
        $file = (string) Config::get('sms.mock_log_file', POS_APP_ROOT . '/storage/logs/sms-mock.log');
        @mkdir(dirname($file), 0775, true);
        file_put_contents($file, '[' . Clock::now() . '] to=' . $r['to_phone'] . ' from=' . $r['sender_id'] . ' :: ' . $r['message'] . "\n", FILE_APPEND | LOCK_EX);
        return [true, 200, 'mock delivered', 'mock-' . $r['id']];
    }
}
