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
use App\Domain\Company\Company;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;

/**
 * Zákazník v rozhovoru chce jiný čas své návštěvy a parťák ho za jeho stranu změní na volný čas, který si zákazník vybral
 * (#1605; #137, zakladatel 30. 12. 2026: i u návštěvy, která teprve čeká na řemeslníka). Je to táž změna jako zákazníka přes
 * odkaz: stejné řádky automatu ({@see AppointmentStates::rescheduleForCustomer()}) a stejný zápis
 * ({@see ProposeAppointmentTime::proposeAs()}). U domluveného termínu vznikne přesun, který čeká na řemeslníka, a původní platí,
 * dokud ho přesun po potvrzení nenahradí. Termín čekající na řemeslníka (nová návštěva i přesun) dostane nový čas na místě,
 * v jedné transakci: když neprojde, zůstane dosavadní. Čas jen z kalendáře s lhůtou ({@see OfferedTimes}, {@see HoldDeadline});
 * druhý přesun téhož termínu je `reschedule_pending`.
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

        $timezone = Company::current()->timezone;
        $parts = fn (): array => array_map(fn (TimeRange $part): array => IsoTimeRange::toFieldsIn($part, $timezone), $appointment->parts());
        $previous = $parts();
        $proposed = ProposeAppointmentTime::proposeAs($context, $appointment, $party, AppointmentStates::rescheduleForCustomer($context, $appointment), $this->during);

        // Dřívější čas změněný na místě už v termínu není, proto ho nese výsledek; u přesunu ho dál nese původní termín
        // a stejný čas podržený znovu po lhůtě dřívější není.
        return isset($proposed['replaces_appointment_id']) || $previous === $parts() ? $proposed : [...$proposed, 'previous_parts' => $previous];
    }
}
