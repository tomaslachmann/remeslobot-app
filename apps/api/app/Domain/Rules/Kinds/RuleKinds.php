<?php

namespace App\Domain\Rules\Kinds;

use App\Domain\Actions\Rejection;
use App\Domain\Rules\RulesServiceProvider;
use App\Support\Registry\NamedRegistry;
use Throwable;

/**
 * Registr druhů dohod (pod {@see RulesServiceProvider::KINDS}). Jméno přichází ze vstupu akce,
 * proto neznámý druh je odmítnutí, ne chyba nasazení.
 *
 * @extends NamedRegistry<RuleKind>
 */
final class RuleKinds extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Druh dohody';
    }

    protected function type(): string
    {
        return RuleKind::class;
    }

    protected function missing(string $name): Throwable
    {
        return new Rejection('unknown_rule_kind', 'Takový druh dohody neznám.');
    }
}
