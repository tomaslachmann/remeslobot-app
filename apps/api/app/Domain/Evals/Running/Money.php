<?php

namespace App\Domain\Evals\Running;

use App\Domain\Ai\Calls\MicroUsd;
use InvalidArgumentException;

/**
 * Převod mezi USD z příkazové řádky a mikro-USD, ve kterých počítá záznam volání.
 */
final class Money
{
    public static function usd(int $microUsd): string
    {
        return MicroUsd::format($microUsd);
    }

    /**
     * @throws InvalidArgumentException když `$usd` není kladné číslo
     */
    public static function microUsd(string $usd): int
    {
        if (preg_match('/^\d+(\.\d{1,6})?$/', $usd) !== 1 || (float) $usd <= 0) {
            throw new InvalidArgumentException("`--max-cost` má být kladná částka v USD (např. 0.50), je „{$usd}“.");
        }

        return (int) round((float) $usd * 1_000_000);
    }
}
