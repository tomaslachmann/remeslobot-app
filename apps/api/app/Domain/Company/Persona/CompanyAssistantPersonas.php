<?php

namespace App\Domain\Company\Persona;

use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;

/**
 * Persona do #75: jméno z `companies.assistant_name` (výchozí „Bára“) a rod z `companies.assistant_gender` (výchozí žena);
 * obojí zapíše výběr dvojice jméno a hlas ({@see Pairs\AssistantPair}, #1649).
 * Řemeslníkovi tyká (vize-v4 §5.1 „tyká Frantovi“, #398).
 *
 * TODO(#303): oslovení z volby „Tykej.“ / „Vykej.“ v seznámení (mock
 * `docs/design/bara/Remeslobot - Bára.dc.html:2050, 2066`) místo pevného tykání.
 */
final readonly class CompanyAssistantPersonas implements AssistantPersonas
{
    public function of(string $companyId): AssistantPersona
    {
        $row = CompanyContext::run($companyId, fn () => Company::query()->whereKey($companyId)->first(['assistant_name', 'assistant_gender']));
        $name = $row?->getAttribute('assistant_name');
        $gender = $row?->getAttribute('assistant_gender');

        return new AssistantPersona(is_string($name) ? $name : 'Bára', AssistantGender::tryFrom(is_string($gender) ? $gender : '') ?? AssistantGender::Female, TradesmanAddress::Informal);
    }
}
