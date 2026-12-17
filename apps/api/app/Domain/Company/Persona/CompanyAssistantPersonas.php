<?php

namespace App\Domain\Company\Persona;

use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Support\Tenancy\CompanyContext;

/**
 * Persona do #75: jméno z `companies.assistant_name` (výchozí „Bára“), rod vždy žena.
 * Sloupec s rodem zatím není; žena odpovídá výchozímu jménu (moje rozhodnutí, implementace).
 * Oslovení řemeslníka je u člena (`memberships.address_form`, #1646; výchozí tykání, vize-v4 §5.1 „tyká Frantovi“):
 * tady se čte nejstaršímu aktivnímu vlastníku; tah řemeslníka ho přepíše oslovením svého člena
 * (`AssistantPersona::addressing()`).
 */
final readonly class CompanyAssistantPersonas implements AssistantPersonas
{
    public function of(string $companyId): AssistantPersona
    {
        return CompanyContext::run($companyId, function () use ($companyId) {
            $name = Company::query()->whereKey($companyId)->value('assistant_name');
            $owner = Membership::eldestOwner($companyId);
            $member = $owner === null ? null : Membership::activeFor($owner);

            return new AssistantPersona(is_string($name) ? $name : 'Bára', AssistantGender::Female, $member === null ? TradesmanAddress::Informal : $member->address_form);
        });
    }
}
