<?php

declare(strict_types=1);

namespace Lattice\Http;

final readonly class Response
{
    public string $body;
    /** @var array<string, string> */
    public array $headers;
    /** @param array<string, string> $headers */
    public function __construct(
        string $body,
        public int $status = 200,
        array $headers = [],
    ) {
        if ($status < 100 || $status > 599) {
            throw new \InvalidArgumentException('Invalid HTTP status.');
        }
        $normalized = []; $names = [];
        foreach ($headers as $name => $value) {
            if (!is_string($name) || !is_string($value) || !preg_match('/^[!#$%&\x27*+.^_`|~0-9a-z-]+$/iD', $name) || preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $value)) {
                throw new \InvalidArgumentException('Invalid HTTP response header.');
            }
            $key = strtolower($name);
            if (isset($names[$key])) { unset($normalized[$names[$key]]); }
            $names[$key] = $name; $normalized[$name] = $value;
        }
        $headers = $normalized;
        $withoutContent = $status < 200 || in_array($status, [204, 205, 304], true);
        if ($withoutContent) {
            foreach (array_keys($headers) as $name) {
                if (in_array(strtolower($name), ['content-length', 'transfer-encoding'], true)) { unset($headers[$name]); }
            }
        }
        $this->body = $withoutContent ? '' : $body;
        $this->headers = $headers;
    }

    public function withoutBody(): self
    {
        if ($this->status < 200 || in_array($this->status, [204, 205, 304], true)) { return new self('', $this->status, $this->headers); }
        $headers = $this->headers; $hasLength = false; $chunked = false;
        foreach ($headers as $name => $value) {
            $hasLength = $hasLength || strtolower($name) === 'content-length';
            $chunked = $chunked || strtolower($name) === 'transfer-encoding';
        }
        if ($this->body === '' && $hasLength && !$chunked) { return new self('', $this->status, $headers); }
        foreach (array_keys($headers) as $name) { if (strtolower($name) === 'content-length') { unset($headers[$name]); } }
        if (!$chunked) { $headers['Content-Length'] = (string) strlen($this->body); }
        return new self('', $this->status, $headers);
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }
        echo $this->body;
    }
}
