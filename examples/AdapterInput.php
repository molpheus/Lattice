<?php

declare(strict_types=1);

namespace Lattice\Example\Adapters;

use Lattice\Example\Compiled\Number;
use Lattice\Exception\InputException;

function number(mixed $value): Number
{
    if (is_string($value) && preg_match('/^-?[0-9]{1,9}$/D', $value)) { $value = (int) $value; }
    if (!is_int($value) || $value < -999999999 || $value > 999999999) {
        throw new InputException('value must be an integer between -999999999 and 999999999.');
    }
    return new Number($value);
}
