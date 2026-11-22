<?php

namespace App\Domain\Appointments\Notices;

use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;

/**
 * Termín, o kterém řemeslníkovi přijde oznámení (#708): jméno zákazníka ze záznamů (`null`, když
 * ho zákazník nemá) a začátek termínu česky do věty, v pásmu firmy ({@see SpokenTime::on()}),
 * u termínu přes víc dní s dovětkem „a další dny“. `startsAt` je týž začátek jako čas. `reschedule` říká, že termín
 * je žádost o přesun domluveného termínu (`replaces_appointment_id`): po ní platí původní termín (review #1344 L3).
 */
final readonly class NoticedAppointment
{
    public function __construct(
        public ?string $customer,
        public string $start,
        public CarbonImmutable $startsAt,
        public bool $reschedule,
    ) {}
}
