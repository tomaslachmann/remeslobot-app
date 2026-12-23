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
 * Aktér, který z kalendáře nevybírá (řemeslník, systém), má stejnou lhůtu, jen se jeho čas nemezí; jen čas, který už
 * začal nebo uplynul, se zákazníkovi nenabízí ani za něj ({@see self::requireAhead()}, review #1920 S3: přesun na minulý
 * čas, i čas, který uplynul mezi kartou a jejím schválením). Zápis už domluveného termínu ({@see self::agreed()}) minulý
 * čas pustí: řemeslník zapisuje i to, co proběhlo (zakladatel 11. 12. 2026: „Ano, zpětný zápis má jít (Doporučeno)“).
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
     * Čas nabízený zákazníkovi: jako {@see self::agreed()}, navíc nezačíná teď ani dřív.
     *
     * @param  array<mixed>  $during  části termínu
     * @param  list<string>  $except  přesouvaný termín a jeho původní, jejichž čas přesun neblokuje
     * @return array{AppointmentTimes, CarbonImmutable} části a lhůta na potvrzení
     *
     * @throws Rejection `invalid_times`, `time_passed`, odmítnutí {@see HoldDeadline::requireOfferable()}, {@see HoldDeadline::confirmBy()} a {@see CalendarFit::check()}
     */
    public function check(Party $party, string $workerUserId, AppointmentKind $kind, array $during, array $except = []): array
    {
        $offered = $this->agreed($party, $workerUserId, $kind, $during, $except);
        self::requireAhead($offered[0]->span()->start);

        return $offered;
    }

    /**
     * Čas termínu už domluveného se zákazníkem (zápis domluveného mimo aplikaci): části, lhůta a u aktéra z kalendáře
     * čas z kalendáře; minulý čas projde, zpětný zápis jde.
     *
     * @param  array<mixed>  $during  části termínu
     * @param  list<string>  $except  termíny, jejichž čas neblokuje
     * @return array{AppointmentTimes, CarbonImmutable} části a lhůta na potvrzení
     *
     * @throws Rejection `invalid_times`, odmítnutí {@see HoldDeadline::requireOfferable()}, {@see HoldDeadline::confirmBy()} a {@see CalendarFit::check()}
     */
    public function agreed(Party $party, string $workerUserId, AppointmentKind $kind, array $during, array $except = []): array
    {
        $rule = $this->kinds->of($kind);
        $times = AppointmentTimes::of($during, Company::current()->timezone);
        $rule->validate($times->ranges());
        $now = CarbonImmutable::now();
        $deadline = $this->deadline->confirmBy($times, $now);
        if ($party->offersFromCalendar()) {
            $this->deadline->requireOfferable($times, $now);
            $this->fit->check($workerUserId, $rule, $times, $except);
        }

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
