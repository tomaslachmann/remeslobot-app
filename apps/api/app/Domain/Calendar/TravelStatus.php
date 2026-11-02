<?php

namespace App\Domain\Calendar;

/** Výsledek ověření dojezdu; neznámý stav nesmí působit jako jistý termín. */
enum TravelStatus
{
    case Reachable;
    case Unreachable;
    case Unknown;
}
