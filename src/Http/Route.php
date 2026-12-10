<?php

declare(strict_types=1);

namespace Lattice\Http;

use Lattice\Application;
use Lattice\Exception\DefinitionException;
use Lattice\Type;

final class Route
{
    private ?string $intentName = null;
    private ?\Closure $formatter = null;
    private array $requestBindings = [];
    private int $status = 200;
    /** @var array<string, array{type: class-string, mapper: \Closure}> */
    private array $bindings = [];
    /** @var list<string> */
    private array $parameters = [];
    private readonly string $regex;
    public readonly string $shape;

    /** @internal Obtain routes through Router. */
    public function __construct(public readonly string $path, private readonly \Closure $onChange, public readonly array $methods = ['GET', 'HEAD'])
    {
        if (!str_starts_with($path, '/') || strpbrk($path, "?#\r\n") !== false) {
            throw new DefinitionException('Route must be an absolute path without query or fragment.');
        }
        $parts = preg_split('/(\{[a-zA-Z_][a-zA-Z0-9_]*\})/', $path, -1, PREG_SPLIT_DELIM_CAPTURE);
        $regex = '';
        $shape = '';
        foreach ($parts as $part) {
            if (preg_match('/^\{([a-zA-Z_][a-zA-Z0-9_]*)\}$/D', $part, $match)) {
                if (in_array($match[1], $this->parameters, true)) {
                    throw new DefinitionException("Duplicate route parameter {$match[1]}.");
                }
                $this->parameters[] = $match[1];
                $regex .= '(?P<' . $match[1] . '>[^/]+)';
                $shape .= '{}';
            } else {
                if (strpbrk($part, '{}') !== false) {
                    throw new DefinitionException('Malformed route placeholder.');
                }
                $regex .= preg_quote($part, '~');
                $shape .= $part;
            }
        }
        $this->regex = '~^' . $regex . '$~D';
        $this->shape = $shape;
    }

    public function intent(string $name): self
    {
        $this->intentName = $name;
        ($this->onChange)();
        return $this;
    }

    public function bind(string $parameter, string $type, \Closure $mapper): self
    {
        if (!in_array($parameter, $this->parameters, true) || isset($this->bindings[$parameter])) {
            throw new DefinitionException("Unknown or duplicate route binding {$parameter}.");
        }
        $this->bindings[$parameter] = ['type' => Type::canonical($type), 'mapper' => $mapper];
        ($this->onChange)();
        return $this;
    }

    /** Convert an Intent result into an HTTP response, e.g. an HTML page. */
    public function output(\Closure $formatter): self
    {
        $this->formatter = $formatter;
        ($this->onChange)();
        return $this;
    }

    /** Map the request and all route parameters into one declared input Fact. */
    public function input(string $type, \Closure $mapper): self
    {
        $this->requestBindings[] = ['type' => Type::canonical($type), 'mapper' => $mapper];
        ($this->onChange)();
        return $this;
    }

    public function status(int $status): self
    {
        if ($status < 200 || $status > 599) { throw new DefinitionException('Route status must be 200..599.'); }
        $this->status = $status;
        return $this;
    }

    /** @return array<string, string>|null */
    public function match(string $path): ?array
    {
        if (!preg_match($this->regex, $path, $matches)) {
            return null;
        }
        $values = [];
        foreach ($this->parameters as $parameter) {
            $values[$parameter] = rawurldecode($matches[$parameter]);
        }
        return $values;
    }

    public function validate(Application $app): void
    {
        if ($this->intentName === null) {
            throw new DefinitionException("Route {$this->path} has no Intent.");
        }
        if ($this->requestBindings === [] && count($this->parameters) !== count($this->bindings)) {
            throw new DefinitionException("Route {$this->path} has unbound parameters.");
        }
        $types = [...array_column($this->bindings, 'type'), ...array_column($this->requestBindings, 'type')];
        $inputs = $app->plan($this->intentName)->inputs;
        sort($types);
        sort($inputs);
        if ($types !== $inputs) {
            throw new DefinitionException("Route {$this->path} bindings must match Intent inputs exactly.");
        }
    }

    /** @param array<string, string> $values */
    public function execute(Application $app, array $values, ?Request $request = null): Response
    {
        $facts = [];
        foreach ($this->bindings as $parameter => $binding) {
            $fact = ($binding['mapper'])($values[$parameter]);
            $type = $binding['type'];
            if (!$fact instanceof $type) {
                throw new DefinitionException("Route mapper must return {$type}.");
            }
            $facts[] = $fact;
        }
        foreach ($this->requestBindings as $binding) {
            if ($request === null) { throw new DefinitionException('Request input mapping requires a Request.'); }
            $fact = ($binding['mapper'])($request, $values);
            $type = $binding['type'];
            if (!$fact instanceof $type) { throw new DefinitionException("Route mapper must return {$type}."); }
            $facts[] = $fact;
        }
        $result = $app->run($this->intentName, ...$facts);
        if ($this->formatter === null) {
            return Json::response($result, $this->status);
        }
        $response = ($this->formatter)($result);
        if (!$response instanceof Response) {
            throw new DefinitionException('Route output formatter must return an HTTP Response.');
        }
        return $response;
    }
}
