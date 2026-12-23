<?php
/**
 * Device proof of possession (Section 3A.4).
 *
 * Header:  X-Device-Proof: <b64url(payload JSON)>.<b64url(signature)>
 * The signature is ECDSA P-256 / SHA-256 over the ASCII bytes of the FIRST segment
 * (the base64url payload string), exactly like a JWS signing input. WebCrypto returns a
 * raw 64-byte r‖s signature, which is converted to DER before openssl_verify().
 *
 * payload = {"htm":"POST","htu":"/api/v1/sales","iat":<unix>,"jti":"<uuid>","ath":"<b64url sha256(token)>","bh":"<b64url sha256(body)>"}
 * Checks: signature (device key) → htm/htu → ath → bh → iat ±120 s → jti unused (auth_nonces UNIQUE, 5 min).
 */

declare(strict_types=1);

final class DeviceProof
{
    public const OK = 'ok';
    public const MISSING = 'missing';
    public const MALFORMED = 'malformed';
    public const BAD_SIGNATURE = 'bad_signature';
    public const MISMATCH = 'mismatch';
    public const STALE = 'stale';
    public const REPLAY = 'replay';

    /**
     * @param string|null $athToken  token the proof must be bound to (access or refresh), null = none
     */
    public static function check(Request $req, string $spkiB64, ?int $deviceKeyId, ?string $athToken): string
    {
        $header = $req->header('x-device-proof');
        if ($header === null || $header === '') {
            return self::MISSING;
        }
        if (strlen($header) > 2048 || substr_count($header, '.') !== 1) {
            return self::MALFORMED;
        }
        [$p64, $s64] = explode('.', $header, 2);
        $payloadJson = Crypto::b64urlDecode($p64);
        $sig = Crypto::b64urlDecode($s64);
        if ($payloadJson === null || $sig === null) {
            return self::MALFORMED;
        }
        $payload = json_decode($payloadJson, true);
        if (!is_array($payload) || !isset($payload['htm'], $payload['htu'], $payload['iat'], $payload['jti'], $payload['bh'])) {
            return self::MALFORMED;
        }
        if (!self::verifySignature($p64, $sig, $spkiB64)) {
            return self::BAD_SIGNATURE;
        }
        if (strtoupper((string) $payload['htm']) !== $req->method || (string) $payload['htu'] !== $req->htu()) {
            return self::MISMATCH;
        }
        $expectedAth = $athToken === null ? '' : Crypto::sha256b64url($athToken);
        if (!hash_equals($expectedAth, (string) ($payload['ath'] ?? ''))) {
            return self::MISMATCH;
        }
        if (!hash_equals(Crypto::sha256b64url($req->rawBody), (string) $payload['bh'])) {
            return self::MISMATCH;
        }
        $window = (int) Config::get('auth.proof_iat_window_seconds', 120);
        if (!is_int($payload['iat']) || abs($payload['iat'] - Clock::ts()) > $window) {
            return self::STALE;
        }
        $jti = (string) $payload['jti'];
        if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $jti)) {
            return self::MALFORMED;
        }
        try {
            DB::insert('auth_nonces', [
                'jti'           => $jti,
                'device_key_id' => $deviceKeyId,
                'expires_at'    => Clock::plus((int) Config::get('auth.nonce_ttl_seconds', 300)),
            ]);
        } catch (PDOException $e) {
            if (DB::isDuplicateKey($e)) {
                return self::REPLAY;
            }
            throw $e;
        }
        return self::OK;
    }

    /** Throws 401 unless the proof is valid. */
    public static function assert(Request $req, string $spkiB64, ?int $deviceKeyId, ?string $athToken): void
    {
        $r = self::check($req, $spkiB64, $deviceKeyId, $athToken);
        if ($r !== self::OK) {
            throw self::exception($r);
        }
    }

    public static function exception(string $result): ApiException
    {
        $messages = [
            self::MISSING       => ['DEVICE_PROOF_REQUIRED', 'This action must be signed by your device.'],
            self::MALFORMED     => ['DEVICE_PROOF_INVALID', 'The device signature is malformed.'],
            self::BAD_SIGNATURE => ['DEVICE_PROOF_INVALID', 'The device signature does not match this sign-in.'],
            self::MISMATCH      => ['DEVICE_PROOF_MISMATCH', 'The device signature does not match this request.'],
            self::STALE         => ['DEVICE_PROOF_STALE', 'Your device clock is out of sync. It has been corrected — please retry.'],
            self::REPLAY        => ['DEVICE_PROOF_REPLAYED', 'This signed request was already used.'],
        ];
        [$code, $msg] = $messages[$result] ?? ['DEVICE_PROOF_INVALID', 'Invalid device proof.'];
        return new UnauthorizedException($msg, $code, ['server_time' => Clock::ts()]);
    }

    public static function verifySignature(string $data, string $signature, string $spkiB64): bool
    {
        $pem = self::spkiToPem($spkiB64);
        if ($pem === null) {
            return false;
        }
        $der = strlen($signature) === 64 ? self::rawToDer($signature) : $signature;
        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            return false;
        }
        return openssl_verify($data, $der, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    /** WebCrypto raw r‖s (64 bytes) → ASN.1 DER SEQUENCE { INTEGER r, INTEGER s }. */
    public static function rawToDer(string $raw): string
    {
        $int = static function (string $b): string {
            $b = ltrim($b, "\x00");
            if ($b === '' || (ord($b[0]) & 0x80)) {
                $b = "\x00" . $b;
            }
            return "\x02" . chr(strlen($b)) . $b;
        };
        $seq = $int(substr($raw, 0, 32)) . $int(substr($raw, 32, 32));
        return "\x30" . chr(strlen($seq)) . $seq;
    }

    public static function spkiToPem(string $b64): ?string
    {
        $der = base64_decode($b64, true);
        if ($der === false || strlen($der) < 60 || strlen($der) > 200) {
            return null;
        }
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    /**
     * Validate a device public key: must be EC P-256 SPKI.
     * @return array{spki:string, thumbprint:string}|null
     */
    public static function validatePublicKey(?string $b64): ?array
    {
        if (!is_string($b64)) {
            return null;
        }
        $b64 = trim($b64);
        $pem = self::spkiToPem($b64);
        if ($pem === null) {
            return null;
        }
        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            return null;
        }
        $d = openssl_pkey_get_details($key);
        if (!is_array($d) || ($d['type'] ?? null) !== OPENSSL_KEYTYPE_EC || ($d['ec']['curve_name'] ?? '') !== 'prime256v1') {
            return null;
        }
        $der = base64_decode($b64, true);
        return ['spki' => base64_encode((string) $der), 'thumbprint' => hash('sha256', (string) $der)];
    }
}
