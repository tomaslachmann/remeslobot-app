<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\RequestUntilGranted\RequestUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Appointments\Booking\HoldDeadline;
use App\Domain\Appointments\Booking\OfferedTimes;
use App\Domain\Appointments\Internal\AppointmentAccess;
use App\Domain\Appointments\Internal\AppointmentStates;
use App\Support\Time\TimeRange;

/**
 * Zákazník v rozhovoru chce domluvený termín jinam („ve středu nemůžu“) a parťák za stranu zákazníka požádá o přesun
 * na volný čas, který si zákazník vybral (#1605, zakladatel 25. 11. 2026: „Vyřídí sama (Doporučeno)“, popis volby: „u přesunu
 * nabídne dva volné časy a nový čas potvrdí řemeslník; původní termín platí do potvrzení“). Je to týž přesun jako
 * zákazníka přes odkaz (`MoveStep`): stejný řádek automatu ({@see AppointmentStates::rescheduleForCustomer()}) a stejný zápis
 * ({@see ProposeAppointmentTime::proposeAs()}). Nový termín čeká na řemeslníka (navrhl ho parťák, potvrzení pak dostane
 * zákazník šablonou) a původní platí, dokud ho přesun po potvrzení nenahradí. Čas jen z kalendáře s lhůtou
 * ({@see OfferedTimes}, {@see HoldDeadline}); druhý přesun téhož termínu je `reschedule_pending`.
 *
 * Stranu dává přechod, ne modul aktéra: parťák s povolením oblasti by jednal za řemeslníka a přesun by čekal na
 * zákazníka, zakladatel ale řekl, že nový čas potvrdí řemeslník. Třída rizika jako u podržení ({@see RequestUntilGranted}):
 * výsledek sám čeká na řemeslníka. Verze je povinná.
 */
final readonly class RescheduleForCustomer implements ConcernsCustomer, ExpectsVersion, RequestUntilGranted, WithoutArea
{
    /**
     * @param  list<TimeRange>  $during  části nového času
     */
    public function __construct(
        public string $appointmentId,
        public array $during,
        public int $expectedVersion,
    ) {}

    public function customerId(): string
    {
        return AppointmentCustomer::ofAppointment($this->appointmentId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        [$appointment, $party] = AppointmentAccess::locked($context, $this->appointmentId, $this->expectedVersion);

        return ProposeAppointmentTime::proposeAs($context, $appointment, $party, AppointmentStates::rescheduleForCustomer($context, $appointment), $this->during);
    }
}
