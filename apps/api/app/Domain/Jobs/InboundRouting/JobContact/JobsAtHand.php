<?php

namespace App\Domain\Jobs\InboundRouting\JobContact;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\AppointmentDay;
use App\Domain\Calendar\AppointmentState;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatusPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Které zakázky se právě řeší, takže se jich zpráva kontaktní osoby může týkat (#137, zakladatel 30. 12. 2026: „pokud jsou
 * ty zakazky nejak soubezne, tak se zepta, ale pokud je nejaka uz hotova nebo dlouho v budoucnu tak sama ví“). Rozhoduje
 * jen stav zakázky a její termíny, nikdy text zprávy:
 *
 * - v práci: vždy;
 * - jinak otevřená: ano, pokud není dlouho v budoucnu, tedy pokud na ni platný termín teprve čeká a žádný není do
 *   {@see self::NEAR_DAYS} dnů od dneška (dopředu ani dozadu). Bez termínu se neví, kdy bude, a tak se počítá;
 * - dokončená: ještě {@see self::NEAR_DAYS} dnů, protože čerstvě hotovou práci může reklamovat a její zpráva by jinak
 *   skončila u zákazníka té druhé. Kdy skončila, se bere jako u odkazu do portálu z poslední změny zakázky
 *   ({@see PortalLinks}): pozdější úprava lhůtu jen prodlouží, takže se Bára spíš zeptá, než aby zprávu poslala jinam;
 * - ztracená a zrušená: ne.
 *
 * Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class JobsAtHand
{
    /**
     * Hranice „dlouho v budoucnu“ i čerstvě hotové zakázky. Výklad, číslo zakladatel neřekl: měsíc je víc než běžný předstih,
     * se kterým se domlouvá a potvrzuje termín, a dost na to, aby se ukázala vada hotové práce.
     */
    public const int NEAR_DAYS = 30;

    public function __construct(private JobStatusPolicy $policy) {}

    /**
     * @param  Collection<int, Job>  $jobs
     * @return Collection<int, Job> ty, které se právě řeší, ve stejném pořadí
     */
    public function among(Collection $jobs): Collection
    {
        $ids = array_values($jobs->map(fn (Job $job): string => $job->id)->all());
        $appointments = Appointment::query()->whereIn('job_id', $ids)
            ->whereIn('state', array_filter(AppointmentState::cases(), fn (AppointmentState $state): bool => $state->occupiesTime()))
            ->with('days')->get()->groupBy('job_id');

        return $jobs->filter(fn (Job $job): bool => $this->isAtHand($job, $appointments->get($job->id, new Collection)))->values();
    }

    /** @param  Collection<int, Appointment>  $appointments  platné termíny zakázky */
    private function isAtHand(Job $job, Collection $appointments): bool
    {
        if ($this->policy->isFinished($job->status)) {
            return $job->updated_at?->gte(now()->subDays(self::NEAR_DAYS)) === true;
        }

        return ! $this->policy->isTerminal($job->status) && ($this->policy->isUnderway($job->status) || ! self::farAhead($appointments));
    }

    /** @param  Collection<int, Appointment>  $appointments  platné termíny zakázky */
    private static function farAhead(Collection $appointments): bool
    {
        $from = CarbonImmutable::now()->subDays(self::NEAR_DAYS);
        $until = CarbonImmutable::now()->addDays(self::NEAR_DAYS);
        $days = $appointments->flatMap(fn (Appointment $appointment) => $appointment->days);

        return $days->contains(fn (AppointmentDay $day): bool => $day->starts_at->gt($until))
            && ! $days->contains(fn (AppointmentDay $day): bool => $day->ends_at->gte($from) && $day->starts_at->lte($until));
    }
}
