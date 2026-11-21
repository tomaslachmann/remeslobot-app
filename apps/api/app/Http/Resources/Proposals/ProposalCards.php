<?php

namespace App\Http\Resources\Proposals;

use App\Domain\Appointments\AppointmentJob;
use App\Domain\Jobs\Briefs\EnquiryBrief;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobLookup;
use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Types\Notice\Enquiry\EnquiryCards;

/**
 * Kam by se jelo, na kartě, kde řemeslník rozhoduje (#867, rozhodnutí zakladatele 9. 11. 2026):
 * návrh s termínem ukáže místo právě té zakázky, ke které termín patří, ať je v jakémkoli stavu;
 * když ta zakázka místo nemá, karta adresu nemá a k poptávkám se nevrací. Návrh bez termínu ukáže
 * poptávky svého zákazníka, které už místo mají, od nejstarší. Návrh, jehož termín ve firmě není
 * (`appointments` je prázdné), žádný termín neukazuje, a je to tedy návrh bez termínu.
 *
 * Karta poptávky a karta termínu, která ji zastupuje, nesou poptávku se zápisem poptávky ({@see EnquiryCards}, #1198):
 * fakta ze záznamů (kdo a kontakt v `customer`, adresa, termín v `appointments`) a pod nimi zápis Báry, vždy podle
 * dnešního stavu, takže se karta doplňuje na místě.
 *
 * Skládá se až tady, ve výpisu pro aplikaci: {@see Proposals::waiting()} čte i kontext tahu a svět
 * evalů, které adresu nepotřebují a dotaz na zakázky by platily zbytečně. Pro celý výpis nejvýš
 * pět dotazů: zakázky termínů, poptávky zákazníků, zakázky karet poptávky a karet termínu a jejich zápisy.
 *
 * TODO(#596): po zavedení rolí omezit i `job_sites`; člen vidí jen své zakázky.
 */
final readonly class ProposalCards
{
    public function __construct(private JobLookup $jobs, private EnquiryCards $enquiryCards) {}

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
        $carried = $this->enquiryCards->jobsOf(array_map(fn (OpenProposal $open) => $open->proposal, $proposals));
        $briefs = EnquiryBrief::ofJobs(array_values(array_unique(array_map(fn (Job $job) => $job->id, $carried))));

        return array_map(fn (OpenProposal $open) => new ProposalCard(
            $open,
            $open->appointments === []
                ? $enquiries[$open->customer->id ?? ''] ?? []
                : self::withSite($scheduled, array_column($open->appointments, 'appointment_id')),
            $carried[$open->proposal->id] ?? null,
            $briefs[$carried[$open->proposal->id]->id ?? ''] ?? null,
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
