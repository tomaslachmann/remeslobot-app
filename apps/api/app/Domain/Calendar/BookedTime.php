<?php

namespace App\Domain\Calendar;

use App\Support\Time\TimeRange;

/** Čas jedné části termínu a jeho aktuální stav; vícedenní práce má více částí. */
final readonly class BookedTime
{
    public function __construct(public TimeRange $during, public AppointmentState $state, public ?string $location = null) {}
}
