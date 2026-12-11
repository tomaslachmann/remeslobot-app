<?php

namespace App\Domain\CustomerPortal\Appointments\Steps;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Appointment;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\Steps\PortalStep;
use App\Domain\CustomerPortal\Steps\PortalStepInput;
use App\Support\Tenancy\CompanyContext;

/**
 * Krok s termínem ze stránky portálu (#35): předmětem kroku je termín, který se hledá jen mezi termíny
 * zakázky odkazu (pod RLS firmy odkazu). Termín jiné zakázky, i téhož zákazníka, krok nenajde a vrátí
 * `null`. Krok pak volá jen existující akci termínů přes fasádu `Appointments`.
 */
abstract readonly class AppointmentStep implements PortalStep
{
    final public function run(Actor $actor, PortalLink $link, PortalStepInput $input): ?Result
    {
        // Odkaz na člověka zakázku nemá, termín přes něj nejde (#1881).
        $appointment = CompanyContext::run($link->company_id, fn (): ?Appointment => $link->withJob(
            fn (string $jobId): ?Appointment => Appointment::ofJob($jobId)->whereKey($input->subject)->first(),
            fn (): ?Appointment => null,
        ));

        return $appointment === null ? null : $this->runOn($actor, $appointment, $input);
    }

    /**
     * Provede krok s termínem zakázky odkazu. `null` = krok u tohoto termínu není (stránka ho nenabízí).
     */
    abstract protected function runOn(Actor $actor, Appointment $appointment, PortalStepInput $input): ?Result;
}
