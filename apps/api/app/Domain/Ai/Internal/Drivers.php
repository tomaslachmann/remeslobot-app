<?php

namespace App\Domain\Ai\Internal;

use App\Domain\Ai\ModelFailed;
use App\Support\Registry\NamedRegistry;

/**
 * Registr ovladačů modelu podle jména. Ovladač se zaregistruje pod tagem {@see self::TAG}.
 *
 * @extends NamedRegistry<Driver>
 */
final class Drivers extends NamedRegistry
{
    public const string TAG = 'ai.drivers';

    protected function kind(): string
    {
        return 'Ovladač modelu';
    }

    protected function type(): string
    {
        return Driver::class;
    }

    protected function missing(string $name): ModelFailed
    {
        return ModelFailed::because("Neznámý ovladač modelu `{$name}` v config/ai.php.");
    }
}
