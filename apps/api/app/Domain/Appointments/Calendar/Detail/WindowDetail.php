<?php

namespace App\Domain\Appointments\Calendar\Detail;

use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Appointments\Calendar\WorkerSchedule;
use App\Domain\Appointments\Side;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\Availability;
use App\Domain\Calendar\CalendarNotConfigured;
use App\Domain\Calendar\CompanyCalendar;
use App\Support\Time\HolidaysNotCovered;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;

/**
 * Detail volného okna z bloku volna (#605, návrh 7f), jak ho vidí člen sám ve svém kalendáři. Jen čtení, nic nedrží.
 *
 * Okno z bloku mohlo mezitím zestárnout, proto se ověří znovu stejnými definicemi jako blok
 * ({@see CompanyCalendar::known()} a {@see Availability}): `available` říká, jestli je zbytek okna od teď celý pořád
 * volný. `offered_to_customers` říká, jestli by parťák ve zbytku okna zákazníkovi nabídl zaměření
 * ({@see AlternativeSlots::windows()}: lhůta na potvrzení a délka zaměření); dojezd ke konkrétnímu zákazníkovi
 * nezná a neříká, že ho už někdo nabídl. Neznámé (nenapojený zdroj, chybějící svátky) je `null`, ne „volno“.
 * `proposals` jsou čekající termíny člena, které do okna zasahují (navržené v něm mezitím).
 *
 * @phpstan-type Detail array{starts_at: string, ends_at: string, available: bool|null, offered_to_customers: bool|null, proposals: list<array{appointment_id: string, state: string, job: string, customer: string|null, start: string, end: string}>}
 */
final readonly class WindowDetail
{
    public function __construct(
        private CompanyCalendar $calendar,
        private Availability $availability,
        private AlternativeSlots $offers,
        private WorkerSchedule $schedule,
    ) {}

    /** @return Detail */
    public function of(string $workerUserId, TimeRange $window): array
    {
        $now = TurnClock::now();
        $zone = TurnClock::timezone();
        $waiting = array_column(Side::awaitingStates(), 'value');
        $proposals = [];
        foreach ($this->schedule->between($workerUserId, $window, $zone) as $part) {
            if (in_array($part['state'], $waiting, true)) {
                $proposals[] = ['appointment_id' => $part['appointment_id'], 'state' => $part['state'], 'job' => $part['job'], 'customer' => $part['customer'], 'start' => $part['start'], 'end' => $part['end']];
            }
        }
        try {
            [$available, $offered] = $window->end <= $now ? [false, false] : $this->check($workerUserId, new TimeRange(max($now, $window->start), $window->end), $now);
        } catch (HolidaysNotCovered) {
            [$available, $offered] = [null, null];
        }

        return [
            ...IsoTimeRange::toFieldsIn($window, $zone),
            'available' => $available,
            'offered_to_customers' => $offered,
            'proposals' => $proposals,
        ];
    }

    /** @return array{bool|null, bool|null} volný, nabízený zákazníkům */
    private function check(string $workerUserId, TimeRange $remaining, CarbonImmutable $now): array
    {
        $known = $this->calendar->known($workerUserId, $remaining);
        if ($known instanceof CalendarNotConfigured || $known->unknown !== []) {
            return [null, null];
        }
        $free = array_filter($this->availability->slots($known->snapshot, $remaining), fn (TimeRange $slot) => $slot->contains($remaining));
        if ($free === []) {
            return [false, false];
        }
        $offers = $this->offers->windows($workerUserId, AppointmentKind::Survey, $remaining, $now);
        if ($offers === null || $offers->minutes === null) {
            return [true, null];
        }
        foreach ($offers->windows as $offer) {
            $inside = $offer->intersection($remaining);
            if ($inside !== null && $inside->start->addMinutes($offers->minutes) <= $inside->end) {
                return [true, true];
            }
        }

        return [true, false];
    }
}
