<?php

namespace App\Domain\Evals\Kinds\Turn\Outcome;

use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Support\Registry\NamedRegistry;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Registr kontrol koncového stavu ({@see OutcomeCheck}).
 *
 * @extends NamedRegistry<OutcomeCheck>
 */
final class OutcomeChecks extends NamedRegistry
{
    /**
     * Kontroly z `outcome` případu v pořadí registrace modulů. Prázdný `outcome` by neověřil
     * nic, proto aspoň jedna.
     *
     * @return list<Closure(TurnWorld): list<string>>
     */
    public function prepare(mixed $config): array
    {
        $outcome = Shape::map($config, 'outcome', $this->names());
        $checks = [];

        foreach ($this->all() as $check) {
            if (array_key_exists($check->name(), $outcome)) {
                $checks[] = $check->prepare($outcome[$check->name()]);
            }
        }

        return $checks === []
            ? throw new InvalidArgumentException('`outcome` nic neověřuje: případ `turn` potřebuje aspoň jednu kontrolu koncového stavu.')
            : $checks;
    }

    protected function kind(): string
    {
        return 'Kontrola koncového stavu';
    }

    protected function type(): string
    {
        return OutcomeCheck::class;
    }

    protected function missing(string $name): Throwable
    {
        return new InvalidArgumentException("Neznámá kontrola `outcome.{$name}`.");
    }
}
