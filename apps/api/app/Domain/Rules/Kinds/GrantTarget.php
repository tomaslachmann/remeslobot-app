<?php

namespace App\Domain\Rules\Kinds;

use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rules\RuleTarget;

/**
 * Pro koho platí dohody, kterými řemeslník Báře něco povoluje nebo odpouští: samostatnost a komunikace (ADR 0051).
 * Jedno místo pro oba druhy, ať o témž člověku nemluví každý jinak (#2537, review S1).
 *
 * Zákazník „mluvím jen já“ povolení nedostane (rozhodl orchestrátor 5. 12. 2026), stejně jako člověk, který ve firmě
 * není: u nich se Bára zeptá a řemeslník se o úkonu dozví jako bez dohody.
 */
final class GrantTarget
{
    /** Cíl zákazníka `$personId` (i sloučeného do jiného), nebo `null`, když ve firmě není nebo je „mluvím jen já“. */
    public static function forCustomer(string $personId): ?RuleTarget
    {
        $person = Person::query()->with('roles')->find(PersonMerge::currentId($personId));

        return $person === null || RoomCustomer::silentPerson($person) ? null : RuleTarget::forCustomer($person);
    }
}
