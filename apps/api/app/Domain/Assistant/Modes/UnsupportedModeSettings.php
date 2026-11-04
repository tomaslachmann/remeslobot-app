<?php

namespace App\Domain\Assistant\Modes;

use App\Domain\Ai\ModelFailed;
use LogicException;

/**
 * Nastavení režimů (přemýšlení, úsilí), které model z konfigurace neumí: chyba nasazení, ne tahu.
 * Aplikace s ní nenastartuje (#345, návrh §1.7).
 */
final class UnsupportedModeSettings extends LogicException
{
    /** Model neumí nastavení jednoho režimu: opraví ho jiný model nebo výchozí úsilí. */
    public static function ofMode(string $mode, ModelFailed $reason): self
    {
        return new self("Režim {$mode}: {$reason->getMessage()} Změňte AI_MODEL nebo AI_EFFORT, s tímhle modelem by každý tah selhal.", previous: $reason);
    }

    /**
     * Konfigurace modelu nejde použít pro žádný režim (neznámý ovladač, neplatné úsilí). Co opravit,
     * říká důvod; s režimem chyba nesouvisí (review #373 L1).
     */
    public static function ofConfiguration(ModelFailed $reason): self
    {
        return new self("Chybná konfigurace modelu: {$reason->getMessage()} S ní by selhal každý tah.", previous: $reason);
    }
}
