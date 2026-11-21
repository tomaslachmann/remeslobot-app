<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;

/**
 * Termíny zákazníka místnosti tahu, jak je vidí Bára v rozhovoru se zákazníkem: jen na jeho otevřených zakázkách
 * ({@see CustomerJobs}: zakázka ke kontrole řemeslníka, #738, tu není). Zákazníka ani místnost neurčuje argument modelu,
 * jen tah. Jediné místo, kde nástroje zákazníka hledají jeho termín podle času, ke kterému se zákazník vyjádřil
 * (přijetí nabídnutého času #1083, odvolání čekající žádosti #1210). Čte ve firmě tahu.
 */
final readonly class CustomerAppointments
{
    public function __construct(private CustomerJobs $jobs) {}

    /**
     * Začátky termínů zákazníka místnosti ve stavu `$state` podle ID termínu, od nejdřívějšího.
     *
     * @return array<string, CarbonImmutable>
     */
    public function startsInState(AssistantTurn $turn, AppointmentState $state): array
    {
        return CompanyContext::run($turn->companyId, function () use ($turn, $state): array {
            $jobs = array_column($this->jobs->open(RoomCustomer::of($turn->subjectId)), 'id');
            $starts = [];
            foreach (Appointment::query()->where('state', $state->value)->whereIn('job_id', $jobs)->get() as $appointment) {
                $starts[$appointment->id] = $appointment->startsAt();
            }
            asort($starts);

            return $starts;
        });
    }

    /** Jediný termín zákazníka místnosti ve stavu `$state`, který začíná v `$start`, nebo `null` (žádný, nebo víc). */
    public function startingAt(AssistantTurn $turn, CarbonImmutable $start, AppointmentState $state): ?Appointment
    {
        $found = array_keys(array_filter($this->startsInState($turn, $state), fn (CarbonImmutable $starts) => $starts->equalTo($start)));

        return count($found) === 1 ? CompanyContext::run($turn->companyId, fn (): ?Appointment => Appointment::query()->find($found[0])) : null;
    }
}
