<?php

namespace App\Domain\People;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Merge\UnmergedPerson;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Člověk jako zákazník akce, která ho deklaruje ({@see ConcernsCustomer}): zakázka pro něj
 * zakládaná, soubor k němu. Načtený ve firmě akce z `CompanyContext::run()` volajícího, takže
 * ID ze vstupu platí, jen když člověk ve firmě existuje; člověka jiné firmy nenajde (404).
 *
 * Sloučený člověk je zákazníkem výsledný ({@see PersonMerge::currentId()}): strop a povolení
 * oblasti rozhodnou za něj a akci pak odmítne stráž zápisu kódem `person_merged`
 * ({@see UnmergedPerson}), ne odmítnutí rozsahu jiného zákazníka. Bez zámku, rozhoduje se před
 * transakcí akce.
 * TODO(#1113): zakázky (`CreateJob`, `OpenEnquiry`) a soubory (`PersonSubject`) stráž zapojí v D3.
 */
final class PersonCustomer
{
    /** @throws ModelNotFoundException */
    public static function of(string $personId): string
    {
        return PersonMerge::currentId(AggregateLookup::find(Person::class, $personId)->id);
    }
}
