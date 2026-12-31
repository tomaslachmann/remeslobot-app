<?php

namespace App\Domain\Assistant\Modes\Customer\EnquiryCard;

use App\Domain\Actions\Actor;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Proposer;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\WithdrawHeldTime\WithdrawnInTurn;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobSources;
use App\Domain\Jobs\JobStatus;
use App\Domain\Proposals\Actions\RaisedProposal;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Listing;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/**
 * Karta poptávky na konci tahu zákazníka (CONTEXT: Karta poptávky, #1198, návrh #1196 §3.3): oznámení s `job_id`
 * ({@see NoticeType::JOB}), které zakládá kód, ne nástroj, takže řemeslník se o poptávce dozví jednou kartou s tím, co
 * tah zjistil, ne po kouskách. Obsah se neukládá: fakta ze záznamů a zápis poptávky k ní skládá výpis pro aplikaci při
 * každém čtení, proto se karta doplňuje na místě.
 *
 * Karta je u každé poptávky zákazníka místnosti, kterou tah vidí v `open_jobs` (bez zakázek ke kontrole, #738) a která
 * vznikla z rozhovoru; ruční zakázku řemeslníka zná řemeslník sám. Klíč karty je zakázka a pořadí karty u ní
 * ({@see self::key()}), ne tah: další tahy ani opakované zpracování konce tahu kartu nezdvojí a vyřízenou nevrátí.
 *
 * Karta termínu kartu poptávky zastupuje a nese totéž (zadání #1198, princip jako `QuestionContent::replacesHandoff()`).
 * Provedení (#1198) rozhoduje podle stavu termínů zakázky, ne podle textu (ADR 0041):
 * - termín čekající na řemeslníka čekající kartu poptávky stáhne, řemeslník má k poptávce jen kartu termínu;
 * - termín, který Bára rovnou domluvila, má kartou poptávky oznámení z podržení se zakázkou (#1794); čekající kartu
 *   poptávky stáhne stejně jako termín čekající na řemeslníka (domluvený termín, jehož čas navrhl parťák,
 *   {@see Proposer::Assistant}). Termín domluvený řemeslníkem kartu nechá. Oznámení z podržení samo kartou poptávky
 *   není: nestahuje se ani nepočítá do pořadí;
 * - zakázka s termínem, který drží čas ({@see AppointmentState::occupiesTime()}), novou kartu nedostane, o termínu
 *   řemeslník rozhoduje nebo rozhodl;
 * - když termín zanikne (vyprší, zákazník ho zruší, řemeslník ho odmítne nebo uvolní, prohraje srážku), další tah
 *   zákazníka kartu založí znovu, s dalším pořadím v klíči: poptávka je dál otevřená, odpadl jen čas; stažená karta se
 *   nevrací.
 * - když termín stáhne za zákazníka sám tenhle tah (`withdraw_held_time`, {@see WithdrawnInTurn}), kartu v tomtéž tahu
 *   nezaloží: řemeslník dostane jen jednu větu o stažení (rozhodnutí orchestrátora z 21. 11. 2026 k review #1266, S2:
 *   „žádná druhá karta“ platí doslova). Co s poptávkou dál, posoudí další tahy.
 *
 * Volá ji `CustomerMode::finish()` na každém konci tahu u modelu, i před zálohou a vynucenou odpovědí, a
 * `CustomerMode::afterFallback()` u zálohy mimo něj (pojistka kol, opakovaný pád, nenastartovaný tah, neobnovitelný
 * záznam, zmizelé vstupy); dvojí volání je idempotentní. Jen poslední pojistku po selhání zálohy (`lastResort`) dožene
 * další tah zákazníka. Stažení i karta nesou tah (klíč, `turn_id`), takže je Hlídač nebere jako podnět zvenku (stráž
 * `customer_step`, #1200).
 *
 * TODO(#1019): režim telefon zakládá poptávku stejně, kartu dostane odsud, až bude registrovaný.
 */
final readonly class TurnEnquiryCards
{
    private const string KEY = 'enquiry-card:';

    public function __construct(private CustomerJobs $jobs, private Proposals $proposals, private TurnSubjects $subjects, private WithdrawnInTurn $withdrawn) {}

    /** Klíč `$generation`-té karty poptávky zakázky `$jobId` (od nuly; další jen po stažené). */
    public static function key(string $jobId, int $generation = 0): string
    {
        $key = self::KEY.strtolower($jobId);

        return $generation === 0 ? $key : "{$key}:{$generation}";
    }

    /** Nadpis karty pro oznámení na telefonu; název zakázky je od zákazníka přes model, už očištěný při založení. */
    public static function heading(string $title): string
    {
        $title = trim($title);

        return $title === '' ? 'Nová poptávka.' : "Nová poptávka: {$title}";
    }

    /** Stáhne karty poptávek zákazníka tahu, které zastoupila karta termínu, a založí chybějící. */
    public function settle(AssistantTurn $turn): void
    {
        $actor = Actor::assistant($turn->companyId);
        $withdrawn = array_map(fn (Appointment $appointment) => strtolower($appointment->job_id), $this->withdrawn->of($turn));
        [$replaced, $missing] = CompanyContext::run($turn->companyId, fn () => $this->plan($turn, $withdrawn));
        foreach ($replaced as $card) {
            // Řemeslník kartu mohl mezitím vyřídit: odmítnuté stažení nic nemění.
            $this->proposals->withdraw($actor, $card->id, TurnKey::ofTurn($turn->id)."enquiry-card-withdraw:{$card->id}");
        }
        $subject = $this->subjects->proposalSubjectOf($turn);
        foreach ($missing as [$job, $generation]) {
            $key = self::key($job->id, $generation);
            $result = $this->proposals->raise($actor, new RaiseProposal(
                type: NoticeType::NAME,
                subjectType: $subject->type,
                subjectId: $subject->id,
                payload: ['text' => self::heading($job->title), NoticeType::JOB => $job->id],
                idempotencyKey: $key,
                turnId: $turn->id,
                agentVersion: $turn->agentVersion,
                about: About::noArea()->waiting(),
            ));
            RaisedProposal::require($result, "Kartu poptávky ({$key})");
        }
    }

    /**
     * Co udělat: čekající karty, jejichž zakázka má termín čekající na řemeslníka nebo termín, který parťák rovnou
     * domluvil, a poptávky bez živé karty
     * (čekající nebo vyřízené) a bez termínu, který drží čas, s pořadím nové karty. Zakázka, jejíž termín tenhle tah
     * stáhl za zákazníka (`$withdrawn`), novou kartu v tomtéž tahu nedostane: řemeslník má jen jednu větu (#1210).
     *
     * @param  list<string>  $withdrawn  zakázky termínů, které tah stáhl
     * @return array{list<Proposal>, list<array{Job, int}>}
     */
    private function plan(AssistantTurn $turn, array $withdrawn): array
    {
        $jobs = $this->enquiries($turn);
        if ($jobs === []) {
            return [[], []];
        }
        $cards = $this->cards($jobs);
        /** @var array<string, list<AppointmentState>> $states stavy termínů podle zakázky */
        $states = [];
        /** @var array<string, true> $agreedByAssistant zakázky s termínem, který parťák rovnou domluvil */
        $agreedByAssistant = [];
        foreach (Appointment::query()->whereIn('job_id', array_map(fn (Job $job) => $job->id, $jobs))->get(['job_id', 'state', 'proposed_by']) as $appointment) {
            $states[$appointment->job_id][] = $appointment->state;
            if ($appointment->state === AppointmentState::Agreed && $appointment->proposed_by === Proposer::Assistant) {
                $agreedByAssistant[$appointment->job_id] = true;
            }
        }
        $replaced = [];
        $missing = [];
        foreach ($jobs as $job) {
            $own = $cards[$job->id] ?? [];
            $jobStates = $states[$job->id] ?? [];
            $holdsTime = array_filter($jobStates, fn (AppointmentState $state) => $state->occupiesTime()) !== [];
            if (in_array(AppointmentState::AwaitingTradesman, $jobStates, true) || isset($agreedByAssistant[$job->id])) {
                $replaced = [...$replaced, ...array_filter($own, fn (Proposal $card) => $card->status === ProposalStatus::Pending)];
            }
            // Karta starší než {@see Listing::NOTICE_DAYS} dní už z aplikace zestárla: další zpráva zákazníka založí novou.
            $live = array_filter($own, fn (Proposal $card) => $card->status !== ProposalStatus::Withdrawn && $card->created_at >= Listing::freshSince());
            if ($live === [] && ! $holdsTime && ! in_array(strtolower($job->id), $withdrawn, true)) {
                $missing[] = [$job, count($own)];
            }
        }

        return [$replaced, $missing];
    }

    /**
     * Poptávky z rozhovoru, které tah zákazníka vidí, od nejstarší.
     * TODO(#1019): zakázky se čtou podruhé podle ID z `CustomerJobs::open()`, co tah vidí, zná jen `CustomerJobs`;
     * až ho režim telefon rozšíří, ať vrací i modely.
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
     * Karty poptávky zakázek v jakémkoli stavu, podle ID zakázky a od nejstarší; jen s klíčem `enquiry-card:`, oznámení
     * z podržení se zakázkou (#1794) kartou poptávky není.
     *
     * @param  list<Job>  $jobs
     * @return array<string, list<Proposal>>
     */
    private function cards(array $jobs): array
    {
        $cards = [];
        $query = Proposal::query()->where('type', NoticeType::NAME)->whereIn('payload->'.NoticeType::JOB, array_map(fn (Job $job) => $job->id, $jobs));
        foreach ($query->orderBy('created_at')->orderBy('id')->get() as $card) {
            $jobId = $card->payload[NoticeType::JOB] ?? null;
            if (is_string($jobId) && str_starts_with($card->idempotency_key, self::KEY)) {
                $cards[strtolower($jobId)][] = $card;
            }
        }

        return $cards;
    }
}
