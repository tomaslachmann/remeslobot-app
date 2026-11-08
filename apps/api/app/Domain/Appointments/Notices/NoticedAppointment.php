<?php

namespace App\Domain\Appointments\Notices;

use App\Support\Time\SpokenTime;

/**
 * Termín, o kterém řemeslníkovi přijde oznámení (#708): jméno zákazníka ze záznamů (`null`, když
 * ho zákazník nemá) a začátek termínu česky do věty, v pásmu firmy ({@see SpokenTime::on()}).
 */
final readonly class NoticedAppointment
{
    public function __construct(
        public ?string $customer,
        public string $start,
    ) {}
}
