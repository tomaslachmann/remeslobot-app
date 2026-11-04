<?php

namespace App\Domain\Company\Persona;

/**
 * Persona parťáka firmy (CONTEXT: Parťák): jméno a rod, jak se představí zákazníkovi, a jak
 * oslovuje řemeslníka. Šablony zpráv a oznámení AI a vrstva 4 kontextu tahu ji dostanou jako
 * parametr.
 */
final readonly class AssistantPersona
{
    public function __construct(
        public string $name,
        public AssistantGender $gender,
        public TradesmanAddress $tradesmanAddress,
    ) {}
}
