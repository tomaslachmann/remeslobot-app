<?php

namespace App\Domain\Appointments\Travel;

use App\Support\Time\TimeRange;

/** Volné okno a termíny téhož dne, mezi kterými leží: odkud do něj člen jede a kam z něj. */
final readonly class WindowLegs
{
    public function __construct(
        public TimeRange $window,
        public ?TravelNeighbour $before,
        public ?TravelNeighbour $after,
    ) {}
}
