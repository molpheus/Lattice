<?php

declare(strict_types=1);

namespace Lattice\Http;

final class Json
{
    /** @param array<string, string> $headers */
    public static function response(mixed $value, int $status = 200, array $headers = []): Response
    {
        // Remove every casing before adding defaults; replacing an existing PHP
        // array key alone does not move it behind differently cased duplicates.
        foreach (array_keys($headers) as $name) {
            if (is_string($name) && in_array(strtolower($name), ['content-type', 'cache-control'], true)) { unset($headers[$name]); }
        }
        return new Response(
            $status < 200 || in_array($status, [204, 205, 304], true) ? '' : json_encode($value, JSON_THROW_ON_ERROR),
            $status,
            [...$headers, 'Content-Type' => 'application/json', 'Cache-Control' => 'no-cache, private'],
        );
    }
}
