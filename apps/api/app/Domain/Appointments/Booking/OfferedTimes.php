<?php

namespace App\Domain\Appointments\Booking;

use App\Domain\Actions\Actor;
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
 * Aktér, který z kalendáře nevybírá (řemeslník, systém), dostane běžnou lhůtu a jeho čas se nemezí.
 */
final readonly class OfferedTimes
{
    public function __construct(
        private AppointmentKinds $kinds,
        private HoldDeadline $deadline,
        private CalendarFit $fit,
    ) {}

    /**
     * @param  array<mixed>  $during  části termínu
     * @param  list<string>  $except  přesouvaný termín a jeho původní, jejichž čas přesun neblokuje
     * @param  bool  $awaitsConfirmation  čeká termín na potvrzení ({@see self::awaitsConfirmation()})
     * @return array{AppointmentTimes, CarbonImmutable} části a lhůta na potvrzení
     *
     * @throws Rejection `invalid_times`, odmítnutí {@see HoldDeadline::confirmBy()} a {@see CalendarFit::check()}
     */
    public function check(Party $party, string $workerUserId, AppointmentKind $kind, array $during, array $except = [], bool $awaitsConfirmation = true): array
    {
        $rule = $this->kinds->of($kind);
        $times = AppointmentTimes::of($during, Company::current()->timezone);
        $rule->validate($times->ranges());
        $now = CarbonImmutable::now();
        if (! $party->offersFromCalendar()) {
            return [$times, $this->deadline->regular($now)];
        }
        $deadline = $this->deadline->confirmBy($times, $now, $awaitsConfirmation);
        $this->fit->check($workerUserId, $rule, $times, $except);

        return [$times, $deadline];
    }

    /**
     * Čeká nové podržení aktéra na potvrzení? Ne, když aktér potvrzuje za stranu, na kterou by čekalo
     * (parťák s povolením oblasti, zakladatel 3. 11. 2026: „Rovnou domluvený“).
     */
    public function awaitsConfirmation(Party $party, Actor $actor): bool
    {
        $side = $party->side($actor);

        return $side === null || $side->awaiting() !== $party->proposer()?->side()->other()->awaiting();
    }
}
