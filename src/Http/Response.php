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
        foreach ($headers as $name => $value) {
            if (!preg_match('/^[!#$%&\x27*+.^_`|~0-9a-z-]+$/iD', $name) || strpbrk($value, "\r\n") !== false) {
                throw new \InvalidArgumentException('Invalid HTTP response header.');
            }
        }
        $withoutContent = $status < 200 || in_array($status, [204, 304], true);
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
        if ($this->status < 200 || in_array($this->status, [204, 304], true)) { return new self('', $this->status, $this->headers); }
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
