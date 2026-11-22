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
 * před sloučením) vrátí `outside_ceiling_scope`. Bez zámku, rozhoduje se před transakcí akce.
 * TODO(#1113): v D4 vést i rozsah stropu přes `currentId` na stejném místě jako zákazníka akce
 * (porovnání v `RiskPolicy::ceilingRefusal`, ne v jádru `VerdictCeiling`), aby byly obě strany souměrné.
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
