<?php

namespace App\Domain\Files;

/**
 * Stav antivirové kontroly obsahu (#160). Číst jde jen `Clean`; `Infected` (nalezený virus)
 * i `Unverifiable` (kontrola obsah nedokázala prohlédnout celý) jsou konečné a skryté.
 */
enum ScanStatus: string
{
    case Pending = 'pending';
    case Clean = 'clean';
    case Infected = 'infected';
    case Unverifiable = 'unverifiable';

    /** Konečný stav, který obsah natrvalo skryje. */
    public function hidesContent(): bool
    {
        return $this === self::Infected || $this === self::Unverifiable;
    }

    /** Obsah se smaže z disku (rozhodnutí zakladatele v #160: zavirovaný soubor mazat). */
    public function deletesContent(): bool
    {
        return $this === self::Infected;
    }
}
