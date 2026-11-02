<?php

namespace App\Domain\Ai\Internal;

use App\Domain\Ai\ModelFailed;
use App\Support\Registry\UniqueNames;

/**
 * Registr ovladačů modelu podle jména. Ovladač se zaregistruje pod tagem {@see self::TAG}.
 */
final class Drivers
{
    public const string TAG = 'ai.drivers';

    /** @var array<string, Driver> */
    private array $named;

    /**
     * @param  iterable<Driver>  $drivers
     */
    public function __construct(iterable $drivers)
    {
        $this->named = UniqueNames::index($drivers, fn (Driver $driver) => $driver->name(), 'Ovladač modelu');
    }

    /**
     * @throws ModelFailed když ovladač s tím jménem registrovaný není
     */
    public function get(string $name): Driver
    {
        return $this->named[$name] ?? throw ModelFailed::because("Neznámý ovladač modelu `{$name}` v config/ai.php.");
    }
}
