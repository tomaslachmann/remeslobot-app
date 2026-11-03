<?php

namespace App\Domain\Company\Persona;

/**
 * Persona parťáka firmy (CONTEXT: Parťák): jméno a rod, jak se představí zákazníkovi. Šablony
 * zpráv a oznámení AI ji dostanou jako parametr.
 */
final readonly class AssistantPersona
{
    public function __construct(
        public string $name,
        public AssistantGender $gender,
    ) {}
}
