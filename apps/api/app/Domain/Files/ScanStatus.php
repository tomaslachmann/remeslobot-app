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
}
