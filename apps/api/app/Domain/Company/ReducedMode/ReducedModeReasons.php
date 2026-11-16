<?php

namespace App\Domain\Company\ReducedMode;

use App\Domain\Actions\Rejection;
use App\Domain\Company\CompanyServiceProvider;
use App\Support\Registry\NamedRegistry;
use Throwable;

/**
 * Registr důvodů úsporného režimu (pod {@see CompanyServiceProvider::REDUCED_MODE_REASONS}). Důvod
 * přichází ve vstupu akce přepínače, proto neznámý důvod je odmítnutí.
 *
 * @extends NamedRegistry<ReducedModeReason>
 */
final class ReducedModeReasons extends NamedRegistry
{
    /**
     * Jména důvodů, ze kterých se firma vrací sama ({@see ReducedModeReason::fromSpending()}).
     *
     * @return list<string>
     */
    public function fromSpending(): array
    {
        return array_values(array_map(
            fn (ReducedModeReason $reason) => $reason->name(),
            array_filter($this->all(), fn (ReducedModeReason $reason) => $reason->fromSpending()),
        ));
    }

    protected function kind(): string
    {
        return 'Důvod úsporného režimu';
    }

    protected function type(): string
    {
        return ReducedModeReason::class;
    }

    protected function missing(string $name): Throwable
    {
        return new Rejection('unknown_reduced_mode_reason', "Důvod úsporného režimu {$name} neexistuje.");
    }
}
