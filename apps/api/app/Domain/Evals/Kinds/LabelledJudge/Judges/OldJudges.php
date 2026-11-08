<?php

namespace App\Domain\Evals\Kinds\LabelledJudge\Judges;

use App\Support\Registry\NamedRegistry;
use InvalidArgumentException;
use Throwable;

/**
 * Registr starých soudců podle druhu položky sady ({@see OldJudge}).
 *
 * TODO(#569): po přepnutí na promptfoo se smaže.
 *
 * @extends NamedRegistry<OldJudge>
 */
final class OldJudges extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Starý soudce označené sady';
    }

    protected function type(): string
    {
        return OldJudge::class;
    }

    /** Druh je ze souboru sady: neznámý je chyba sady, ne nasazení. */
    protected function missing(string $name): Throwable
    {
        return new InvalidArgumentException("Starý soudce pro druh „{$name}“ není (známé: ".implode(', ', $this->names()).').');
    }
}
