<?php

namespace App\Domain\Appointments\Booking;

use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;

/**
 * Volná okna člena za jedno období, jak je parťák smí ukázat zákazníkovi ({@see AlternativeSlots::windows()}).
 * Okno není nabízený termín ani rezervace: konkrétní čas v něm ověří až podržení ({@see OfferedTimes}).
 */
final readonly class OfferableWindows
{
    /**
     * @param  list<TimeRange>  $windows  okna od `$earliest`, do kterých se vejde čas druhu termínu
     * @param  CarbonImmutable  $earliest  odkud čas nabídnout jde ({@see HoldDeadline::earliestStart()})
     * @param  int|null  $minutes  délka času z kalendáře; `null` = délku druh neurčuje
     */
    public function __construct(
        public array $windows,
        public CarbonImmutable $earliest,
        public ?int $minutes,
    ) {}
}
