<?php

namespace App\Domain\Company\Persona;

use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;

/**
 * Persona do #75: jméno z `companies.assistant_name` (výchozí „Bára“), rod vždy žena.
 * Sloupec s rodem zatím není; žena odpovídá výchozímu jménu (moje rozhodnutí, implementace).
 */
final readonly class CompanyAssistantPersonas implements AssistantPersonas
{
    public function of(string $companyId): AssistantPersona
    {
        $name = CompanyContext::run($companyId, fn () => Company::query()->whereKey($companyId)->value('assistant_name'));

        return new AssistantPersona(is_string($name) ? $name : 'Bára', AssistantGender::Female);
    }
}
