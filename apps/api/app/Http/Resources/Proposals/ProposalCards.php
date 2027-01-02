<?php

namespace App\Http\Resources\Proposals;

use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Appointments\AppointmentJob;
use App\Domain\Jobs\Briefs\BriefSide;
use App\Domain\Jobs\Briefs\EnquiryBrief;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobLookup;
use App\Domain\Proposals\Allowances\CardAllowances;
use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Types\AnswerOptions;
use App\Domain\Proposals\Types\CarriesEnquiryType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\ShowsAgreements;
use App\Support\Memo\ScopedMemo;

/**
 * Kam by se jelo, na kartě, kde řemeslník rozhoduje (#867, rozhodnutí zakladatele 9. 11. 2026):
 * návrh s termínem ukáže místo právě té zakázky, ke které termín patří, ať je v jakémkoli stavu;
 * když ta zakázka místo nemá, karta adresu nemá a k poptávkám se nevrací. Návrh bez termínu ukáže
 * poptávky svého zákazníka, které už místo mají, od nejstarší. Návrh, jehož termín ve firmě není
 * (`appointments` je prázdné), žádný termín neukazuje, a je to tedy návrh bez termínu.
 *
 * Karta nese poptávku zakázky se zápisem poptávky (CONTEXT: Karta poptávky, #1198): karta poptávky svou
 * ({@see CarriesEnquiryType}), karta s termínem zakázku svého prvního termínu, v jakémkoli stavu a z jakéhokoli zdroje.
 * Fakta ze záznamů (kdo a kontakt v `customer`, adresa, termín v `appointments`) a pod nimi zápis poptávky jsou vždy
 * podle dnešního stavu, takže se karta doplňuje na místě.
 *
 * Souhlas nabídne i s volbou „příště se neptat“ ({@see CardAllowances}, #488), jen tady: Bára ji ve své složce nemá.
 * Karta, na kterou se Bára ptá, protože se kříží dvě dohody, to řekne ({@see CardAllowances::because()}, #2537); karta dohody,
 * která by se s jinou teprve křížila, taky ({@see AnswerOptions::$because}, #2470).
 *
 * Skládá se až tady, ve výpisu pro aplikaci: {@see Proposals::waiting()} čte i kontext tahu a svět
 * evalů, které adresu nepotřebují a dotaz na zakázky by platily zbytečně. Pro celý výpis nejvýš
 * pět dotazů: zákazníci a zakázky termínů, poptávky zákazníků, zakázky karet poptávky a zápisy poptávek; k tomu dohody
 * o úkonech každé karty, na kterou se Bára ptá podle nich (karty s týmiž úkony jednou).
 *
 * TODO(#596): po zavedení rolí omezit i `job_sites`; člen vidí jen své zakázky.
 */
final readonly class ProposalCards
{
    public function __construct(private JobLookup $jobs, private ProposalTypes $types, private MessageRecipients $recipients, private CardAllowances $allowances) {}

    /**
     * Celý výpis je jeden běh {@see ScopedMemo}: volby, důvod dotazu i příjemce karty se opírají o totéž ověření zprávy.
     *
     * @param  list<OpenProposal>  $proposals
     * @return list<ProposalCard> ve stejném pořadí
     */
    public function of(array $proposals): array
    {
        return ScopedMemo::run(fn (): array => $this->composed($proposals));
    }

    /**
     * @param  list<OpenProposal>  $proposals
     * @return list<ProposalCard>
     */
    private function composed(array $proposals): array
    {
        $appointments = array_values(array_unique(array_merge(...array_map(fn (OpenProposal $open) => array_column($open->appointments, 'appointment_id'), $proposals))));
        AppointmentCustomer::preload($appointments);
        AppointmentJob::preload($appointments);
        $because = array_map(fn (OpenProposal $open): ?string => $open->options->because ?? $this->allowances->because($open->proposal, $open->options), $proposals);
        $proposals = array_map($this->allowing(...), $proposals);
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
        $carried = $this->carried($proposals, $scheduled);
        $briefIds = array_values(array_unique(array_map(fn (Job $job) => $job->id, $carried)));
        $briefs = EnquiryBrief::ofJobs($briefIds);
        $companyBriefs = EnquiryBrief::ofJobs($briefIds, BriefSide::Company);
        $recipients = $this->recipients->of($proposals);

        return array_map(fn (OpenProposal $open, ?string $asksBecause) => new ProposalCard(
            $open,
            $open->appointments === []
                ? $enquiries[$open->customer->id ?? ''] ?? []
                : self::withSite($scheduled, array_column($open->appointments, 'appointment_id')),
            $carried[$open->proposal->id] ?? null,
            $briefs[$carried[$open->proposal->id]->id ?? ''] ?? null,
            $companyBriefs[$carried[$open->proposal->id]->id ?? ''] ?? null,
            $recipients[$open->proposal->id] ?? null,
            $asksBecause,
            ($type = $this->types->get($open->proposal->type)) instanceof ShowsAgreements ? $type->agreements($open->proposal) : null,
        ), $proposals, $because);
    }

    /** Karta s volbami „příště se neptat“ mezi odpověďmi; `customer` je zákazník, u kterého karta čeká. */
    private function allowing(OpenProposal $open): OpenProposal
    {
        return new OpenProposal($open->proposal, $this->allowances->extend($open->proposal, $open->options, $open->customer?->id), $open->appointments, $open->customerMessage, $open->roomId, $open->customer);
    }

    /**
     * Zakázka, jejíž poptávku karta nese, podle ID karty: druh, který to řekne sám ({@see CarriesEnquiryType}), jinak
     * zakázka prvního termínu karty. Karty bez takové zakázky ve výsledku chybí.
     *
     * @param  list<OpenProposal>  $proposals
     * @param  array<string, Job>  $scheduled  zakázka podle ID termínu
     * @return array<string, Job>
     */
    private function carried(array $proposals, array $scheduled): array
    {
        $carried = [];
        $own = [];
        foreach ($proposals as $open) {
            $type = $this->types->get($open->proposal->type);
            $jobId = $type instanceof CarriesEnquiryType ? $type->enquiryJob($open->proposal) : null;
            $first = isset($open->appointments[0]) ? $scheduled[$open->appointments[0]['appointment_id']] ?? null : null;
            if ($jobId !== null) {
                $own[$open->proposal->id] = $jobId;
            } elseif (! $type instanceof CarriesEnquiryType && $first !== null) {
                $carried[$open->proposal->id] = $first;
            }
        }
        $jobs = $own === [] ? [] : Job::query()->whereIn('id', array_values(array_unique($own)))->get()->keyBy('id')->all();
        foreach ($own as $proposalId => $jobId) {
            if (isset($jobs[$jobId])) {
                $carried[$proposalId] = $jobs[$jobId];
            }
        }

        return $carried;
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
