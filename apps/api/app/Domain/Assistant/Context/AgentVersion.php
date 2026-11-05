<?php

namespace App\Domain\Assistant\Context;

/**
 * Verze agenta tahu (`assistant_turns.agent_version`, návrh §1.2): krátký otisk toho, co jde
 * modelu stejně pro všechny firmy a mění se jen s kódem (instrukce, nástroje, schémata, šablony).
 * Tah s nástroji i tah podle výstupního schématu ji počítají stejně, liší se jen tím, co do ní dají.
 */
final class AgentVersion
{
    /** @param  list<mixed>  $parts  části, které jdou modelu, v pevném pořadí */
    public static function of(array $parts): string
    {
        return substr(hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR)), 0, 16);
    }
}
