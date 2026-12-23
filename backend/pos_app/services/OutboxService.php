<?php
/**
 * Transactional outbox (Section 11C-7). Side effects are INSERTed in the SAME transaction
 * as the business change; the cron worker (cron/jobs/outbox.php) delivers them with
 * backoff 1m, 5m, 30m, 2h, 12h, then dead_letter. dedupe_key is UNIQUE, so a replayed
 * request can never queue the same SMS twice.
 *
 * Payload fields ending in "_enc" are encrypted (e.g. reset links) and decrypted by the worker.
 */

declare(strict_types=1);

final class OutboxService
{
    /** @return bool true when a new row was queued, false when the dedupe key already existed */
    public static function enqueue(?int $shopId, string $topic, string $dedupeKey, array $payload, int $delaySeconds = 0, int $maxAttempts = 6): bool
    {
        $id = DB::insert('outbox', [
            'shop_id'         => $shopId,
            'topic'           => $topic,
            'dedupe_key'      => mb_substr($dedupeKey, 0, 191),
            'payload'         => Json::encode($payload),
            'status'          => 'pending',
            'max_attempts'    => $maxAttempts,
            'next_attempt_at' => Clock::plus($delaySeconds),
            'request_id'      => Current::requestId(),
        ], true);
        return $id > 0;
    }

    /** Encrypt a sensitive string for an outbox payload (links containing one-time tokens). */
    public static function seal(string $plain): string
    {
        return Crypto::encrypt($plain);
    }

    public static function unseal(array $payload): array
    {
        foreach ($payload as $k => $v) {
            if (is_string($v) && str_ends_with((string) $k, '_enc')) {
                $payload[substr((string) $k, 0, -4)] = Crypto::decrypt($v);
                unset($payload[$k]);
            }
        }
        return $payload;
    }
}
