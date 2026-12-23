<?php
/**
 * Encryption at rest with versioned keys (Section 11F C-7) + HMAC helpers.
 *
 * Ciphertext format:  v{key_id}:{alg}:{base64(nonce || ciphertext)}
 *   alg "s" = libsodium crypto_secretbox (XSalsa20-Poly1305) — preferred
 *   alg "g" = AES-256-GCM via OpenSSL — used only when ext-sodium is missing
 *             (some cPanel PHP builds); layout nonce(12) || tag(16) || ciphertext
 * Decryption picks the key by id, so keys can be rotated: add a new id, switch
 * crypto.secretbox_current, re-encrypt, then retire the old id.
 *
 * Receipt verify code (C6): HMAC-SHA256(receipt key[verify_key_id], shop_id|sale_no|total|created_at),
 * first 10 chars of Base32. Recomputed on demand, never stored.
 */

declare(strict_types=1);

final class Crypto
{
    public static function encrypt(string $plaintext, ?string $keyId = null): string
    {
        $keyId ??= (string) Config::get('crypto.secretbox_current', 'k1');
        $key = self::key('secretbox_keys', $keyId);
        if (function_exists('sodium_crypto_secretbox')) {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $ct = sodium_crypto_secretbox($plaintext, $nonce, $key);
            return 'v' . $keyId . ':s:' . base64_encode($nonce . $ct);
        }
        $nonce = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, 'pos:' . $keyId, 16);
        if ($ct === false) {
            throw new RuntimeException('Encryption failed');
        }
        return 'v' . $keyId . ':g:' . base64_encode($nonce . $tag . $ct);
    }

    public static function decrypt(string $blob): string
    {
        if (!preg_match('/^v([A-Za-z0-9_]{1,16}):([sg]):([A-Za-z0-9+\/=]+)$/', $blob, $m)) {
            throw new RuntimeException('Malformed ciphertext');
        }
        [, $keyId, $alg, $b64] = $m;
        $key = self::key('secretbox_keys', $keyId);
        $raw = base64_decode($b64, true);
        if ($raw === false) {
            throw new RuntimeException('Malformed ciphertext');
        }
        if ($alg === 's') {
            if (!function_exists('sodium_crypto_secretbox_open')) {
                throw new RuntimeException('ext-sodium is required to decrypt this value');
            }
            $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $pt = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, $key);
        } else {
            $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), 'pos:' . $keyId);
        }
        if ($pt === false) {
            throw new RuntimeException('Decryption failed (wrong key or tampered data)');
        }
        return $pt;
    }

    public static function keyIdOf(string $blob): ?string
    {
        return preg_match('/^v([A-Za-z0-9_]{1,16}):/', $blob, $m) ? $m[1] : null;
    }

    /** Masked display of a secret: "••••••••abcd". */
    public static function mask(?string $plain): ?string
    {
        if ($plain === null || $plain === '') {
            return null;
        }
        return str_repeat('•', 8) . substr($plain, -4);
    }

    public static function receiptVerifyCode(string $keyId, int $shopId, string $saleNo, string $total, string $createdAt): string
    {
        $key = self::key('receipt_hmac_keys', $keyId);
        $mac = hash_hmac('sha256', $shopId . '|' . $saleNo . '|' . $total . '|' . $createdAt, $key, true);
        return substr(Base32::encode($mac), 0, 10);
    }

    public static function currentReceiptKeyId(): string
    {
        return (string) Config::get('crypto.receipt_hmac_current', 'r1');
    }

    /** Keyed pseudonym for rate-limit identifiers and log correlation (no raw IPs/emails stored). */
    public static function pseudonym(string $value): string
    {
        $key = base64_decode((string) Config::get('crypto.pseudonym_key', ''), true) ?: 'pos-default-pseudonym-key';
        return hash_hmac('sha256', $value, $key);
    }

    public static function b64urlEncode(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function b64urlDecode(string $s): ?string
    {
        if (!preg_match('/^[A-Za-z0-9_-]*$/', $s)) {
            return null;
        }
        $pad = strlen($s) % 4;
        if ($pad) {
            $s .= str_repeat('=', 4 - $pad);
        }
        $out = base64_decode(strtr($s, '-_', '+/'), true);
        return $out === false ? null : $out;
    }

    public static function sha256b64url(string $data): string
    {
        return self::b64urlEncode(hash('sha256', $data, true));
    }

    private static function key(string $group, string $keyId): string
    {
        $b64 = Config::get("crypto.$group.$keyId");
        if (!is_string($b64)) {
            throw new RuntimeException("Unknown key id $keyId in crypto.$group");
        }
        $raw = base64_decode($b64, true);
        if ($raw === false || strlen($raw) !== 32) {
            throw new RuntimeException("crypto.$group.$keyId must be 32 bytes base64");
        }
        return $raw;
    }
}
