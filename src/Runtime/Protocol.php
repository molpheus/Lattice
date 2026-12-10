<?php
declare(strict_types=1);
namespace Lattice\Runtime;

/** @internal Versioned JSON framing shared by process and remote clients. */
final class Protocol
{
    public const MAX_BYTES = 1048576;

    public static function request(Job $job, Codec $codec): array
    {
        return ['version' => 1, 'id' => $job->id, 'intent' => $job->intent, 'inputs' => array_map($codec->encode(...), $job->inputs)];
    }

    public static function encode(array $data): string
    {
        $json = json_encode($data, JSON_THROW_ON_ERROR);
        if (strlen($json) > self::MAX_BYTES) { throw new \InvalidArgumentException('Worker message exceeds the size limit.'); }
        return $json;
    }

    public static function response(string $json, Job $job, Codec $codec): object
    {
        if (strlen($json) > self::MAX_BYTES) { throw new \RuntimeException('Worker response exceeds the size limit.'); }
        try { $data = json_decode($json, true, 128, JSON_THROW_ON_ERROR); } catch (\JsonException) { throw new \RuntimeException('Invalid worker response JSON.'); }
        if (!is_array($data) || ($data['version'] ?? null) !== 1 || ($data['id'] ?? null) !== $job->id || !is_bool($data['ok'] ?? null)) { throw new \RuntimeException('Worker response identity mismatch.'); }
        if (!$data['ok']) {
            $code = $data['error']['code'] ?? null;
            if (!in_array($code, ['invalid_request', 'invalid_input', 'forbidden', 'execution_failed', 'reset_failed'], true)) { throw new \RuntimeException('Invalid worker error response.'); }
            throw new RemoteExecutionException($code);
        }
        if (!is_array($data['result'] ?? null)) { throw new \RuntimeException('Worker response has no Fact.'); }
        return $codec->decode($data['result']);
    }

    public static function readLine(mixed $stream, float $deadline, int $maxBytes = self::MAX_BYTES): string
    {
        $line = ''; $blocking = stream_get_meta_data($stream)['blocked'] ?? true;
        stream_set_blocking($stream, false);
        try {
            while (strlen($line) <= $maxBytes) {
                if (Loop::now() >= $deadline) { throw new \RuntimeException('Worker deadline exceeded; completion may be unknown.'); }
                $chunk = @fgets($stream, min(8192, $maxBytes - strlen($line) + 2));
                if ($chunk === false || $chunk === '') {
                    if (feof($stream)) { throw new \RuntimeException('Worker connection closed; completion may be unknown.'); }
                    Loop::await(new Wait($stream, false, $deadline)); continue;
                }
                $line .= $chunk;
                if (str_ends_with($line, "\n")) { return substr($line, 0, -1); }
            }
            throw new \RuntimeException('Worker frame exceeds the size limit.');
        } finally { if (is_resource($stream)) { stream_set_blocking($stream, $blocking); } }
    }
}
