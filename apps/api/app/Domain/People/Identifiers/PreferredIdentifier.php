<?php

namespace App\Domain\People\Identifiers;

use Illuminate\Support\Collection;

/**
 * Na který identifikátor člověka odejde zpráva kanálu (SMS #1037, e-mail #244): jediná definice pro moduly odeslání.
 * Z identifikátorů, na které kanál jde, vyhraje ten, ze kterého přišla zpráva, na kterou se odpovídá. Jinak ten, který
 * o sobě naposledy uvedl sám člověk, když psal ze svého ověřeného identifikátoru (`stated_at`, známý zákazník #1996:
 * kontakt se přidá a používá se přednostně, dosavadní zůstanou); jinak nejstarší (podle času založení, při shodě podle
 * ID). Které identifikátory kanál bere, rozhodne modul kanálu.
 */
final class PreferredIdentifier
{
    /**
     * @param  Collection<int, PersonIdentifier>  $candidates  identifikátory člověka, na které kanál jde
     */
    public static function of(Collection $candidates, ?string $preferredId): ?PersonIdentifier
    {
        $preferred = $candidates->firstWhere('id', $preferredId);
        if ($preferred instanceof PersonIdentifier) {
            return $preferred;
        }

        return $candidates->sortBy([
            fn (PersonIdentifier $a, PersonIdentifier $b) => (string) $b->stated_at <=> (string) $a->stated_at,
            fn (PersonIdentifier $a, PersonIdentifier $b) => $a->created_at <=> $b->created_at,
            fn (PersonIdentifier $a, PersonIdentifier $b) => $a->id <=> $b->id,
        ])->first();
    }
}
