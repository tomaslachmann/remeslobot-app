<?php

namespace App\Domain\Rules\Scopes;

use App\Domain\Rules\PersonErasure\RulesErasureStep;

/**
 * Rozsah, jehož dohody se smažou s výmazem člověka (#296), protože věta ho může jmenovat. Které to jsou, říká modul
 * rozsahu; krok výmazu ({@see RulesErasureStep}) se podle druhu rozsahu nevětví.
 */
interface ErasedWithPerson
{
    /**
     * `scope_id` dohod, které patří k vymazávaným lidem. Volá se ve firmě z kontextu, pod zámkem těch lidí.
     *
     * @param  list<string>  $personIds  člověk a všichni, kteří se do něj sloučili
     * @return list<string>
     */
    public function erasedScopeIds(array $personIds): array;
}
