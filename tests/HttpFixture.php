<?php

declare(strict_types=1);

namespace Lattice\HttpTests;

use Lattice\Application;
use Lattice\Benchmarks\DoubleValue;
use Lattice\Benchmarks\Multiplier;
use Lattice\Benchmarks\Operations;
use Lattice\Benchmarks\Result;
use Lattice\Benchmarks\Seed;
use Lattice\Benchmarks\Shared;
use Lattice\Exception\InputException;
use Lattice\Http\Router;

/** HTTP integration fixture with no external framework or comparison dependency. */
final class Fixture
{
    public static function seed(string $value): Seed
    {
        if (!preg_match('/^[0-9]{1,7}$/D', $value) || (int) $value < 1 || (int) $value > 1000000) {
            throw new InputException('Value must be an integer between 1 and 1000000.');
        }
        return new Seed((int) $value);
    }

    public static function application(): Application
    {
        $app = new Application();
        $app->register(Operations::class);
        $app->resource(Multiplier::class, DoubleValue::class);
        $app->intent('single')->input(Seed::class)->result(Shared::class);
        $app->intent('diamond')->input(Seed::class)->result(Result::class);
        return $app;
    }

    public static function router(): Router
    {
        $router = new Router(self::application());
        foreach (['single', 'diamond'] as $intent) {
            $router->get('/' . $intent . '/{value}')
                ->intent($intent)
                ->bind('value', Seed::class, self::seed(...));
        }
        return $router->compile();
    }
}
