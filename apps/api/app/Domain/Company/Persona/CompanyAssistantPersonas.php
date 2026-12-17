<?php

namespace App\Domain\Company\Persona;

use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Support\Tenancy\CompanyContext;

/**
 * Persona do #75: jméno z `companies.assistant_name` (výchozí „Bára“) a rod z `companies.assistant_gender` (výchozí žena);
 * obojí zapíše výběr dvojice jméno a hlas ({@see Pairs\AssistantPair}, #1649).
 * Oslovení řemeslníka je u člena (`memberships.address_form`, #1646; výchozí tykání, vize-v4 §5.1 „tyká Frantovi“):
 * tady se čte nejstaršímu aktivnímu vlastníku; tah řemeslníka ho přepíše oslovením svého člena
 * (`AssistantPersona::addressing()`).
 */
final readonly class CompanyAssistantPersonas implements AssistantPersonas
{
    public function of(string $companyId): AssistantPersona
    {
        return CompanyContext::run($companyId, function () use ($companyId) {
            $row = Company::query()->whereKey($companyId)->first(['assistant_name', 'assistant_gender']);
            $name = $row?->getAttribute('assistant_name');
            $gender = $row?->getAttribute('assistant_gender');
            $owner = Membership::eldestOwnerMembership($companyId);

            return new AssistantPersona(is_string($name) ? $name : 'Bára', AssistantGender::tryFrom(is_string($gender) ? $gender : '') ?? AssistantGender::Female, $owner === null ? TradesmanAddress::Informal : $owner->address_form);
        });
    }
}
