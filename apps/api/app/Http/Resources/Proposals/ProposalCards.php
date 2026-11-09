<?php

namespace App\Http\Resources\Proposals;

use App\Domain\Appointments\AppointmentJob;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobLookup;
use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Proposals;

/**
 * Kam by se jelo, na kartě, kde řemeslník rozhoduje (#867, rozhodnutí zakladatele 9. 11. 2026):
 * návrh s termínem ukáže místo právě té zakázky, ke které termín patří, ať je v jakémkoli stavu;
 * když ta zakázka místo nemá, karta adresu nemá a k poptávkám se nevrací. Návrh bez termínu ukáže
 * poptávky svého zákazníka, které už místo mají, od nejstarší. Návrh, jehož termín ve firmě není
 * (`appointments` je prázdné), žádný termín neukazuje, a je to tedy návrh bez termínu.
 *
 * Skládá se až tady, ve výpisu pro aplikaci: {@see Proposals::waiting()} čte i kontext tahu a svět
 * evalů, které adresu nepotřebují a dotaz na zakázky by platily zbytečně. Pro celý výpis nejvýš
 * dva dotazy: jeden na zakázky termínů, jeden na poptávky zákazníků.
 *
 * TODO(#596): po zavedení rolí omezit i `job_sites`; člen vidí jen své zakázky.
 */
final readonly class ProposalCards
{
    public function __construct(private JobLookup $jobs) {}

    /**
     * @param  list<OpenProposal>  $proposals
     * @return list<ProposalCard> ve stejném pořadí
     */
    public function of(array $proposals): array
    {
        $appointmentIds = [];
        $customerIds = [];
        foreach ($proposals as $open) {
            if ($open->appointments !== []) {
                $appointmentIds = [...$appointmentIds, ...array_column($open->appointments, 'appointment_id')];
            } elseif ($open->customer !== null) {
                $customerIds[] = $open->customer->id;
            }
        }
        $scheduled = AppointmentJob::ofAppointments(array_values(array_unique($appointmentIds)));
        $enquiries = $this->jobs->enquiriesWithSite($customerIds);

        return array_map(fn (OpenProposal $open) => new ProposalCard(
            $open,
            $open->appointments === []
                ? $enquiries[$open->customer->id ?? ''] ?? []
                : self::withSite($scheduled, array_column($open->appointments, 'appointment_id')),
        ), $proposals);
    }

    /**
     * Zakázky termínů `$appointmentIds`, které mají místo realizace: v pořadí termínů, každá jednou.
     *
     * @param  array<string, Job>  $scheduled  zakázka podle ID termínu
     * @param  list<string>  $appointmentIds
     * @return list<Job>
     */
    private static function withSite(array $scheduled, array $appointmentIds): array
    {
        $jobs = [];
        foreach ($appointmentIds as $appointmentId) {
            $job = $scheduled[$appointmentId] ?? null;
            if ($job !== null && $job->site() !== null) {
                $jobs[$job->id] = $job;
            }
        }

        return array_values($jobs);
    }
}
