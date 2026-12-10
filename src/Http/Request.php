<?php

declare(strict_types=1);

namespace Lattice\Http;

final readonly class Request
{
    public string $method;
    public string $path;
    /** @var array<string, string> */
    public array $headers;
    private array $queryData;
    public const DEFAULT_MAX_BODY_BYTES = 1048576;

    /** @param array<string, string> $headers */
    public function __construct(string $method, string $uri, array $headers = [], public string $body = '', int $maxBodyBytes = self::DEFAULT_MAX_BODY_BYTES)
    {
        if (!preg_match('/^[!#$%&\x27*+.^_`|~0-9a-z-]+$/iD', $method) || preg_match('/[\x00-\x20\x7f]/', $uri) || str_contains($uri, '#')) {
            throw new HttpException(400, 'Invalid request target or method.');
        }
        if ($maxBodyBytes < 0) { throw new \InvalidArgumentException('Body size limit must be non-negative.'); }
        if (strlen($body) > $maxBodyBytes) { throw new HttpException(413, 'Request body too large.'); }
        $this->method = strtoupper($method);
        try { $parts = parse_url($uri); } catch (\ValueError) { $parts = false; }
        $path = is_array($parts) ? ($parts['path'] ?? null) : null;
        if (!is_string($path) || !str_starts_with($path, '/')) {
            throw new HttpException(400, 'Request URI must contain an absolute path.');
        }
        $this->path = $path;
        $normalized = [];
        foreach ($headers as $name => $value) {
            if (!is_string($name) || !is_string($value) || !preg_match('/^[!#$%&\x27*+.^_`|~0-9a-z-]+$/iD', $name) || preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $value)) {
                throw new HttpException(400, 'Invalid request header.');
            }
            $key = strtolower($name);
            if (isset($normalized[$key])) { throw new HttpException(400, 'Duplicate request header.'); }
            $normalized[$key] = trim($value);
        }
        $this->headers = $normalized;
        $this->queryData = self::decodeFields($parts['query'] ?? '');
    }

    public static function fromGlobals(int $maxBodyBytes = self::DEFAULT_MAX_BODY_BYTES): self
    {
        if ($maxBodyBytes < 0 || $maxBodyBytes === PHP_INT_MAX) { throw new \InvalidArgumentException('Invalid body size limit.'); }
        $headers = [];
        foreach ($_SERVER as $name => $value) {
            if (str_starts_with($name, 'HTTP_')) { $headers[strtolower(str_replace('_', '-', substr($name, 5)))] = $value; }
        }
        foreach (['CONTENT_TYPE' => 'Content-Type', 'CONTENT_LENGTH' => 'Content-Length'] as $key => $name) {
            if (isset($_SERVER[$key])) { $headers[strtolower($name)] = $_SERVER[$key]; }
        }
        $length = $_SERVER['CONTENT_LENGTH'] ?? null;
        if ($length !== null && (!is_string($length) || !preg_match('/^[0-9]+$/D', $length))) {
            throw new HttpException(400, 'Invalid Content-Length.');
        }
        if ($length !== null && (float) $length > $maxBodyBytes) { throw new HttpException(413, 'Request body too large.'); }
        $body = file_get_contents('php://input', false, null, 0, $maxBodyBytes + 1);
        if ($body === false) { throw new HttpException(400, 'Cannot read request body.'); }
        return new self($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/', $headers, $body, $maxBodyBytes);
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function query(?string $name = null, mixed $default = null): mixed
    {
        return $name === null ? $this->queryData : ($this->queryData[$name] ?? $default);
    }

    /** @return array<string, mixed> */
    public function json(): array
    {
        $type = strtolower(trim(explode(';', $this->header('Content-Type', ''))[0]));
        if ($type !== 'application/json' && !preg_match('~^application/[a-z0-9!#$&^_.+-]+\+json$~D', $type)) {
            throw new HttpException(415, 'Expected a JSON Content-Type.');
        }
        try { $value = json_decode($this->body, true, 512, JSON_THROW_ON_ERROR); } catch (\JsonException) {
            throw new HttpException(400, 'Malformed JSON body.');
        }
        if (!is_array($value) || !str_starts_with(ltrim($this->body), '{')) {
            throw new HttpException(400, 'JSON body must be an object.');
        }
        return $value;
    }

    /** @return array<string, mixed> */
    public function form(): array
    {
        if (strtolower(trim(explode(';', $this->header('Content-Type', ''))[0])) !== 'application/x-www-form-urlencoded') {
            throw new HttpException(415, 'Expected an URL-encoded form Content-Type.');
        }
        return self::decodeFields($this->body);
    }

    private static function decodeFields(string $encoded): array
    {
        if ($encoded === '') { return []; }
        set_error_handler(static function (): never { throw new HttpException(400, 'Invalid query or form data.'); });
        try { parse_str($encoded, $data); } finally { restore_error_handler(); }
        return $data;
    }
}
