<?php

declare(strict_types=1);

namespace Lattice\Http;

final readonly class Request
{
    public string $method;
    public string $path;

    public function __construct(string $method, string $uri)
    {
        $this->method = strtoupper($method);
        $path = parse_url($uri, PHP_URL_PATH);
        if (!is_string($path) || !str_starts_with($path, '/')) {
            throw new \InvalidArgumentException('Request URI must contain an absolute path.');
        }
        $this->path = $path;
    }

    public static function fromGlobals(): self
    {
        return new self($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/');
    }
}
