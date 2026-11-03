<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Company\Persona\AssistantPersona;

/**
 * Oznámení AI (ADR 0033, návrh §6.1): první zpráva parťáka v kanálu místnosti říká, že píše AI
 * asistent nebo asistentka řemeslníka, jménem z persony. Kdy ho zpráva nese, rozhoduje
 * převzetí odchozí zprávy k odeslání ({@see Actions\ClaimMessage}) pro všechny zprávy parťáka.
 */
final class AiDisclosure
{
    public static function text(AssistantPersona $persona): string
    {
        return $persona->gender->pick(
            "Dobrý den, jsem {$persona->name}, AI asistentka řemeslníka.",
            "Dobrý den, jsem {$persona->name}, AI asistent řemeslníka.",
        );
    }
}
