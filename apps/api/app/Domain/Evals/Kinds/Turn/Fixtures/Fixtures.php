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
     * Seedy z `fixtures` případu v pořadí registrace modulů. Aspoň jeden musí začít rozhovor
     * zákazníka ({@see Fixture::opensConversation()}), jinak by tahy neměly místnost.
     *
     * @return list<Closure(TurnWorld): void>
     */
    public function prepare(mixed $config): array
    {
        $fixtures = Shape::map($config, 'fixtures', $this->names());
        $seeds = [];
        $conversation = [];

        foreach ($this->all() as $fixture) {
            if ($fixture->opensConversation()) {
                $conversation[] = $fixture->name();
            }
            if (array_key_exists($fixture->name(), $fixtures)) {
                $seeds[] = $fixture->prepare($fixtures[$fixture->name()]);
            }
        }

        return array_intersect($conversation, array_keys($fixtures)) === []
            ? throw new InvalidArgumentException('`fixtures` nezačínají rozhovor zákazníka: chybí '.implode(' nebo ', array_map(fn (string $name) => "`{$name}`", $conversation)).'.')
            : $seeds;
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
