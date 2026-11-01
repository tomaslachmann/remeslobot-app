<?php

namespace App\Support\Time;

use DateTimeZone;
use InvalidArgumentException;

/**
 * Časové pásmo firmy: jen IANA název (i zpětně kompatibilní, např. `Europe/Kiev`).
 * Pevné offsety (`+01:00`) a zkratky (`CEST`, ale i `CET` nebo `EST`, které PHP bere
 * jako pevný posun, přestože jsou v seznamu pásem) by neznaly letní čas.
 */
final class Timezone
{
    /** @var array<string, true>|null */
    private static ?array $known = null;

    public static function iana(string $timezone): DateTimeZone
    {
        self::$known ??= array_fill_keys(DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true);

        $zone = isset(self::$known[$timezone]) ? new DateTimeZone($timezone) : null;

        // Skutečné pásmo (typ 3) má polohu; zkratka s pevným posunem (typ 2) ne.
        if ($zone === null || $zone->getLocation() === false) {
            throw new InvalidArgumentException("Neznámé časové pásmo {$timezone}, čekám IANA název.");
        }

        return $zone;
    }
}
