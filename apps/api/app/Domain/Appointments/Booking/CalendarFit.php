<?php

namespace App\Domain\Appointments\Booking;

use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Calendar\StoredAppointments;
use App\Domain\Appointments\Kinds\KindRule;
use App\Domain\Calendar\Availability;
use App\Domain\Calendar\CalendarNotConfigured;
use App\Domain\Calendar\CompanyCalendar;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;

/**
 * Čas, který vybírá parťák nebo zákazník přes odkaz, jen z kalendáře:
 * - začíná až po lhůtě na potvrzení (rozhodnutí zakladatele 2; dřívější čas jen předáním);
 * - má délku, kterou určuje druh (zaměření z nastavení firmy);
 * - leží ve volném okně člena. Okna se počítají jen proti domluveným termínům: čekající
 *   podržení se navzájem neblokují (rozhodnutí 3), srážku řeší otázka řemeslníkovi.
 *
 * Kontrola je před zápisem; souběh s domluveným termínem drží až databáze.
 */
final readonly class CalendarFit
{
    public function __construct(
        private CompanyCalendar $calendar,
        private Availability $availability,
        private StoredAppointments $appointments,
    ) {}

    /**
     * @param  string|null  $except  přesouvaný termín, jehož čas přesun neblokuje
     *
     * @throws Rejection `before_hold_deadline`, `calendar_not_configured`, `invalid_length`, `time_not_free`
     */
    public function check(string $workerUserId, KindRule $kind, AppointmentTimes $times, CarbonImmutable $deadline, ?string $except): void
    {
        foreach ($times->ranges() as $range) {
            if ($range->start < $deadline) {
                throw new Rejection('before_hold_deadline', 'Takový čas se nenabízí: začíná dřív, než ho řemeslník stihne potvrdit. Dřívější čas domluví řemeslník.', [
                    'hold_expires_at' => $deadline->toIso8601String(),
                ]);
            }
        }
        $snapshot = $this->calendar->snapshot($workerUserId, $times->span());
        if ($snapshot instanceof CalendarNotConfigured) {
            throw new Rejection('calendar_not_configured', 'Firma ještě nemá nastavenou pracovní dobu.');
        }
        $minutes = $kind->offeredMinutes($snapshot);
        $agreed = $snapshot->withAppointments($this->appointments->agreedFor($workerUserId, $snapshot->coverage, $except));

        foreach ($times->ranges() as $range) {
            if ($minutes !== null && (int) $range->start->diffInMinutes($range->end) !== $minutes) {
                throw new Rejection('invalid_length', "Čas z kalendáře trvá {$minutes} minut.", ['minutes' => $minutes]);
            }
            $windows = $this->availability->slots($agreed, $range);
            if (array_filter($windows, fn (TimeRange $window) => $window->contains($range)) === []) {
                throw new Rejection('time_not_free', 'Ten čas v kalendáři volný není.');
            }
        }
    }
}
