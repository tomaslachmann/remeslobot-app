<?php

namespace App\Domain\CustomerPortal\Page;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Company\Company;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Company\Profile\PublicStorefront;
use App\Domain\CustomerPortal\Appointments\JobAppointments;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\Jobs\Job;
use App\Domain\Rooms\Outbound\AiDisclosure;
use App\Support\Tenancy\CompanyContext;

/**
 * Co stránka portálu ukáže (ADR 0047): jméno řemeslníka jako na výloze, název zakázky odkazu, její
 * termíny ({@see JobAppointments}, {@see PortalAppointment}, #35) a podpis parťáka, který říká, že je AI
 * (ADR 0033). Zakázka i firma se berou jen z odkazu, nikdy ze vstupu, a čtou se pod RLS firmy odkazu.
 */
final readonly class PortalPage
{
    /** @param list<PortalAppointment> $appointments */
    public function __construct(
        public string $tradesmanName,
        public string $jobTitle,
        public array $appointments,
        public string $assistantSignature,
    ) {}

    /** Stránka platného odkazu, nebo `null`, když zakázka nebo firma mezitím zmizela. */
    public static function of(PortalLink $link): ?self
    {
        return CompanyContext::run($link->company_id, function () use ($link): ?self {
            $job = Job::query()->find($link->job_id);
            $company = Company::query()->find($link->company_id);
            if ($job === null || $company === null) {
                return null;
            }
            $slots = app(AlternativeSlots::class);
            $appointments = array_map(fn (Appointment $appointment) => PortalAppointment::of($appointment, $company->timezone, $slots), JobAppointments::shown($job->id));

            return new self(PublicStorefront::of($company)->name, $job->title, $appointments, AiDisclosure::text(app(CustomerPersonas::class)->of($company->id)));
        });
    }
}
