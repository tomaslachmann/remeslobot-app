<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures;

use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Support\Registry\NamedRegistry;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Registr druhů seedu ({@see Fixture}).
 *
 * @extends NamedRegistry<Fixture>
 */
final class Fixtures extends NamedRegistry
{
    /**
     * Seedy z `fixtures` případu v pořadí registrace modulů.
     *
     * @return list<Closure(TurnWorld): void>
     */
    public function prepare(mixed $config): array
    {
        $fixtures = Shape::map($config, 'fixtures', $this->names());
        $seeds = [];

        foreach ($this->all() as $fixture) {
            if (array_key_exists($fixture->name(), $fixtures)) {
                $seeds[] = $fixture->prepare($fixtures[$fixture->name()]);
            }
        }

        return $seeds;
    }

    protected function kind(): string
    {
        return 'Druh seedu';
    }

    protected function type(): string
    {
        return Fixture::class;
    }

    protected function missing(string $name): Throwable
    {
        return new InvalidArgumentException("Neznámý druh seedu `fixtures.{$name}`.");
    }
}
