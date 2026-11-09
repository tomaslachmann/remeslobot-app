<?php

namespace App\Domain\Drawer\Records;

use App\Support\Registry\Named;
use InvalidArgumentException;

/**
 * Co smí druh záznamu sčítat (`get_total`, #846): stálé jméno a popis pro model.
 */
final readonly class Measure
{
    public function __construct(public string $name, public string $description)
    {
        if (preg_match('/'.Named::PATTERN.'/', $name) !== 1) {
            throw new InvalidArgumentException("Součet má jméno „{$name}“ mimo tvar ".Named::PATTERN.'.');
        }
    }
}
