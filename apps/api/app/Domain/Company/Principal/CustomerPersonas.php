<?php

namespace App\Domain\Company\Principal;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\AssistantPersonas;

/**
 * Persona pro texty zákazníkovi: persona firmy, která mluví za zastupovaného člena ({@see Principal::of()},
 * #1061). Jediné složení pro text odchozí zprávy, oznámení AI při převzetí, scénář i podklad kontroly
 * odpovědi, takže se nerozejdou. Čte ve firmě sama.
 *
 * TODO(#596): s přiřazením člena přibude parametr místnosti.
 */
final readonly class CustomerPersonas
{
    public function __construct(private AssistantPersonas $personas) {}

    public function of(string $companyId): AssistantPersona
    {
        return $this->personas->of($companyId)->speakingFor(Principal::of($companyId));
    }
}
