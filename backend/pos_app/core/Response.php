<?php
/**
 * HTTP response with the standard envelope:
 *   { "success": true, "data": {}, "message": "OK", "errors": null, "meta": {...}, "version": "1" }
 * Errors add "code" and "request_id". Streams are used for large CSV exports.
 */

declare(strict_types=1);

final class Response
{
    public const ENVELOPE_VERSION = '1';

    /** @var callable|null */
    public $stream = null;

    public function __construct(
        public int $status = 200,
        public ?string $body = null,
        public array $headers = []
    ) {
    }

    public static function json(mixed $data = null, int $status = 200, string $message = 'OK', ?array $meta = null, array $headers = []): self
    {
        $payload = [
            'success' => $status < 400,
            'data'    => $data,
            'message' => $message,
            'errors'  => null,
            'meta'    => $meta,
            'version' => self::ENVELOPE_VERSION,
        ];
        return new self($status, json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            ['Content-Type' => 'application/json; charset=utf-8'] + $headers);
    }

    public static function created(mixed $data, string $message = 'Created'): self
    {
        return self::json($data, 201, $message);
    }

    public static function paginated(array $rows, int $page, int $perPage, int $total, array $extraMeta = []): self
    {
        return self::json($rows, 200, 'OK', ['page' => $page, 'per_page' => $perPage, 'total' => $total,
            'pages' => $perPage > 0 ? (int) ceil($total / $perPage) : 0] + $extraMeta);
    }

    public static function error(string $code, string $message, int $status, mixed $errors = null, mixed $data = null, string $requestId = '', array $headers = []): self
    {
        $payload = [
            'success'    => false,
            'code'       => $code,
            'data'       => $data,
            'message'    => $message,
            'errors'     => $errors,
            'meta'       => null,
            'request_id' => $requestId,
            'version'    => self::ENVELOPE_VERSION,
        ];
        return new self($status, json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR),
            ['Content-Type' => 'application/json; charset=utf-8'] + $headers);
    }

    /** Streamed body (CSV exports). $writer receives a php://output handle. */
    public static function stream(callable $writer, string $contentType, string $filename): self
    {
        $r = new self(200, null, [
            'Content-Type'        => $contentType,
            'Content-Disposition' => 'attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) . '"',
            'X-Accel-Buffering'   => 'no',
        ]);
        $r->stream = $writer;
        return $r;
    }

    /** Raw file download (private files through PHP with an auth check). */
    public static function file(string $path, string $contentType, string $downloadName, bool $inline = false): self
    {
        $r = new self(200, null, [
            'Content-Type'        => $contentType,
            'Content-Length'      => (string) filesize($path),
            'Content-Disposition' => ($inline ? 'inline' : 'attachment') . '; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $downloadName) . '"',
        ]);
        $r->stream = static function ($out) use ($path): void {
            $in = fopen($path, 'rb');
            stream_copy_to_stream($in, $out);
            fclose($in);
        };
        return $r;
    }

    public function withHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    /** Decoded envelope (idempotency storage, tests). */
    public function decoded(): ?array
    {
        return $this->body === null ? null : json_decode($this->body, true);
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $k => $v) {
                header($k . ': ' . $v);
            }
        }
        if ($this->stream !== null) {
            @set_time_limit(0);
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            $out = fopen('php://output', 'wb');
            ($this->stream)($out);
            fclose($out);
            return;
        }
        if ($this->body !== null && $this->status !== 204) {
            echo $this->body;
        }
    }
}
