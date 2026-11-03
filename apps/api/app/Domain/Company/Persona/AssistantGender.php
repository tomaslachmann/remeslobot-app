<?php

namespace App\Domain\Company\Persona;

/**
 * Rod parťáka (rozhodnutí zakladatele 2. 11. 2026: muž, nebo žena, z nastavení asistenta, #75).
 * Texty pro zákazníka podle něj volí tvar slova; kód textu nerozumí, jen vybere jednu ze dvou
 * hotových vět.
 */
enum AssistantGender: string
{
    case Female = 'female';
    case Male = 'male';

    /** Tvar textu pro tento rod. */
    public function pick(string $female, string $male): string
    {
        return match ($this) {
            self::Female => $female,
            self::Male => $male,
        };
    }
}
