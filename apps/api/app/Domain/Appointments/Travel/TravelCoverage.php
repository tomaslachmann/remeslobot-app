<?php

namespace App\Domain\Appointments\Travel;

/** Co okna vědí o dojezdu od sousedních termínů dne ({@see WindowTravel}). */
enum TravelCoverage: string
{
    /** Žádné volné okno není: dojezd nebylo k čemu počítat. */
    case NoWindows = 'no_windows';
    /** Žádné okno nemá ten den termín před sebou ani po sobě: dojezd nebylo od čeho počítat. */
    case NoNeighbours = 'no_neighbours';
    /** Každé okno je zkrácené o dojezd od termínu před ním a k termínu po něm. */
    case Counted = 'counted';
    /** Neznáme místo, kam se jede: okna jsou jen podle kalendáře. */
    case NoDestination = 'no_destination';
    /** Aspoň u jednoho okna dojezd zjistit nešel; takové okno zůstalo na té straně jen podle kalendáře. */
    case Incomplete = 'incomplete';
}
