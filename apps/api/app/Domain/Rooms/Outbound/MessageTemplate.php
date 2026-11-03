<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Company\Persona\AssistantPersona;
use App\Support\Registry\Named;

/**
 * Šablona zprávy (CONTEXT: Šablona zprávy): text zákazníkovi, který napsal kód, ne model
 * (invariant odchozí zprávy, návrh §1.3, ADR 0041). Je to třída s pevným textem; parametry
 * (persona, později oslovení řemeslníka) jsou typované, volný text šablona nebere. Jméno je
 * stálé id šablony v datech odchozí zprávy.
 */
interface MessageTemplate extends Named
{
    public function render(AssistantPersona $persona): string;
}
