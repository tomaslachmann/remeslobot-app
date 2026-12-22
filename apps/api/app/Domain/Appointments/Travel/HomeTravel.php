<?php

namespace App\Domain\Appointments\Travel;

/**
 * Co okna vědí o cestě z výchozího místa člena a zpět ({@see WindowTravel}). Z výchozího místa
 * jede člen k oknu, před kterým ten den nemá termín, a vrací se z okna, po kterém ho nemá.
 */
enum HomeTravel: string
{
    /** Žádné okno takovou stranu nemá (nebo žádné okno není): cestu nebylo k čemu počítat. */
    case NoSides = 'no_sides';
    /** Člen výchozí místo ještě neřekl. */
    case NoHomeBase = 'no_home_base';
    /** Výchozí místo je jen adresa bez polohy. */
    case NoPosition = 'no_position';
    /** Neznáme místo, kam se jede. */
    case NoDestination = 'no_destination';
    /** Každé takové okno je o cestu z výchozího místa nebo zpět zkrácené. */
    case Counted = 'counted';
    /** Aspoň u jednoho okna cestu zjistit nešlo; takové okno zůstalo na té straně jen podle kalendáře. */
    case Incomplete = 'incomplete';
}
