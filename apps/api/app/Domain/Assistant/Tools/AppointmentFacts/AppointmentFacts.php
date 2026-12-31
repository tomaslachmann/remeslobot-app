<?php

namespace App\Domain\Assistant\Tools\AppointmentFacts;

use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Company\Company;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Jobs\Job;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;

/**
 * Údaje o termínu do výsledku nástroje ({@see Appointment::facts()}) s časy v podobě režimu tahu, v hovoru i slovy. Výsledek
 * sám nese časy, o kterých Bára po úkonu mluví (#137): zrušený nebo uvolněný termín i původní termín přesunu, který dál platí.
 */
final readonly class AppointmentFacts
{
    public function __construct(private TurnModes $modes) {}

    /** @return array{id: string, state: string, parts: list<array{starts_at: string, ends_at: string, spoken?: string}>} */
    public function of(AssistantTurn $turn, string $appointmentId): array
    {
        return CompanyContext::run($turn->companyId, function () use ($turn, $appointmentId): array {
            $times = $this->modes->toolTimesOf($turn->mode);
            $timezone = Company::current()->timezone;

            return Appointment::query()->findOrFail($appointmentId)->factsWith(fn (TimeRange $part): array => $times->slot($part, $timezone));
        });
    }

    /**
     * Název zakázky termínu do údajů výsledku pod klíčem {@see ClaimCheck::JOB_TITLE}, na jednom řádku.
     */
    public function jobTitle(AssistantTurn $turn, string $appointmentId): string
    {
        return CompanyContext::run($turn->companyId, fn (): string => (string) TradesmanProfile::clean(Job::query()->findOrFail(Appointment::query()->findOrFail($appointmentId)->job_id)->title));
    }
}
