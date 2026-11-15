<?php

namespace App\Domain\Assistant\Starts;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\Modes\TurnMode;
use App\Support\Registry\NamedRegistry;

/**
 * Registr startů tahu (pod {@see AssistantServiceProvider::STARTS}). Podnět, ze kterého režim
 * začíná ({@see TurnMode::startsFrom()}), bez modulu je chyba registrace.
 *
 * @extends NamedRegistry<TurnStart>
 */
final class TurnStarts extends NamedRegistry
{
    public function of(TurnMode $mode): TurnStart
    {
        return $this->get($mode->startsFrom());
    }

    protected function kind(): string
    {
        return 'Start tahu';
    }

    protected function type(): string
    {
        return TurnStart::class;
    }
}
