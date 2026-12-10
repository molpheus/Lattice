<?php
declare(strict_types=1);
$worker = require __DIR__ . '/worker.php';
$token = getenv('LATTICE_WORKER_TOKEN');
if (!is_string($token) || strlen($token) < 32) { \Lattice\Http\Json::response(['error' => 'Worker is not configured.'], 503)->send(); return; }
try {
    $response = $worker->http(\Lattice\Http\Request::fromGlobals(), $token);
} catch (\Lattice\Http\HttpException $error) {
    $response = \Lattice\Http\Json::response(['error' => $error->getMessage()], $error->status);
} catch (\Throwable) {
    $response = \Lattice\Http\Json::response(['error' => 'Worker failed.'], 500);
}
$response->send();
