<?php

declare(strict_types=1);

namespace Lattice\Http;

/** The message is deliberately public and may be returned to the client. */
final class HttpException extends \InvalidArgumentException
{
    /** @param array<string, string> $headers */
    public function __construct(public readonly int $status, string $message, public readonly array $headers = [])
    {
        if ($status < 400 || $status > 599) {
            throw new \InvalidArgumentException('HTTP errors require a 400..599 status.');
        }
        new Response('', $status, $headers);
        parent::__construct($message);
    }
}
