<?php

declare(strict_types=1);

namespace Lattice\Http;

use Lattice\Application;
use Lattice\Exception\DefinitionException;
use Lattice\Exception\InputException;

/** A small GET/HEAD JSON adapter. Authentication and sessions are separate concerns. */
final class Router
{
    /** @var list<Route> */
    private array $routes = [];
    private bool $compiled = false;

    public function __construct(private readonly Application $app)
    {
    }

    public function get(string $path): Route
    {
        $route = new Route($path, function (): void { $this->compiled = false; });
        foreach ($this->routes as $existing) {
            if ($existing->shape === $route->shape) {
                throw new DefinitionException("Duplicate GET route {$path}.");
            }
        }
        $this->routes[] = $route;
        $this->compiled = false;
        return $route;
    }

    public function compile(): self
    {
        $this->compiled = false;
        $this->app->compile();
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
        } catch (InputException) {
            $response = Json::response(['error' => 'Invalid input.'], 422);
        } catch (\Throwable) {
            $response = Json::response(['error' => 'Internal server error.'], 500);
        }
        return $request->method === 'HEAD' ? $response->withoutBody() : $response;
    }

    private function dispatch(Request $request): Response
    {
        foreach ($this->routes as $route) {
            $values = $route->match($request->path);
            if ($values === null) {
                continue;
            }
            if (!in_array($request->method, ['GET', 'HEAD'], true)) {
                return Json::response(['error' => 'Method not allowed.'], 405, ['Allow' => 'GET, HEAD']);
            }
            return $route->execute($this->app, $values);
        }
        return Json::response(['error' => 'Not found.'], 404);
    }
}
