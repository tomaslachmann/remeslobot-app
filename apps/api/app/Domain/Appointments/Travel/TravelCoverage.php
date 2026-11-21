<?php

namespace App\Domain\Appointments\Travel;

/** Co okna vědí o cestě od sousedních termínů dne ({@see WindowTravel}). */
enum TravelCoverage: string
{
    /** Každé okno je zkrácené o cestu od termínu před ním a k termínu po něm (i když žádný nemá). */
    case Counted = 'counted';
    /** Neznáme místo, kam se jede: okna jsou jen podle kalendáře. */
    case NoDestination = 'no_destination';
    /** Aspoň u jednoho okna cestu zjistit nešlo; takové okno zůstalo na té straně jen podle kalendáře. */
    case Incomplete = 'incomplete';
}
