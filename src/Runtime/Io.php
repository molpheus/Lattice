<?php
declare(strict_types=1);
namespace Lattice\Runtime;

/** Operations can use these helpers in both sequential and concurrent execution. */
final class Io
{
    public static function deadline(float $timeout): float
    {
        if (!is_finite($timeout) || $timeout <= 0 || $timeout > 86400) { throw new \InvalidArgumentException('Timeout must be in (0, 86400] seconds.'); }
        return Loop::now() + $timeout;
    }

    public static function sleep(float $seconds): void
    {
        if (!is_finite($seconds) || $seconds < 0 || $seconds > 86400) { throw new \InvalidArgumentException('Sleep must be in [0, 86400] seconds.'); }
        Loop::await(new Wait(null, false, Loop::now() + $seconds));
    }

    public static function read(mixed $stream, int $length, float $timeout = 30): string
    {
        if ($length < 1) { throw new \InvalidArgumentException('Read length must be positive.'); }
        return self::readUntil($stream, $length, self::deadline($timeout));
    }

    /** @internal Shared absolute deadline across an entire framed message. */
    public static function readUntil(mixed $stream, int $length, float $deadline): string
    {
        $blocking = self::nonBlocking($stream);
        try {
            while (true) {
                if (Loop::now() >= $deadline) { throw new \RuntimeException('I/O deadline exceeded.'); }
                $data = @fread($stream, $length);
                if ($data === false) { throw new \RuntimeException('Cannot read stream.'); }
                if ($data !== '' || feof($stream)) { return $data; }
                Loop::await(new Wait($stream, false, $deadline));
            }
        } finally { if (is_resource($stream)) { stream_set_blocking($stream, $blocking); } }
    }

    public static function write(mixed $stream, string $data, float $timeout = 30): void
    {
        self::writeUntil($stream, $data, self::deadline($timeout));
    }

    /** @internal */
    public static function writeUntil(mixed $stream, string $data, float $deadline): void
    {
        $blocking = self::nonBlocking($stream);
        try {
            $offset = 0;
            while ($offset < strlen($data)) {
                if (Loop::now() >= $deadline) { throw new \RuntimeException('I/O deadline exceeded.'); }
                $written = @fwrite($stream, substr($data, $offset));
                if ($written === false || feof($stream)) { throw new \RuntimeException('Cannot write stream.'); }
                if ($written === 0) { Loop::await(new Wait($stream, true, $deadline)); }
                else { $offset += $written; }
            }
        } finally { if (is_resource($stream)) { stream_set_blocking($stream, $blocking); } }
    }

    private static function nonBlocking(mixed $stream): bool
    {
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') { throw new \InvalidArgumentException('An open stream is required.'); }
        $blocking = stream_get_meta_data($stream)['blocked'] ?? true;
        if (!stream_set_blocking($stream, false)) { throw new \RuntimeException('Cannot set nonblocking stream mode.'); }
        return $blocking;
    }
}
