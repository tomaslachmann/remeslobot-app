<?php

namespace App\Domain\Files;

/** Stav antivirové kontroly; vlastní kontrolu a oznámení doplní #160. */
enum ScanStatus: string
{
    case Pending = 'pending';
    case Clean = 'clean';
    case Infected = 'infected';
}
