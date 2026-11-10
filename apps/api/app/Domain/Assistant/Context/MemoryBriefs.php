<?php

namespace App\Domain\Assistant\Context;

use App\Domain\Company\Company;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Memories\Recall\Recollection;

/**
 * Bloky paměti pro tah firmy (#903): persona a pásmo firmy pro {@see MemoryBrief} na jediném místě
 * a jen když je co ukázat. Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class MemoryBriefs
{
    public function __construct(private AssistantPersonas $personas) {}

    /** Blok pro prefix nebo výsledek nástroje; `null`, když si Bára nic nevybavila (prázdná paměť nemá vypadat jako místo k zápisu, #591). */
    public function of(string $companyId, Recollection $recollection): ?string
    {
        return $recollection->items === [] ? null : MemoryBrief::of($recollection, $this->personas->of($companyId), Company::current()->timezone);
    }

    /**
     * Data pro popis místnosti; prázdné, když Bára o zákazníkovi nic neví.
     *
     * @return array{}|array{note: string, items: list<array<string, string>>}
     */
    public function ofCustomer(string $companyId, Recollection $recollection): array
    {
        return $recollection->items === [] ? [] : MemoryBrief::ofCustomer($recollection, $this->personas->of($companyId), Company::current()->timezone);
    }
}
