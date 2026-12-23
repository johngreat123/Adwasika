<?php
/**
 * Tamper-evident audit log (Section 3 + 11F I-4).
 *
 * Each row: prev_hash + row_hash = sha256(prev_hash || canonical_json(row)), chained per
 * chain_key ("shop:{id}" or "platform"). The chain head (audit_chain_heads) is locked
 * FOR UPDATE so concurrent writers serialise and the sequence has no gaps.
 * audit_logs is append-only (DB triggers) and verify() is reconciliation #13.
 *
 * Call log() inside the business transaction, AFTER the business writes, so the head
 * lock is held for the shortest time and is always taken last (no lock-order deadlocks).
 */

declare(strict_types=1);

final class AuditService
{
    public const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    /**
     * @param array|null $old  previous values (only changed keys are kept when $new is given)
     */
    public static function log(?AuthContext $ctx, string $action, string $entityType, ?int $entityId,
                               ?array $old = null, ?array $new = null, ?string $reason = null, ?int $shopId = null): int
    {
        $ctx ??= Current::auth();
        $shopId ??= $ctx?->shopId;
        $actor = $ctx ? $ctx->actor() : ['actor_type' => 'system', 'actor_id' => null];
        if ($old !== null && $new !== null) {
            [$old, $new] = self::diff($old, $new);
        }
        return self::write([
            'shop_id'         => $shopId,
            'actor_type'      => $actor['actor_type'],
            'actor_id'        => $actor['actor_id'],
            'impersonated_by' => $ctx?->impersonatedBy,
            'action'          => $action,
            'entity_type'     => $entityType,
            'entity_id'       => $entityId,
            'old_values'      => $old,
            'new_values'      => $new,
            'reason'          => $reason !== null ? mb_substr($reason, 0, 255) : null,
        ]);
    }

    /** System / platform-admin entries that have no AuthContext. */
    public static function logAs(string $actorType, ?int $actorId, ?int $shopId, string $action, string $entityType, ?int $entityId,
                                 ?array $old = null, ?array $new = null, ?string $reason = null, ?int $impersonatedBy = null): int
    {
        return self::write([
            'shop_id' => $shopId, 'actor_type' => $actorType, 'actor_id' => $actorId, 'impersonated_by' => $impersonatedBy,
            'action' => $action, 'entity_type' => $entityType, 'entity_id' => $entityId,
            'old_values' => $old, 'new_values' => $new, 'reason' => $reason,
        ]);
    }

    private static function write(array $e): int
    {
        return DB::transaction(static function () use ($e): int {
            $chain = $e['shop_id'] !== null ? 'shop:' . (int) $e['shop_id'] : 'platform';
            DB::exec('INSERT IGNORE INTO audit_chain_heads (chain_key, last_seq, last_hash) VALUES (:c, 0, :g)', ['c' => $chain, 'g' => self::GENESIS]);
            $head = DB::one('SELECT last_seq, last_hash FROM audit_chain_heads WHERE chain_key = :c FOR UPDATE', ['c' => $chain]);
            $row = [
                'chain_key'       => $chain,
                'chain_seq'       => (int) $head['last_seq'] + 1,
                'shop_id'         => $e['shop_id'] !== null ? (int) $e['shop_id'] : null,
                'actor_type'      => $e['actor_type'],
                'actor_id'        => $e['actor_id'] !== null ? (int) $e['actor_id'] : null,
                'impersonated_by' => $e['impersonated_by'] !== null ? (int) $e['impersonated_by'] : null,
                'action'          => $e['action'],
                'entity_type'     => $e['entity_type'],
                'entity_id'       => $e['entity_id'] !== null ? (int) $e['entity_id'] : null,
                'old_values'      => $e['old_values'] !== null ? Json::canonical(self::normalise($e['old_values'])) : null,
                'new_values'      => $e['new_values'] !== null ? Json::canonical(self::normalise($e['new_values'])) : null,
                'reason'          => $e['reason'],
                'ip'              => Current::ip(),
                'user_agent'      => Current::userAgent() !== null ? mb_substr((string) Current::userAgent(), 0, 255) : null,
                'request_id'      => Current::requestId(),
                'created_at'      => Clock::now(),
                'prev_hash'       => $head['last_hash'],
            ];
            $row['row_hash'] = self::hashRow($row);
            $id = DB::insert('audit_logs', $row);
            DB::exec('UPDATE audit_chain_heads SET last_seq = :s, last_hash = :h WHERE chain_key = :c',
                ['s' => $row['chain_seq'], 'h' => $row['row_hash'], 'c' => $chain]);
            return $id;
        });
    }

    /** sha256(prev_hash || canonical_json(row without hashes/id)). */
    public static function hashRow(array $row): string
    {
        $data = [
            'chain_key'       => (string) $row['chain_key'],
            'chain_seq'       => (int) $row['chain_seq'],
            'shop_id'         => $row['shop_id'] === null ? null : (int) $row['shop_id'],
            'actor_type'      => (string) $row['actor_type'],
            'actor_id'        => $row['actor_id'] === null ? null : (int) $row['actor_id'],
            'impersonated_by' => $row['impersonated_by'] === null ? null : (int) $row['impersonated_by'],
            'action'          => (string) $row['action'],
            'entity_type'     => (string) $row['entity_type'],
            'entity_id'       => $row['entity_id'] === null ? null : (int) $row['entity_id'],
            'old_values'      => $row['old_values'] === null ? null : Json::decode((string) $row['old_values']),
            'new_values'      => $row['new_values'] === null ? null : Json::decode((string) $row['new_values']),
            'reason'          => $row['reason'],
            'ip'              => $row['ip'],
            'user_agent'      => $row['user_agent'],
            'request_id'      => $row['request_id'],
            'created_at'      => (string) $row['created_at'],
        ];
        return hash('sha256', $row['prev_hash'] . Json::canonical($data));
    }

    /**
     * Verify a chain end to end (recon #13). Streams in batches to stay inside memory limits.
     * @return array{ok:bool, checked:int, broken_at:?int, reason:?string, head_seq:int}
     */
    public static function verify(string $chainKey, int $batch = 1000): array
    {
        $prev = self::GENESIS;
        $expectedSeq = 1;
        $checked = 0;
        $lastId = 0;
        while (true) {
            $rows = DB::all('SELECT * FROM audit_logs WHERE chain_key = :c AND id > :id ORDER BY chain_seq ASC, id ASC LIMIT ' . (int) $batch,
                ['c' => $chainKey, 'id' => $lastId]);
            if (!$rows) {
                break;
            }
            foreach ($rows as $r) {
                $lastId = (int) $r['id'];
                if ((int) $r['chain_seq'] !== $expectedSeq) {
                    return ['ok' => false, 'checked' => $checked, 'broken_at' => (int) $r['chain_seq'], 'reason' => 'sequence_gap', 'head_seq' => $expectedSeq - 1];
                }
                if (!hash_equals($prev, (string) $r['prev_hash'])) {
                    return ['ok' => false, 'checked' => $checked, 'broken_at' => $expectedSeq, 'reason' => 'prev_hash_mismatch', 'head_seq' => $expectedSeq - 1];
                }
                try {
                    $calc = self::hashRow($r);
                } catch (Throwable) {
                    $calc = '';
                }
                if (!hash_equals($calc, (string) $r['row_hash'])) {
                    return ['ok' => false, 'checked' => $checked, 'broken_at' => $expectedSeq, 'reason' => 'row_hash_mismatch', 'head_seq' => $expectedSeq - 1];
                }
                $prev = (string) $r['row_hash'];
                $expectedSeq++;
                $checked++;
            }
        }
        $head = DB::one('SELECT last_seq, last_hash FROM audit_chain_heads WHERE chain_key = :c', ['c' => $chainKey]);
        if ($head !== null && ((int) $head['last_seq'] !== $expectedSeq - 1 || !hash_equals((string) $head['last_hash'], $prev))) {
            return ['ok' => false, 'checked' => $checked, 'broken_at' => $expectedSeq, 'reason' => 'head_mismatch (rows deleted at the end?)', 'head_seq' => (int) $head['last_seq']];
        }
        return ['ok' => true, 'checked' => $checked, 'broken_at' => null, 'reason' => null, 'head_seq' => $expectedSeq - 1];
    }

    /** Keep only keys whose values changed. */
    public static function diff(array $old, array $new): array
    {
        $o = [];
        $n = [];
        foreach ($new as $k => $v) {
            $ov = $old[$k] ?? null;
            if ((string) Json::encode($ov) !== (string) Json::encode($v)) {
                $o[$k] = $ov;
                $n[$k] = $v;
            }
        }
        return [$o, $n];
    }

    /** Floats → strings so hashes never depend on float formatting; secrets are redacted. */
    private static function normalise(mixed $v, ?string $key = null): mixed
    {
        if ($key !== null && preg_match('/(password|pin_hash|pin_kdf|secret|token|verifier)/i', $key)) {
            return '[REDACTED]';
        }
        if (is_array($v)) {
            $out = [];
            foreach ($v as $k => $x) {
                $out[$k] = self::normalise($x, is_string($k) ? $k : null);
            }
            return $out;
        }
        if (is_float($v)) {
            return rtrim(rtrim(number_format($v, 6, '.', ''), '0'), '.');
        }
        if (is_bool($v)) {
            return $v ? 1 : 0;
        }
        return $v;
    }
}
