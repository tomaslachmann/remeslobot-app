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
 * Sloučený člověk je zákazníkem výsledný ({@see PersonMerge::currentId()}): povolení oblasti
 * rozhodne za něj. Strop s rozsahem výsledného akci pustí a odmítne ji stráž zápisu kódem
 * `person_merged` ({@see UnmergedPerson}). Strop uložený s rozsahem sloučeného (brána rozhodla
 * před sloučením) vede stejně na výsledného (`RiskPolicy::ceilingRefusal`, #1113), takže obě strany
 * jsou souměrné. Bez zámku, rozhoduje se před transakcí akce.
 */
final class PersonCustomer
{
    /** @throws ModelNotFoundException */
    public static function of(string $personId): string
    {
        return PersonMerge::currentId(AggregateLookup::find(Person::class, $personId)->id);
    }
}
