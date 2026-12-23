<?php
/**
 * Minimal HTTP test client that behaves like the React app: an ECDSA P-256 device key,
 * X-Device-Proof on every request, bearer tokens, Idempotency-Key on demand.
 * Used by the smoke tests (tests/smoke/*.php) against a running Apache.
 */

declare(strict_types=1);

final class ApiClient
{
    public string $base;
    public ?string $token = null;
    public string $uuid;
    public string $publicKey;
    private OpenSSLAsymmetricKey $key;
    public array $last = [];

    public function __construct(string $base)
    {
        $this->base = rtrim($base, '/');
        $cnf = getenv('OPENSSL_CONF') ?: (is_file('C:/xampp/apache/conf/openssl.cnf') ? 'C:/xampp/apache/conf/openssl.cnf' : null);
        $opts = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
        if ($cnf !== null) {
            $opts['config'] = $cnf;
        }
        $k = openssl_pkey_new($opts);
        if ($k === false) {
            throw new RuntimeException('Cannot create EC key: ' . openssl_error_string());
        }
        $this->key = $k;
        $pem = openssl_pkey_get_details($k)['key'];
        $this->publicKey = preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem);
        $this->uuid = Uuid::v4();
    }

    public function device(array $extra = []): array
    {
        return ['uuid' => $this->uuid, 'public_key' => $this->publicKey, 'type' => 'browser', 'platform' => 'Windows'] + $extra;
    }

    public function proof(string $method, string $path, string $body, ?string $athToken, ?string $jti = null): string
    {
        $payload = [
            'htm' => $method,
            'htu' => '/api' . explode('?', $path, 2)[0],
            'iat' => time(),
            'jti' => $jti ?? bin2hex(random_bytes(12)),
            'ath' => $athToken === null ? '' : Crypto::sha256b64url($athToken),
            'bh'  => Crypto::sha256b64url($body),
        ];
        $p64 = Crypto::b64urlEncode(json_encode($payload));
        openssl_sign($p64, $sig, $this->key, OPENSSL_ALGO_SHA256);
        return $p64 . '.' . Crypto::b64urlEncode($sig);
    }

    /**
     * @param array{token?:?string, proof?:bool, idem?:string, headers?:array, raw_proof?:string} $o
     * @return array{status:int, body:array|null, headers:array<string,string>}
     */
    public function call(string $method, string $path, ?array $json = null, array $o = []): array
    {
        $body = $json === null ? '' : json_encode($json);
        $token = array_key_exists('token', $o) ? $o['token'] : $this->token;
        $h = ['Accept: application/json'];
        if ($json !== null) {
            $h[] = 'Content-Type: application/json';
        }
        if ($token !== null) {
            $h[] = 'Authorization: Bearer ' . $token;
        }
        if (($o['proof'] ?? true) === true) {
            $h[] = 'X-Device-Proof: ' . ($o['raw_proof'] ?? $this->proof($method, $path, $body, array_key_exists('ath', $o) ? $o['ath'] : $token));
        }
        if (isset($o['idem'])) {
            $h[] = 'Idempotency-Key: ' . $o['idem'];
        }
        foreach ($o['headers'] ?? [] as $x) {
            $h[] = $x;
        }
        $ch = curl_init($this->base . $path);
        $respHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $h,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$respHeaders): int {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $respHeaders[strtolower(trim($k))] = trim($v);
                }
                return strlen($line);
            },
        ]);
        if ($json !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return $this->last = ['status' => $status, 'body' => is_string($raw) ? json_decode($raw, true) : null, 'headers' => $respHeaders, 'raw' => $raw];
    }
}
