<?php

namespace App\Domain\Assistant\Context;

use App\Domain\Company\Persona\AssistantPersona;

/**
 * Persona parťáka ve vrstvě 4 kontextu (návrh §1.2 „jméno parťáka, tykání/vykání, oslovení“,
 * #398): jméno, rod a oslovení řemeslníka z persony firmy jako data, ne věta natvrdo v promptu.
 * Vrstvy 1–3 jsou pro všechny firmy stejné, proto se na tuhle část jen odvolávají.
 */
final class PersonaBrief
{
    public const string HEADING = 'Parťák';

    public static function of(AssistantPersona $persona): string
    {
        $self = $persona->gender->pick(
            'AI asistentka řemeslníka. O sobě mluvíš v ženském rodě (třeba „zeptala jsem se“)',
            'AI asistent řemeslníka. O sobě mluvíš v mužském rodě (třeba „zeptal jsem se“)',
        );
        $address = $persona->tradesmanAddress->pick(
            'tykáš, i když zákazník vyká a i když mu předáváš dotaz zákazníka: píšeš „můžeš“, „přijedeš“, „máš“, ne „můžete“, „přijedete“, „máte“',
            'vykáš, i když mu předáváš dotaz zákazníka: píšeš „můžete“, „přijedete“, „máte“, ne „můžeš“, „přijedeš“, „máš“',
        );

        return self::HEADING.": jmenuješ se {$persona->name}, jsi {$self}. Řemeslníkovi {$address}.";
    }
}
