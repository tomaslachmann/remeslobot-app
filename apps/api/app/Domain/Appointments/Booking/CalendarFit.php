<?php

namespace App\Domain\Appointments\Booking;

use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Calendar\AgreedAppointments;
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
 * Kontrola je před zápisem; souběh s domluveným termínem drží až databáze. Prázdná tabulka
 * obsazení nebo nepřítomností je volno (#603). Jen bez napojeného zdroje čas z kalendáře nabídnout
 * nejde (`calendar_sources_missing`; moje rozhodnutí (manažer): odmítnutí, ne prázdné zdroje).
 */
final readonly class CalendarFit
{
    public function __construct(
        private CompanyCalendar $calendar,
        private Availability $availability,
        private StoredAppointments $appointments,
    ) {}

    /**
     * @param  list<string>  $except  přesouvaný termín a jeho původní, jejichž čas přesun neblokuje
     *
     * @throws Rejection `before_hold_deadline`, `calendar_sources_missing`, `calendar_not_configured`, `invalid_length`, `time_not_free`
     */
    public function check(string $workerUserId, KindRule $kind, AppointmentTimes $times, CarbonImmutable $deadline, array $except = []): void
    {
        foreach ($times->ranges() as $range) {
            if ($range->start < $deadline) {
                throw new Rejection('before_hold_deadline', 'Takový čas se nenabízí: začíná dřív, než ho řemeslník stihne potvrdit. Dřívější čas domluví řemeslník.', [
                    'hold_expires_at' => $deadline->toIso8601String(),
                ]);
            }
        }
        if (! $this->calendar->connected()) {
            throw new Rejection('calendar_sources_missing', 'Kalendář ještě nezná obsazené časy a nepřítomnosti, čas z něj nabídnout nejde. Termín domluví řemeslník.');
        }
        $snapshot = $this->calendar->snapshot($workerUserId, $times->span(), new AgreedAppointments($this->appointments, $except));
        if ($snapshot instanceof CalendarNotConfigured) {
            throw new Rejection('calendar_not_configured', 'Firma ještě nemá nastavenou pracovní dobu.');
        }
        $minutes = $kind->offeredMinutes($snapshot);

        foreach ($times->ranges() as $range) {
            if ($minutes !== null && (int) $range->start->diffInMinutes($range->end) !== $minutes) {
                throw new Rejection('invalid_length', "Čas z kalendáře trvá {$minutes} minut.", ['minutes' => $minutes]);
            }
            $windows = $this->availability->slots($snapshot, $range);
            if (array_filter($windows, fn (TimeRange $window) => $window->contains($range)) === []) {
                throw new Rejection('time_not_free', 'Ten čas v kalendáři volný není.');
            }
        }
    }
}
