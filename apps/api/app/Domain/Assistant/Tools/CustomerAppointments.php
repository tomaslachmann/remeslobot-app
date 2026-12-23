<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Termíny zákazníka místnosti tahu, jak je vidí Bára v rozhovoru se zákazníkem: jen na jeho otevřených zakázkách
 * ({@see CustomerJobs}: zakázka ke kontrole řemeslníka, #738, tu není). Zákazníka ani místnost neurčuje argument modelu,
 * jen tah. Jediné místo, kde nástroje zákazníka hledají jeho termín podle času, ke kterému se zákazník vyjádřil
 * (přijetí nabídnutého času #1083, odvolání čekající žádosti #1210), a zdroj faktu o nich v popisu místnosti: co tah
 * vidí, to nástroj najde. Čte ve firmě tahu.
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

    /**
     * Fakta termínů ({@see Appointment::facts()}) zákazníka místnosti ve stavu `$state`, od nejdřívějšího.
     *
     * @return list<array{id: string, state: string, parts: list<array{starts_at: string, ends_at: string}>}>
     */
    public function factsInState(AssistantTurn $turn, AppointmentState $state, Timezone $timezone): array
    {
        $ids = array_keys($this->startsInState($turn, $state));

        return $ids === [] ? [] : CompanyContext::run($turn->companyId, function () use ($ids, $timezone): array {
            $found = Appointment::query()->whereIn('id', $ids)->get()->keyBy('id');

            return array_values(array_filter(array_map(fn (string $id): ?array => $found->get($id)?->facts($timezone), $ids)));
        });
    }

    /** Jediný termín zákazníka místnosti ve stavu `$state`, který začíná v `$start`, nebo `null` (žádný, nebo víc). */
    public function startingAt(AssistantTurn $turn, CarbonImmutable $start, AppointmentState $state): ?Appointment
    {
        $found = $this->allStartingAt($turn, $start, $state);

        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * Všechny termíny zákazníka místnosti ve stavu `$state`, které začínají v `$start` (porovnává se okamžik, ne zápis
     * s posunem), s `$jobId` jen u té zakázky. Volající tak rozliší „žádný“ od „víc“ a nehádá. `$jobId` musí být
     * ověřené ID otevřené zakázky zákazníka ({@see CustomerJobs::openId()}).
     *
     * @return list<Appointment>
     */
    public function allStartingAt(AssistantTurn $turn, CarbonImmutable $start, AppointmentState $state, ?string $jobId = null): array
    {
        $ids = array_keys(array_filter($this->startsInState($turn, $state), fn (CarbonImmutable $starts) => $starts->equalTo($start)));

        return $ids === [] ? [] : CompanyContext::run($turn->companyId, fn (): array => array_values(Appointment::query()->whereIn('id', $ids)
            ->when($jobId !== null, fn ($query) => $query->where('job_id', $jobId))->orderBy('created_at')->orderBy('id')->get()->all()));
    }
}
