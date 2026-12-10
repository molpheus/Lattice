<?php

declare(strict_types=1);

namespace Lattice\Http;

use Lattice\Application;
use Lattice\Exception\DefinitionException;
use Lattice\Exception\InputException;
use Lattice\Exception\ConstraintViolation;

/** HTTP entry points share the same Intent, Constraint and Effect execution engine. */
final class Router
{
    /** @var list<Route> */
    private array $routes = [];
    private bool $compiled = false;
    private ?\Closure $errorHandler = null;

    public function __construct(private readonly Application $app)
    {
    }

    public function get(string $path): Route
    {
        return $this->map(['GET', 'HEAD'], $path);
    }

    public function post(string $path): Route { return $this->map('POST', $path); }
    public function put(string $path): Route { return $this->map('PUT', $path); }
    public function patch(string $path): Route { return $this->map('PATCH', $path); }
    public function delete(string $path): Route { return $this->map('DELETE', $path); }
    public function options(string $path): Route { return $this->map('OPTIONS', $path); }
    public function head(string $path): Route { return $this->map('HEAD', $path); }

    /** @param string|list<string> $methods */
    public function map(string|array $methods, string $path): Route
    {
        $methods = is_string($methods) ? [$methods] : $methods;
        if ($methods === []) { throw new DefinitionException('At least one route method is required.'); }
        foreach ($methods as &$method) {
            if (!is_string($method) || !in_array(strtoupper($method), ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'], true)) {
                throw new DefinitionException('Unsupported route method.');
            }
            $method = strtoupper($method);
        }
        unset($method);
        $methods = array_values(array_unique($methods));
        if (in_array('GET', $methods, true) && !in_array('HEAD', $methods, true)) { $methods[] = 'HEAD'; }
        $route = new Route($path, function (): void { $this->compiled = false; }, $methods);
        foreach ($this->routes as $existing) {
            if ($existing->shape === $route->shape && array_intersect($existing->methods, $methods) !== []) {
                throw new DefinitionException("Duplicate HTTP route {$path}.");
            }
        }
        $this->routes[] = $route;
        $this->compiled = false;
        return $route;
    }

    public function compile(): self
    {
        $this->compiled = false;
        $this->app->plans();
        foreach ($this->routes as $route) {
            $route->validate($this->app);
        }
        $this->compiled = true;
        return $this;
    }

    public function handle(Request $request): Response
    {
        try {
            if (!$this->compiled) {
                $this->compile();
            }
            $response = $this->dispatch($request);
        } catch (\Throwable $error) {
            $response = $this->renderError($error, $request);
        }
        return $request->method === 'HEAD' ? $response->withoutBody() : $response;
    }

    public function onError(\Closure $handler): self
    {
        $this->errorHandler = $handler;
        return $this;
    }

    public function handleGlobals(int $maxBodyBytes = Request::DEFAULT_MAX_BODY_BYTES): Response
    {
        try { return $this->handle(Request::fromGlobals($maxBodyBytes)); } catch (\Throwable $error) {
            $response = $this->renderError($error, null);
            return strtoupper($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD' ? $response->withoutBody() : $response;
        }
    }

    private function renderError(\Throwable $error, ?Request $request): Response
    {
        if ($this->errorHandler !== null) {
            try {
                $response = ($this->errorHandler)($error, $request);
                if ($response instanceof Response) { return $response; }
                if ($response !== null) { throw new DefinitionException('Error handler must return a Response or null.'); }
            } catch (\Throwable) { return Json::response(['error' => 'Internal server error.'], 500); }
        }
        try { return match (true) {
            $error instanceof HttpException => Json::response(['error' => $error->getMessage()], $error->status, $error->headers),
            $error instanceof ConstraintViolation => Json::response(['error' => 'Forbidden.'], 403),
            $error instanceof InputException => Json::response(['error' => 'Invalid input.'], 422),
            default => Json::response(['error' => 'Internal server error.'], 500),
        }; } catch (\Throwable) { return Json::response(['error' => 'Internal server error.'], 500); }
    }

    private function dispatch(Request $request): Response
    {
        $allowed = [];
        foreach ($this->routes as $route) {
            $values = $route->match($request->path);
            if ($values === null) {
                continue;
            }
            $allowed = [...$allowed, ...$route->methods];
            if (!in_array($request->method, $route->methods, true)) {
                continue;
            }
            return $route->execute($this->app, $values, $request);
        }
        if ($allowed !== []) { return Json::response(['error' => 'Method not allowed.'], 405, ['Allow' => implode(', ', array_unique($allowed))]); }
        return Json::response(['error' => 'Not found.'], 404);
    }
}
