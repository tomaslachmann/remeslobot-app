<?php

namespace App\Domain\People;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Člověk jako zákazník akce, která ho deklaruje ({@see ConcernsCustomer}): zakázka pro něj
 * zakládaná, soubor k němu. Načtený ve firmě akce z `CompanyContext::run()` volajícího, takže
 * ID ze vstupu platí, jen když člověk ve firmě existuje; člověka jiné firmy nenajde (404).
 */
final class PersonCustomer
{
    /** @throws ModelNotFoundException */
    public static function of(string $personId): string
    {
        return AggregateLookup::find(Person::class, $personId)->id;
    }
}
