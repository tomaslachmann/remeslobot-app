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
 * lhůta na potvrzení a u aktéra, který vybírá z kalendáře, čas z kalendáře ({@see CalendarFit}).
 * Jediné místo té kontroly: akce termínů i nástroj podržení, který ji pustí dřív, než založí
 * poptávku (#345, G5), aby poptávka nevznikla k času, který podržet nejde.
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
     * @return array{AppointmentTimes, CarbonImmutable} části a lhůta na potvrzení
     *
     * @throws Rejection `invalid_times`, `calendar_not_configured`, `no_working_day` a odmítnutí {@see CalendarFit::check()}
     */
    public function check(Party $party, string $workerUserId, AppointmentKind $kind, array $during, array $except = []): array
    {
        $rule = $this->kinds->of($kind);
        $times = AppointmentTimes::of($during, Company::current()->timezone);
        $rule->validate($times->ranges());
        // TODO(#714): čas, který už Bára zákazníkovi nabídla, tu po posunu lhůty padne na
        // `before_hold_deadline`; lhůta se má počítat od chvíle nabídky, nejpozději 18:00 den před termínem.
        $deadline = $this->deadline->after(CarbonImmutable::now());
        if ($party->offersFromCalendar()) {
            $this->fit->check($workerUserId, $rule, $times, $deadline, $except);
        }

        return [$times, $deadline];
    }
}
