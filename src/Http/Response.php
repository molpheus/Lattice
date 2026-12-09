<?php

declare(strict_types=1);

namespace Lattice\Http;

final readonly class Response
{
    /** @param array<string, string> $headers */
    public function __construct(
        public string $body,
        public int $status = 200,
        public array $headers = [],
    ) {
        if ($status < 100 || $status > 599) {
            throw new \InvalidArgumentException('Invalid HTTP status.');
        }
        foreach ($headers as $name => $value) {
            if (!preg_match('/^[!#$%&\x27*+.^_`|~0-9a-z-]+$/iD', $name) || strpbrk($value, "\r\n") !== false) {
                throw new \InvalidArgumentException('Invalid HTTP response header.');
            }
        }
    }

    public function withoutBody(): self
    {
        return new self('', $this->status, [...$this->headers, 'Content-Length' => (string) strlen($this->body)]);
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
