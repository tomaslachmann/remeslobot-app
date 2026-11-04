<?php

namespace App\Domain\Assistant\Modes;

use App\Domain\Ai\ModelFailed;
use LogicException;

/**
 * Nastavení režimu (přemýšlení, úsilí), které model z konfigurace neumí: chyba nasazení, ne tahu.
 * Aplikace s ní nenastartuje (#345, návrh §1.7).
 */
final class UnsupportedModeSettings extends LogicException
{
    public function __construct(string $mode, ModelFailed $reason)
    {
        parent::__construct("Režim {$mode}: {$reason->getMessage()} Změňte AI_MODEL nebo AI_EFFORT, s tímhle modelem by každý tah selhal.", previous: $reason);
    }
}
