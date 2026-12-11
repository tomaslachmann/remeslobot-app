<?php

namespace App\Domain\Appointments\Booking;

use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Kinds\AppointmentKinds;
use App\Domain\Appointments\Parties\Party;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Company\Company;
use Carbon\CarbonImmutable;

/**
 * Nový čas termínu, jak ho aktér nabízí (podržení, návrh jiného času, přesun): části podle druhu,
 * lhůta na potvrzení ({@see HoldDeadline}) a u aktéra, který vybírá z kalendáře, čas z kalendáře
 * ({@see CalendarFit}). Jediné místo té kontroly: akce termínů i nástroj podržení, který ji pustí dřív,
 * než založí poptávku (#345, G5), aby poptávka nevznikla k času, který podržet nejde.
 *
 * Aktér, který z kalendáře nevybírá (řemeslník, systém), dostane běžnou lhůtu a jeho čas se nemezí; jen čas, který už
 * začal nebo uplynul, neprojde ani jemu ({@see self::requireAhead()}, review #1920 S3: přesun na minulý čas, i čas, který
 * uplynul mezi kartou a jejím schválením).
 */
final readonly class OfferedTimes
{
    public function __construct(
        private AppointmentKinds $kinds,
        private HoldDeadline $deadline,
        private CalendarFit $fit,
    ) {}

    /** Čas, který už začal nebo uplynul, se nenabízí. */
    public const string PASSED = 'time_passed';

    /**
     * @param  array<mixed>  $during  části termínu
     * @param  list<string>  $except  přesouvaný termín a jeho původní, jejichž čas přesun neblokuje
     * @return array{AppointmentTimes, CarbonImmutable} části a lhůta na potvrzení
     *
     * @throws Rejection `invalid_times`, `time_passed`, odmítnutí {@see HoldDeadline::confirmBy()} a {@see CalendarFit::check()}
     */
    public function check(Party $party, string $workerUserId, AppointmentKind $kind, array $during, array $except = []): array
    {
        $rule = $this->kinds->of($kind);
        $times = AppointmentTimes::of($during, Company::current()->timezone);
        $rule->validate($times->ranges());
        $now = CarbonImmutable::now();
        if (! $party->offersFromCalendar()) {
            self::requireAhead($times->span()->start);

            return [$times, $this->deadline->regular($now)];
        }
        $deadline = $this->deadline->confirmBy($times, $now);
        $this->fit->check($workerUserId, $rule, $times, $except);

        return [$times, $deadline];
    }

    /**
     * Odmítne čas, který začíná teď nebo dřív. Volá ho i nástroj, který čas ověří před kartou (`reschedule_appointment`).
     *
     * @throws Rejection `time_passed`
     */
    public static function requireAhead(CarbonImmutable $start): void
    {
        if ($start <= CarbonImmutable::now()) {
            throw new Rejection(self::PASSED, 'Ten čas už začal nebo uplynul.');
        }
    }
}
