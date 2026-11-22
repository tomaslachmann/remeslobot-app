<?php

namespace App\Domain\CustomerPortal\Appointments;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Appointment;
use App\Domain\CustomerPortal\Appointments\Steps\PortalStepInput;
use App\Domain\CustomerPortal\Appointments\Steps\PortalSteps;
use App\Domain\CustomerPortal\PortalLinks;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use Illuminate\Support\Str;

/**
 * Kroky zákazníka nebo kontaktní osoby s termínem ze stránky portálu (#35): krok z registru
 * ({@see PortalSteps}) podle jména ze skrytého pole, jen existující akce termínů a jejich třídy rizika,
 * jako aktér z odkazu pod stropem zakázky odkazu ({@see PortalLinks::actor()}). Termín se hledá jen mezi
 * termíny zakázky odkazu, nikdy podle zakázky ze vstupu. Verze je z vykreslené stránky: termín, který se
 * mezitím změnil, skončí konfliktem.
 *
 * Vrací `null`, když odkaz neplatí, krok neexistuje nebo termín k zakázce odkazu nepatří; stránka pak
 * neřekne proč, stejně jako u neplatného odkazu.
 */
final readonly class PortalAppointmentRequests
{
    public function __construct(private PortalLinks $links, private PortalSteps $steps) {}

    public function run(string $token, string $stepName, string $appointmentId, string $key, int $version, ?TimeRange $during): ?Result
    {
        $step = $this->steps->named($stepName);
        $link = $step === null || ! Str::isUuid($appointmentId) ? null : $this->links->open($token);
        if ($step === null || $link === null) {
            return null;
        }

        // Termín a aktér se čtou pod RLS firmy odkazu; akci pak pustí `Actions::run` samo ve firmě aktéra.
        /** @var array{Actor, Appointment, bool}|null $found */
        $found = CompanyContext::run($link->company_id, function () use ($link, $appointmentId): ?array {
            $appointment = Appointment::ofJob($link->job_id)->whereKey($appointmentId)->first();

            return $appointment === null ? null : [$this->links->actor($link), $appointment, JobAppointments::hasLive($link->job_id)];
        });
        if ($found === null) {
            return null;
        }
        [$actor, $appointment, $live] = $found;

        return $step->run($actor, $appointment, new PortalStepInput($key, $version, $during, $live));
    }
}
