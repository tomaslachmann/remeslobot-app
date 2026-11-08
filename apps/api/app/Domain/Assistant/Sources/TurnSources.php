<?php

namespace App\Domain\Assistant\Sources;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurn;
use App\Support\Registry\NamedRegistry;

/**
 * Registr zdrojů tahu (pod {@see AssistantServiceProvider::SOURCES}). Podnět bez modulu je chyba registrace.
 *
 * @extends NamedRegistry<TurnSource>
 */
final class TurnSources extends NamedRegistry
{
    public function of(AssistantTurn $turn): TurnSource
    {
        return $this->get($turn->trigger);
    }

    protected function kind(): string
    {
        return 'Zdroj tahu';
    }

    protected function type(): string
    {
        return TurnSource::class;
    }
}
