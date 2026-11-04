<?php

namespace App\Domain\Evals\Cases;

use App\Support\Registry\NamedRegistry;
use InvalidArgumentException;
use Throwable;

/**
 * Registr druhů eval případů ({@see CaseKind}).
 *
 * @extends NamedRegistry<CaseKind>
 */
final class CaseKinds extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Druh eval případu';
    }

    protected function type(): string
    {
        return CaseKind::class;
    }

    /** Jméno druhu je ze souboru případu: neznámé je chyba případu, ne nasazení. */
    protected function missing(string $name): Throwable
    {
        return new InvalidArgumentException("Neznámý `kind` „{$name}“ (známé: ".implode(', ', $this->names()).').');
    }
}
