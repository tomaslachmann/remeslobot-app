<?php

namespace App\Domain\Appointments\Travel;

/** Volná okna po započtení dojezdů a co se podařilo zjistit o dojezdech od sousedních termínů a z výchozího místa. */
final readonly class TravelledWindows
{
    /** @param  list<TravelledWindow>  $windows */
    public function __construct(public array $windows, public TravelCoverage $coverage, public HomeTravel $home) {}
}
