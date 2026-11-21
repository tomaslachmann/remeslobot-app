<?php

namespace App\Domain\Assistant\Subjects;

use App\Domain\Assistant\AssistantTurn;

/**
 * Subjekt tahu, jehož otázky a oznámení řemeslníkovi nejdou k subjektu samotnému, ale do cizího
 * agregátu: porada nad firmou mluví do rozhovoru řemeslníka (CONTEXT: Rozhovor), firma sama
 * rozhovor nemá. Ostatní subjekty tohle rozhraní nemají a návrh jde k nim.
 */
interface AddressedProposals
{
    /**
     * ID subjektu návrhu ({@see TurnSubject::proposalSubject()}), do kterého jde návrh z tahu `$turn`.
     * Čte ve firmě z `CompanyContext::run()` volajícího.
     */
    public function proposalSubjectId(AssistantTurn $turn): string;
}
