<?php

namespace App\Domain\Proposals\Subjects;

use App\Domain\Proposals\PersonErasure\ProposalsErasureStep;

/**
 * Subjekt návrhu, který umí říct, které jeho subjekty patří člověku (místnost člověka, jeho zakázka, termín jeho
 * zakázky). Podle toho krok výmazu člověka najde jeho návrhy ({@see ProposalsErasureStep}) a podle subjektu se
 * nevětví. Subjekt bez této schopnosti člověku nepatří (rozhovor řemeslníka, export firmy).
 */
interface SubjectsOfPersons extends ProposalSubject
{
    /**
     * ID subjektů ve firmě z kontextu, které patří někomu z `$personIds`.
     *
     * @param  non-empty-list<string>  $personIds
     * @return list<string>
     */
    public function idsOfPersons(array $personIds): array;
}
