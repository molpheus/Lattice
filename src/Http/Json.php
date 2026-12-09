<?php

declare(strict_types=1);

namespace Lattice\Http;

final class Json
{
    /** @param array<string, string> $headers */
    public static function response(mixed $value, int $status = 200, array $headers = []): Response
    {
        return new Response(
            json_encode($value, JSON_THROW_ON_ERROR),
            $status,
            [...$headers, 'Content-Type' => 'application/json', 'Cache-Control' => 'no-cache, private'],
        );
    }
}
