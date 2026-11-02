<?php

namespace App\Domain\Calendar;

/** Čas jedné části termínu a jeho aktuální stav; vícedenní práce má více částí. */
final readonly class Appointment
{
    public function __construct(public TimeRange $during, public AppointmentState $state) {}
}
