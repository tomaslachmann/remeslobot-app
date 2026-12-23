<?php

namespace App\Domain\Assistant\Tools\FreeSlots;

use App\Domain\Appointments\Travel\HomeTravel;
use App\Domain\Appointments\Travel\WindowTravel;

/**
 * Co okna volna vědí o cestě z výchozího místa řemeslníka a zpět ({@see WindowTravel}, #143), jako fakt ve výsledku
 * `list_free_slots` (pole `home_travel`). Věta je pro Báru, ne pro zákazníka, a neříká víc, než kód spočítal:
 * kde výchozí místo je, z ní poznat nejde (CONTEXT: Výchozí místo, zákazník ho nikdy nevidí).
 */
final class HomeTravelFact
{
    private const string HOME = 'výchozího místa řemeslníka (domov nebo dílna, odkud vyjíždí)';

    private const string CALENDAR_ONLY = 'Kde ten den před oknem nebo po něm nemá jiný termín, je okno na té straně jen podle kalendáře.';

    /** Bez toho by prázdný výsledek kvůli dlouhé cestě vypadal jako plný kalendář. */
    private const string DROPPED = 'Volno, do kterého se po započtení cesty čas nevejde, mezi okny není.';

    /** Minuty z výchozího místa o něm něco prozradí; zákazník ho nikdy nevidí (CONTEXT: Výchozí místo). */
    private const string PRIVATE = 'Odkud řemeslník vyjíždí a jak daleko to odtud má, zákazník neví; je to jen pro tebe.';

    public static function of(HomeTravel $home): string
    {
        return match ($home) {
            HomeTravel::NoSides => 'Cestu z '.self::HOME.' a zpět nebylo u žádného okna k čemu počítat.',
            HomeTravel::NoHomeBase => 'Výchozí místo řemeslníka (domov nebo dílna, odkud vyjíždí) není známo, takže okna nepočítají s cestou z něj k zákazníkovi ani zpět. '.self::CALENDAR_ONLY,
            HomeTravel::NoPosition => 'Výchozí místo řemeslníka (domov nebo dílna, odkud vyjíždí) je známé jen jako adresa bez polohy na mapě, takže okna nepočítají s cestou z něj k zákazníkovi ani zpět. '.self::CALENDAR_ONLY,
            HomeTravel::NoDestination => 'S cestou z '.self::HOME.' a zpět okna nepočítají, protože není známo, kam by k zákazníkovi jel. '.self::CALENDAR_ONLY,
            HomeTravel::Counted => 'Okna už počítají s cestou z '.self::HOME.' a zpět tam, kde ten den před oknem nebo po něm nemá jiný termín. drive_from_home_minutes je u okna počet minut jízdy bez provozu z výchozího místa k zákazníkovi, drive_to_home_minutes od zákazníka zpět; vyjíždí nejdřív na začátku svého prvního volna toho dne a zpět je nejpozději na konci posledního. Rezervu k tomu nikdo nepřidal. '.self::DROPPED.' '.self::PRIVATE,
            HomeTravel::Incomplete => 'S cestou z '.self::HOME.' a zpět okna počítají jen tam, kde šla zjistit: kde je u okna drive_from_home_minutes nebo drive_to_home_minutes null, cestu neznáš a okno je na té straně jen podle kalendáře. Čísla jsou minuty jízdy bez provozu, rezervu k nim nikdo nepřidal. '.self::DROPPED.' '.self::PRIVATE,
        };
    }
}
