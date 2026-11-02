<?php

namespace App\Domain\Calendar;

use App\Support\Time\TimeRange;

/** Čas části termínu a stav termínu; vícedenní práce má více částí. */
final readonly class BookedTime
{
    public function __construct(public TimeRange $during, public AppointmentState $state) {}
}
