<?php

namespace App\Domain\Appointments\Travel;

/** Volná okna po započtení dojezdů a co se o dojezdech podařilo zjistit. */
final readonly class TravelledWindows
{
    /** @param  list<TravelledWindow>  $windows */
    public function __construct(public array $windows, public TravelCoverage $coverage) {}
}
