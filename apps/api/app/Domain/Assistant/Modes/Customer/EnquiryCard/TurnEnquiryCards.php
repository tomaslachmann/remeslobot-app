<?php

namespace App\Domain\Assistant\Modes\Customer\EnquiryCard;

use App\Domain\Actions\Actor;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobSources;
use App\Domain\Jobs\JobStatus;
use App\Domain\Proposals\Actions\RaisedProposal;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Notice\Enquiry\EnquiryCards;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/**
 * Karta poptávky na konci tahu zákazníka (CONTEXT: Karta poptávky, #1198, návrh #1196 §3.3): zakládá ji kód, ne
 * nástroj, takže řemeslník se o poptávce dozví jednou kartou s tím, co tah zjistil, ne po kouskách. Oznámení
 * „Zákazník chce novou práci“ z `create_enquiry` tím zaniká.
 *
 * Karta je u každé poptávky zákazníka místnosti, kterou tah vidí v `open_jobs` (bez zakázek ke kontrole, #738) a která
 * vznikla z rozhovoru; ruční zakázku řemeslníka zná řemeslník sám. Klíč karty je zakázka ({@see EnquiryCards::key()}),
 * ne tah: další tahy ji nezakládají znovu, ani když ji řemeslník vyřídil, a opakované zpracování konce tahu ji
 * nezdvojí. Obsah se doplňuje na místě, skládá ho výpis pro aplikaci při čtení.
 *
 * Karta termínu kartu poptávky zastupuje (zakladatel 18. 11. 2026): termín čekající na řemeslníka má vždy kartu termínu
 * (podržení `appointment_request`, srážka), která nese řádky poptávky ({@see EnquiryCards::jobsOf()}). Zakázka, která už
 * nějaký termín má, kartu poptávky nedostane: o termínu řemeslník rozhodl nebo rozhoduje sám. Čekající kartu poptávky
 * podržení v pozdějším tahu stáhne, řemeslník má k poptávce jen kartu termínu. Rozhoduje stav záznamů, ne text (ADR 0041).
 *
 * Volá ji režim zákazník na konci tahu, i po záloze. Stažení i karta nesou tah (klíč, `turn_id`), takže je Hlídač
 * nebere jako podnět zvenku (stráž `customer_step`, #1200).
 *
 * TODO(#1019): režim telefon zakládá poptávku stejně, kartu dostane odsud, až bude registrovaný.
 */
final readonly class TurnEnquiryCards
{
    public function __construct(private CustomerJobs $jobs, private Proposals $proposals, private TurnSubjects $subjects) {}

    /** Stáhne karty poptávek zákazníka tahu, které zastoupila karta termínu, a založí chybějící. */
    public function settle(AssistantTurn $turn): void
    {
        $actor = Actor::assistant($turn->companyId);
        [$replaced, $missing] = CompanyContext::run($turn->companyId, fn () => $this->plan($turn));
        foreach ($replaced as $card) {
            // Řemeslník kartu mohl mezitím vyřídit: odmítnuté stažení nic nemění.
            $this->proposals->withdraw($actor, $card->id, TurnKey::ofTurn($turn->id)."enquiry-card-withdraw:{$card->id}");
        }
        $subject = $this->subjects->proposalSubjectOf($turn);
        foreach ($missing as $job) {
            $key = EnquiryCards::key($job->id);
            $result = $this->proposals->raise($actor, new RaiseProposal(
                type: NoticeType::NAME,
                subjectType: $subject->type,
                subjectId: $subject->id,
                payload: ['text' => EnquiryCards::heading($job->title), NoticeType::JOB => $job->id],
                idempotencyKey: $key,
                turnId: $turn->id,
                agentVersion: $turn->agentVersion,
            ));
            RaisedProposal::require($result, "Kartu poptávky ({$key})");
        }
    }

    /**
     * Co udělat: čekající karty, jejichž zakázka má termín čekající na řemeslníka (zastupuje je karta termínu), a poptávky
     * bez karty a bez termínu (karta vznikne).
     *
     * @return array{list<Proposal>, list<Job>}
     */
    private function plan(AssistantTurn $turn): array
    {
        $jobs = $this->enquiries($turn);
        if ($jobs === []) {
            return [[], []];
        }
        $cards = $this->cards($jobs);
        /** @var array<string, list<AppointmentState>> $states stavy termínů podle zakázky */
        $states = [];
        foreach (Appointment::query()->whereIn('job_id', array_map(fn (Job $job) => $job->id, $jobs))->get(['job_id', 'state']) as $appointment) {
            $states[$appointment->job_id][] = $appointment->state;
        }
        $replaced = array_filter($cards, fn (Proposal $card, string $jobId) => $card->status === ProposalStatus::Pending
            && in_array(AppointmentState::AwaitingTradesman, $states[$jobId] ?? [], true), ARRAY_FILTER_USE_BOTH);
        $missing = array_filter($jobs, fn (Job $job) => ! isset($cards[$job->id]) && ! isset($states[$job->id]));

        return [array_values($replaced), array_values($missing)];
    }

    /**
     * Poptávky z rozhovoru, které tah zákazníka vidí, od nejstarší.
     *
     * @return list<Job>
     */
    private function enquiries(AssistantTurn $turn): array
    {
        $open = array_filter($this->jobs->open(RoomCustomer::of($turn->subjectId)), fn (array $job) => $job['status'] === JobStatus::Enquiry->value);

        return $open === [] ? [] : array_values(Job::query()->whereIn('id', array_column($open, 'id'))
            ->where('source_channel', '<>', JobSources::MANUAL)->orderBy('created_at')->orderBy('id')->get()->all());
    }

    /**
     * Karty poptávek zakázek v jakémkoli stavu, podle ID zakázky.
     *
     * @param  list<Job>  $jobs
     * @return array<string, Proposal>
     */
    private function cards(array $jobs): array
    {
        $byKey = $jobs === [] ? [] : Proposal::query()->whereIn('idempotency_key', array_map(fn (Job $job) => EnquiryCards::key($job->id), $jobs))->get()->keyBy('idempotency_key')->all();
        $cards = [];
        foreach ($jobs as $job) {
            if (isset($byKey[EnquiryCards::key($job->id)])) {
                $cards[$job->id] = $byKey[EnquiryCards::key($job->id)];
            }
        }

        return $cards;
    }
}
