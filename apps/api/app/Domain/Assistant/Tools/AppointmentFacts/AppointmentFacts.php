<?php

namespace App\Domain\Assistant\Tools\AppointmentFacts;

use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;

/**
 * Údaje o termínu do výsledku nástroje ({@see Appointment::facts()}) s časy v podobě režimu tahu, v hovoru i slovy. Výsledek
 * je přímým podkladem kontroly odpovědi (#137), proto sám nese časy, o kterých Bára po úkonu mluví: zrušený nebo uvolněný
 * termín i původní termín přesunu, který dál platí.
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
}
