<?php

namespace App\Domain\CustomerPortal\Page;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;
use App\Domain\Appointments\Side;
use App\Domain\Calendar\AppointmentState;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\SpokenTime;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Illuminate\Support\Str;

/**
 * Termín na stránce portálu (#35): stav, kdy je, dokdy padne odpověď a co s ním zákazník nebo kontaktní
 * osoba smí. Kroky nabízí jen ty, které automat za stranu zákazníka dovolí ({@see Lifecycle::allows()});
 * odmítnutí (rozhodnutí orchestrátora 22. 11. 2026) se na stránce zatím neukazuje. Jiné časy jsou dva volné
 * z kalendáře ({@see AlternativeSlots}): k přesunu (rozhodnutí orchestrátora 22. 11. 2026) a po uvolnění
 * k výběru nové žádosti (akceptační kritérium #35).
 *
 * Klíč idempotence je jeden na vykreslení karty: na kartě jde provést jen jeden krok, pak se stránka
 * vykreslí znovu s novým klíčem; dvojí odeslání téhož formuláře se přehraje.
 *
 * @phpstan-type Time array{starts_at: string, ends_at: string, label: string}
 */
final readonly class PortalAppointment
{
    /**
     * @param  list<Time>  $moves  časy, na které jde termín přesunout
     * @param  list<Time>  $picks  časy, ze kterých jde po uvolnění vybrat novou žádost
     */
    public function __construct(
        public string $id,
        public int $version,
        public string $state,
        public string $when,
        public ?string $deadline,
        public bool $canConfirm,
        public bool $canCancel,
        public array $moves,
        public array $picks,
        public string $key,
    ) {}

    public static function of(Appointment $appointment, Timezone $timezone, AlternativeSlots $slots): self
    {
        $state = $appointment->state;
        $movable = Lifecycle::allows(Command::Propose, $state, Side::Customer) && Appointment::pendingRescheduleOf($appointment->id)->doesntExist();
        $released = $state === AppointmentState::Released;
        $times = $movable || $released ? self::times($slots->for($appointment), $timezone) : [];

        return new self(
            $appointment->id,
            $appointment->version,
            $state->value,
            implode(', ', array_map(fn (TimeRange $part) => SpokenTime::between($part, $timezone), $appointment->parts())),
            $appointment->hold_expires_at === null ? null : SpokenTime::on($appointment->hold_expires_at, $timezone),
            Lifecycle::allows(Command::Confirm, $state, Side::Customer),
            Lifecycle::allows(Command::Cancel, $state, Side::Customer),
            $movable ? $times : [],
            $released ? $times : [],
            (string) Str::uuid7(),
        );
    }

    /**
     * @param  list<TimeRange>  $ranges
     * @return list<Time>
     */
    private static function times(array $ranges, Timezone $timezone): array
    {
        return array_map(fn (TimeRange $range) => [...IsoTimeRange::toFieldsIn($range, $timezone), 'label' => SpokenTime::of($range->start, $timezone)], $ranges);
    }
}
