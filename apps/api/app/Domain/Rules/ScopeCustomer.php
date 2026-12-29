<?php

namespace App\Domain\Rules;

use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Targets\EntityRef;
use App\Domain\People\Person;

/**
 * Zákazník, kterého se dohoda na rozsahu týká: člověk, ke kterému rozsah patří (on sám, zákazník zakázky). Čte ho strop
 * verdiktu u akcí nad dohodou ({@see ConcernsCustomer}) a kniha dohod, když říká, co platí po konci dohody. Firma, role
 * ani skupina jednoho zákazníka nemají; stejně tak rozsah, který ve firmě není (akci pak odmítne zápis).
 */
final readonly class ScopeCustomer
{
    public function __construct(private RuleTargets $targets) {}

    public function of(?string $scopeType, ?string $scopeId): ?string
    {
        if ($scopeType === null || $scopeId === null) {
            return null;
        }
        $people = $this->targets->of(new EntityRef($scopeType, $scopeId))->scopesOf(Person::ENTITY);

        // Sloučený člověk vede na výsledného: ten je v rozsazích poslední.
        return $people === [] ? null : $people[count($people) - 1];
    }
}
