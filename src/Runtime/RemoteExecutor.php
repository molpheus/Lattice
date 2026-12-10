<?php
declare(strict_types=1);
namespace Lattice\Runtime;

/** Explicit HTTP delegation, with no redirects or automatic retries. */
final class RemoteExecutor
{
    public function __construct(private readonly string $url, private readonly string $token, private readonly Codec $codec, private readonly float $timeout = 30)
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? null, ['http', 'https'], true) || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) || preg_match('/[\x00-\x20\x7f]/', $url) || strlen($token) < 32 || preg_match('/[\r\n\0]/', $token)) { throw new \InvalidArgumentException('An HTTP(S) endpoint and a bearer token of at least 32 bytes are required.'); }
        Io::deadline($timeout);
    }

    public function run(string $intent, object ...$inputs): object { return $this->dispatch(new Job($intent, $inputs)); }

    public function dispatch(Job $job): object
    {
        $payload = Protocol::encode(Protocol::request($job, $this->codec));
        $context = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\nAuthorization: Bearer " . $this->token . "\r\nConnection: close", 'content' => $payload, 'timeout' => $this->timeout, 'follow_location' => 0, 'max_redirects' => 0, 'ignore_errors' => true], 'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        $stream = @fopen($this->url, 'rb', false, $context);
        if ($stream === false) { throw new \RuntimeException('Remote transport failed; completion may be unknown.'); }
        try {
            $metadata = stream_get_meta_data($stream);
            $headers = $metadata['wrapper_data'] ?? [];
            if (!is_array($headers) || !preg_match('~^HTTP/\S+ 200(?: |$)~', $headers[0] ?? '')) { throw new \RuntimeException('Remote endpoint rejected the request.'); }
            $response = stream_get_contents($stream, Protocol::MAX_BYTES + 1);
            if ($response === false || (stream_get_meta_data($stream)['timed_out'] ?? false)) { throw new \RuntimeException('Remote response deadline exceeded; completion may be unknown.'); }
            return Protocol::response($response, $job, $this->codec);
        } finally { fclose($stream); }
    }
}
