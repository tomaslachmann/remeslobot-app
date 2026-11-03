<?php

namespace App\Domain\Appointments\Kinds;

use App\Domain\Actions\Rejection;
use App\Domain\Appointments\AppointmentsServiceProvider;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\CalendarSnapshot;
use App\Support\Registry\Named;
use App\Support\Time\TimeRange;

/**
 * Pravidla druhu termínu (CONTEXT: Druh termínu): modul pro každý `AppointmentKind`
 * (jméno = hodnota výčtu), registrovaný pod {@see AppointmentsServiceProvider::KINDS}.
 * Akce se podle druhu nevětví.
 */
interface KindRule extends Named
{
    public function kind(): AppointmentKind;

    /** Smí ho parťák zákazníkovi nabídnout a podržet sám? (Práci jen řemeslník.) */
    public function assistantMayOffer(): bool;

    /**
     * Ověří části termínu (počet dní).
     *
     * @param  non-empty-list<TimeRange>  $during
     *
     * @throws Rejection `invalid_times`
     */
    public function validate(array $during): void;

    /** Délka v minutách, kterou má čas vybraný z kalendáře; `null` = délku druh neurčuje. */
    public function offeredMinutes(CalendarSnapshot $calendar): ?int;
}
