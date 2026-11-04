<?php

namespace App\Domain\Ai\Calls;

/**
 * Útrata volání modelu se počítá v mikro-USD; ke čtení jako USD na šest míst.
 */
final class MicroUsd
{
    public static function format(int $microUsd): string
    {
        return number_format($microUsd / 1_000_000, 6, '.', '');
    }
}
