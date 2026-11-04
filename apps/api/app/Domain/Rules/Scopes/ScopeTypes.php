<?php

namespace App\Domain\Rules\Scopes;

use App\Domain\Actions\Rejection;
use App\Domain\Rules\RulesServiceProvider;
use App\Support\Registry\NamedRegistry;
use Throwable;

/**
 * Registr typů rozsahu dohody (pod {@see RulesServiceProvider::SCOPES}). Jméno přichází ze vstupu
 * akce, proto neznámý typ je odmítnutí, ne chyba nasazení.
 *
 * @extends NamedRegistry<ScopeType>
 */
final class ScopeTypes extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Rozsah dohody';
    }

    protected function type(): string
    {
        return ScopeType::class;
    }

    protected function missing(string $name): Throwable
    {
        return new Rejection('invalid_rule_scope', 'Takový rozsah dohody neznám.');
    }
}
