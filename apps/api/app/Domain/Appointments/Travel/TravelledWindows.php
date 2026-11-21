<?php

namespace App\Domain\Appointments\Travel;

use App\Domain\Appointments\Booking\OfferableWindows;

/** Volná okna po započtení cesty a co se o cestě podařilo zjistit. */
final readonly class TravelledWindows
{
    public function __construct(public OfferableWindows $free, public TravelCoverage $coverage) {}
}
