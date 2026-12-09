<?php

declare(strict_types=1);

namespace Lattice\Example\Compiled;

use Lattice\Application;
use Lattice\Attribute\Operation;

require dirname(__DIR__) . '/autoload.php';

final readonly class Number
{
    public function __construct(public int $value)
    {
    }
}

final readonly class Doubled
{
    public function __construct(public int $value)
    {
    }
}

final class DoubleNumber
{
    #[Operation]
    public function execute(Number $number): Doubled
    {
        return new Doubled($number->value * 2);
    }
}

$app = new Application();
$app->register(DoubleNumber::class);
$app->intent('number.double')->input(Number::class)->result(Doubled::class);
return $app;
