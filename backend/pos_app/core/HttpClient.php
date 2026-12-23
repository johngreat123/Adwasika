<?php
/**
 * Minimal cURL client for outbound calls (payment gateways, SMS, CAPTCHA, off-site backup).
 * Never call this inside a DB transaction (Section 11F A-5).
 */

declare(strict_types=1);

final class HttpClient
{
    public static function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 15): array
    {
        if (DB::inTransaction()) {
            Logger::warning('http_call_inside_transaction', ['url' => preg_replace('/\?.*/', '', $url)]);
        }
        $ch = curl_init($url);
        $h = [];
        foreach ($headers as $k => $v) {
            $h[] = $k . ': ' . $v;
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => false,
            CURLOPT_HTTPHEADER     => $h,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $resp = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        if ($resp === false) {
            throw new RuntimeException('HTTP request failed: ' . $err);
        }
        $json = null;
        if ($resp !== '') {
            $decoded = json_decode((string) $resp, true);
            $json = is_array($decoded) ? $decoded : null;
        }
        return ['status' => $status, 'body' => (string) $resp, 'json' => $json];
    }

    public static function getJson(string $url, array $headers = [], int $timeout = 15): array
    {
        return self::request('GET', $url, $headers + ['Accept' => 'application/json'], null, $timeout);
    }

    public static function postJson(string $url, array $data, array $headers = [], int $timeout = 15): array
    {
        return self::request('POST', $url, $headers + ['Content-Type' => 'application/json', 'Accept' => 'application/json'], Json::encode($data), $timeout);
    }

    public static function postForm(string $url, array $data, int $timeout = 15, array $headers = []): array
    {
        return self::request('POST', $url, $headers + ['Content-Type' => 'application/x-www-form-urlencoded'], http_build_query($data), $timeout);
    }
}
