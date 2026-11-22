<?php

namespace App\Domain\People\Merge;

use App\Domain\People\Actions\MergePersons;
use App\Domain\People\Person;

/**
 * Krok sloučení ({@see MergeStep}), který k výsledku sloučení přidá, co má řemeslník o sloučeném vědět (#1113):
 * třeba nezodpovězené zprávy, které přesun z tahu vyřadil. {@see MergePersons} se ho zeptá před kroky, pod zámky
 * obou lidí; zápisy, které by výsledek změnily, na ty zámky čekají. Klíče výsledku jsou krokům vlastní.
 */
interface SummarizesMerge
{
    /** @return array<string, mixed> data pro výsledek sloučení */
    public function summary(Person $from, Person $into): array;
}
