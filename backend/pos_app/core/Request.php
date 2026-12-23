<?php
/**
 * HTTP request wrapper.
 *
 * path is normalised to start at "/v1/…" regardless of where the API is mounted
 * (production "/api/v1/sales", local "/pos/backend/public_html/api/v1/sales").
 * htu() returns the canonical "/api/v1/…" form that device proofs sign (Section 3A.4).
 */

declare(strict_types=1);

final class Request
{
    public string $requestId = '';
    public array $params = [];          // route parameters
    public ?AuthContext $auth = null;
    public ?Route $route = null;
    public array $attributes = [];
    private ?array $json = null;
    private bool $jsonParsed = false;

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly array $headers,       // lower-case names
        public readonly string $rawBody,
        public readonly string $ip,
        public readonly array $files = [],
        public readonly array $post = []
    ) {
    }

    public static function fromGlobals(): self
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = (string) $v;
            }
        }
        foreach (['CONTENT_TYPE' => 'content-type', 'CONTENT_LENGTH' => 'content-length'] as $k => $name) {
            if (isset($_SERVER[$k])) {
                $headers[$name] = (string) $_SERVER[$k];
            }
        }
        if (!isset($headers['authorization'])) {
            foreach (['REDIRECT_HTTP_AUTHORIZATION', 'HTTP_AUTHORIZATION'] as $k) {
                if (!empty($_SERVER[$k])) {
                    $headers['authorization'] = (string) $_SERVER[$k];
                    break;
                }
            }
        }
        $max = (int) Config::get('app.max_body_bytes', 2 * 1024 * 1024 + 65536);
        $len = (int) ($headers['content-length'] ?? 0);
        if ($len > $max) {
            throw new ApiException(413, 'PAYLOAD_TOO_LARGE', 'Request body is too large.');
        }
        $isMultipart = str_starts_with(strtolower($headers['content-type'] ?? ''), 'multipart/form-data');
        $raw = $isMultipart ? '' : (string) file_get_contents('php://input', false, null, 0, $max + 1);
        if (strlen($raw) > $max) {
            throw new ApiException(413, 'PAYLOAD_TOO_LARGE', 'Request body is too large.');
        }
        return new self($method, self::normalisePath($uri), $_GET, $headers, $raw, self::clientIp(), $_FILES, $isMultipart ? $_POST : []);
    }

    public static function normalisePath(string $uri): string
    {
        $uri = '/' . ltrim(rawurldecode($uri), '/');
        $pos = strpos($uri, '/v1/');
        if ($pos === false) {
            $pos = str_ends_with($uri, '/v1') ? strlen($uri) - 3 : false;
        }
        $path = $pos === false ? $uri : substr($uri, $pos);
        $path = rtrim($path, '/');
        return $path === '' ? '/' : $path;
    }

    private static function clientIp(): string
    {
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        if (Config::get('app.trust_proxy_headers') && in_array($remote, (array) Config::get('app.trusted_proxies', []), true)) {
            $fwd = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
            $first = trim(explode(',', (string) $fwd)[0]);
            if (filter_var($first, FILTER_VALIDATE_IP)) {
                return $first;
            }
        }
        return $remote;
    }

    /** Canonical path that device proofs sign: "/api" + "/v1/…". */
    public function htu(): string
    {
        return '/api' . $this->path;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function bearer(): ?string
    {
        $h = $this->header('authorization');
        if ($h === null || !preg_match('/^Bearer\s+(\S+)$/i', trim($h), $m)) {
            return null;
        }
        return $m[1];
    }

    public function userAgent(): string
    {
        return mb_substr((string) $this->header('user-agent', ''), 0, 255);
    }

    /** Parsed JSON body (array). Invalid JSON → 400. */
    public function json(): array
    {
        if (!$this->jsonParsed) {
            $this->jsonParsed = true;
            if ($this->post) {
                $this->json = $this->post;
            } elseif (trim($this->rawBody) === '') {
                $this->json = [];
            } else {
                try {
                    $decoded = json_decode($this->rawBody, true, 64, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    throw new BadRequestException('Request body is not valid JSON.', 'INVALID_JSON');
                }
                if (!is_array($decoded)) {
                    throw new BadRequestException('Request body must be a JSON object.', 'INVALID_JSON');
                }
                $this->json = $decoded;
            }
        }
        return $this->json;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        $data = $this->json();
        return array_key_exists($key, $data) ? $data[$key] : $default;
    }

    public function query(string $key, mixed $default = null): mixed
    {
        $v = $this->query[$key] ?? $default;
        return is_string($v) ? trim($v) : $v;
    }

    public function queryInt(string $key, ?int $default = null): ?int
    {
        $v = $this->query[$key] ?? null;
        if ($v === null || $v === '' || !preg_match('/^\d{1,18}$/', (string) $v)) {
            return $default;
        }
        return (int) $v;
    }

    public function param(string $name): string
    {
        return (string) ($this->params[$name] ?? '');
    }

    /** Integer route parameter; anything non-numeric is a 404 (never a SQL error). */
    public function paramInt(string $name): int
    {
        $v = $this->params[$name] ?? '';
        if (!preg_match('/^[1-9]\d{0,17}$/', (string) $v)) {
            throw new NotFoundException('Not found');
        }
        return (int) $v;
    }

    public function file(string $name): ?array
    {
        $f = $this->files[$name] ?? null;
        return is_array($f) && isset($f['tmp_name']) ? $f : null;
    }

    public function isMutation(): bool
    {
        return in_array($this->method, ['POST', 'PUT', 'PATCH', 'DELETE'], true);
    }

    public function ifMatchVersion(): ?int
    {
        $h = $this->header('if-match');
        if ($h !== null && preg_match('/^"?(\d+)"?$/', trim($h), $m)) {
            return (int) $m[1];
        }
        $v = $this->json()['row_version'] ?? null;
        return is_int($v) || (is_string($v) && ctype_digit($v)) ? (int) $v : null;
    }

    public function auth(): AuthContext
    {
        if ($this->auth === null) {
            throw new UnauthorizedException();
        }
        return $this->auth;
    }
}
