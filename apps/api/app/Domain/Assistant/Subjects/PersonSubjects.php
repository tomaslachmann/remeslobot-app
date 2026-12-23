<?php

namespace App\Domain\Assistant\Subjects;

use App\Domain\Assistant\PersonErasure\TurnLogErasureStep;

/**
 * Subjekt tahu ({@see TurnSubject}), jehož věci patří člověku: místnost zákazníka, jeho zakázka. Výmaz člověka
 * ({@see TurnLogErasureStep}, #298) podle toho najde tahy, které maže; subjekt bez této schopnosti (rozhovor řemeslníka,
 * firma) člověku nepatří a jeho tahy zůstávají.
 */
interface PersonSubjects
{
    /**
     * ID subjektů tohoto druhu, které patří lidem `$personIds`. Volá se v kontextu firmy.
     *
     * @param  non-empty-list<string>  $personIds  ID člověka a všech, kteří se do něj sloučili
     * @return list<string>
     */
    public function subjectIdsOf(array $personIds): array;
}
