<?php

namespace App\Domain\Calendar;

use RuntimeException;

/** Při neznámém dojezdu se má parťák zeptat řemeslníka (#143). */
final class TravelTimeUnknown extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Dojezd není známý, termín nelze nabídnout jako jistý.');
    }
}
