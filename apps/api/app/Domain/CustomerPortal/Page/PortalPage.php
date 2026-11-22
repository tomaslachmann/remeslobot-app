<?php

namespace App\Domain\CustomerPortal\Page;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Appointments\EndReason;
use App\Domain\Company\Company;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Company\Profile\PublicStorefront;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\Jobs\Job;
use App\Domain\Rooms\Outbound\AiDisclosure;
use App\Support\Tenancy\CompanyContext;

/**
 * Co stránka portálu ukáže (ADR 0047): jméno řemeslníka jako na výloze, název zakázky odkazu, její
 * termíny ({@see PortalAppointment}, #35) a podpis parťáka, který říká, že je AI (ADR 0033). Zakázka
 * i firma se berou jen z odkazu, nikdy ze vstupu, a čtou se pod RLS firmy odkazu.
 *
 * Termíny (rozhodnutí orchestrátora 22. 11. 2026): všechny živé (čekající a domluvené, i čekající přesun
 * vedle původního domluveného); když žádný není, poslední skončený kromě nahrazeného potvrzeným přesunem
 * a přesunu, který skončil se zrušeným původním: ten příběh nese původní termín.
 */
final readonly class PortalPage
{
    /** Skončené termíny, které stránka neukáže: jejich příběh nese jiný termín. */
    private const array UNTOLD = [EndReason::Superseded, EndReason::OriginalCancelled];

    /** @param list<PortalAppointment> $appointments */
    public function __construct(
        public string $tradesmanName,
        public string $jobTitle,
        public array $appointments = [],
        public string $assistantSignature = '',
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
            $appointments = array_map(fn (Appointment $appointment) => PortalAppointment::of($appointment, $company->timezone, $slots), self::shown($job->id));

            return new self(PublicStorefront::of($company)->name, $job->title, $appointments, AiDisclosure::text(app(CustomerPersonas::class)->of($company->id)));
        });
    }

    /** @return list<Appointment> */
    private static function shown(string $jobId): array
    {
        $all = Appointment::ofJob($jobId)->get();
        $live = $all->filter(fn (Appointment $appointment) => $appointment->state->occupiesTime());
        if ($live->isNotEmpty()) {
            return array_values($live->all());
        }
        $last = $all->reject(fn (Appointment $appointment) => in_array($appointment->end_reason, self::UNTOLD, true))->last();

        return $last === null ? [] : [$last];
    }
}
