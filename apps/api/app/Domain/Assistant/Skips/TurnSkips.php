<?php

namespace App\Domain\Assistant\Skips;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FallbackReason;
use App\Support\Registry\NamedRegistry;

/**
 * Registr pojistek tahu bez modelu (pod {@see AssistantServiceProvider::SKIPS}). Ptají se v pořadí registrace
 * a první pojistka, která vrátí důvod, rozhodne.
 *
 * @extends NamedRegistry<TurnSkip>
 */
final class TurnSkips extends NamedRegistry
{
    /** Důvod, proč tah skončí bez modelu; `null` = model zavolat smí. */
    public function reason(AssistantTurn $turn): ?FallbackReason
    {
        foreach ($this->all() as $skip) {
            $reason = $skip->reason($turn);

            if ($reason !== null) {
                return $reason;
            }
        }

        return null;
    }

    protected function kind(): string
    {
        return 'Pojistka tahu bez modelu';
    }

    protected function type(): string
    {
        return TurnSkip::class;
    }
}
