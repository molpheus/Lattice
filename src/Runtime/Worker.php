<?php
declare(strict_types=1);
namespace Lattice\Runtime;

use Lattice\Application;
use Lattice\Exception\ConstraintViolation;
use Lattice\Exception\DefinitionException;
use Lattice\Exception\InputException;
use Lattice\Http\Json;
use Lattice\Http\Request;
use Lattice\Http\Response;

/** Reuses plans and stateless services; always creates a new Intent Context. */
final class Worker
{
    private bool $healthy = true;
    public function __construct(private readonly Application $app, private readonly Codec $codec, private readonly bool $concurrent = false)
    {
        $app->plans();
    }

    public function healthy(): bool { return $this->healthy; }

    public function handle(array $request): array
    {
        $id = is_string($request['id'] ?? null) && preg_match('/^[a-zA-Z0-9._:-]{1,128}$/D', $request['id']) ? $request['id'] : null;
        $failure = static fn (string $code): array => ['version' => 1, 'id' => $id, 'ok' => false, 'error' => ['code' => $code]];
        if (!$this->healthy) { return $failure('reset_failed'); }
        $level = ob_get_level(); ob_start();
        try {
            try {
                if (($request['version'] ?? null) !== 1 || $id === null || !is_string($request['intent'] ?? null) || !is_array($request['inputs'] ?? null) || !array_is_list($request['inputs'])) { throw new \InvalidArgumentException('Invalid worker request.'); }
                $inputs = [];
                foreach ($request['inputs'] as $fact) { if (!is_array($fact)) { throw new \InvalidArgumentException('Invalid input Fact.'); } $inputs[] = $this->codec->decode($fact); }
                $job = new Job($request['intent'], $inputs, $id);
            } catch (\InvalidArgumentException|\TypeError $error) { $job = null; $response = $failure('invalid_request'); }
            if ($job !== null) {
                try { $plan = $this->app->plan($job->intent); }
                catch (DefinitionException) { $plan = null; $response = $failure('invalid_input'); }
                if ($plan !== null) {
                    try {
                        $result = $this->concurrent ? $plan->executeConcurrent($job->inputs) : $plan->execute(...$job->inputs);
                        $response = ['version' => 1, 'id' => $id, 'ok' => true, 'result' => $this->codec->encode($result)];
                        Protocol::encode($response); // Validate size/JSON before publishing a response.
                    } catch (ConstraintViolation) { $response = $failure('forbidden'); }
                    catch (InputException) { $response = $failure('invalid_input'); }
                    catch (\Throwable) { $response = $failure('execution_failed'); }
                }
            }
        } catch (\Throwable) { $response = $failure('execution_failed'); }
        finally {
            try { $this->app->reset(); } catch (\Throwable) { $this->healthy = false; }
            while (ob_get_level() > $level) { ob_end_clean(); }
        }
        return !$this->healthy ? $failure('reset_failed') : $response;
    }

    public function serve(mixed $input, mixed $output, int $maxJobs = 0): int
    {
        if ($maxJobs < 0) { throw new \InvalidArgumentException('Maximum jobs must be non-negative.'); }
        $count = 0;
        while ($maxJobs === 0 || $count < $maxJobs) {
            // An idle persistent socket is not an incomplete message. Poll before the
            // blocking line read so default_socket_timeout only applies after data arrives.
            $metadata = stream_get_meta_data($input);
            if (str_starts_with($metadata['stream_type'], 'tcp_socket') && ($metadata['unread_bytes'] ?? 0) === 0) {
                $read = [$input]; $write = null; $except = null;
                if (@stream_select($read, $write, $except, null) === false) { return 1; }
            }
            $line = fgets($input, Protocol::MAX_BYTES + 2);
            if ($line === false) { return feof($input) ? 0 : 1; }
            if (!str_ends_with($line, "\n") || strlen(rtrim($line, "\r\n")) > Protocol::MAX_BYTES) { return 2; }
            try { $request = json_decode($line, true, 128, JSON_THROW_ON_ERROR); } catch (\JsonException) { $request = []; }
            $response = $this->handle(is_array($request) ? $request : []);
            $encoded = Protocol::encode($response) . "\n";
            $offset = 0;
            while ($offset < strlen($encoded)) { $n = @fwrite($output, substr($encoded, $offset)); if ($n === false || $n === 0) { return 1; } $offset += $n; }
            fflush($output); ++$count;
            if (!$this->healthy) { return 1; }
        }
        return 0;
    }

    /** A bearer-authenticated endpoint for trusted peers, using the same bounded protocol. */
    public function http(Request $request, string $token): Response
    {
        $response = $this->httpResponse($request, $token);
        return $request->method === 'HEAD' ? $response->withoutBody() : $response;
    }

    private function httpResponse(Request $request, string $token): Response
    {
        if (strlen($token) < 32 || preg_match('/[\r\n\0]/', $token)) { throw new \InvalidArgumentException('Worker token must contain at least 32 bytes without control separators.'); }
        if (!hash_equals('Bearer ' . $token, $request->header('Authorization', ''))) { return Json::response(['error' => 'Unauthorized.'], 401); }
        if ($request->method !== 'POST') { return Json::response(['error' => 'Method not allowed.'], 405, ['Allow' => 'POST']); }
        if (strlen($request->body) > Protocol::MAX_BYTES) { return Json::response(['error' => 'Request too large.'], 413); }
        try { $data = $request->json(); } catch (\Lattice\Http\HttpException $error) { return Json::response(['error' => $error->getMessage()], $error->status); }
        return Json::response($this->handle($data));
    }
}
