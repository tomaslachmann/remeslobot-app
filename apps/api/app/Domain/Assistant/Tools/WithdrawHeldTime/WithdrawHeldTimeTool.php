<?php

namespace App\Domain\Assistant\Tools\WithdrawHeldTime;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Actions\ReleaseAppointment;
use App\Domain\Appointments\Actions\WithdrawHeldTime;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Consumers\StaleQuestions;
use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Events\AppointmentReleased;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Customer\EnquiryCard\TurnEnquiryCards;
use App\Domain\Assistant\Outcome\ToolNotice;
use App\Domain\Assistant\Tools\AppointmentFacts\AppointmentFacts;
use App\Domain\Assistant\Tools\CreateAppointment\EndedReachDetails;
use App\Domain\Assistant\Tools\CustomerAppointments;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ReachDetails;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnNotice;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use Carbon\CarbonImmutable;
use Closure;
use LogicException;

/**
 * Zákazník odvolá svůj podržený termín („tak už nic“) v rozhovoru `withdraw_held_time(starts_at, job_id)` (#1210, zakladatel
 * 18. 11. 2026: „Bára uvolní a řekne to (Recommended)“: „Termín sama uvolní, kartu stáhne a řemeslníkovi to řekne jednou
 * větou. Je to přání zákazníka o jeho vlastním termínu, nic neslibuje.“). Jestli zákazník odvolal, posoudí model
 * (ADR 0041, žádný slovník). Kód hlídá hranici: termín zákazníka místnosti tahu ({@see CustomerAppointments}), který čeká
 * na řemeslníka a začíná v `starts_at`, s `job_id` jen u té otevřené zakázky zákazníka ({@see CustomerJobs::openId()}). Víc
 * takových termínů se nehádá: Bára pošle `job_id`, a když ani to nerozhodne, předá věc řemeslníkovi (rozhodnutí
 * orchestrátora z 21. 11. 2026 k review #1266, S1). Stáhne ho akce {@see WithdrawHeldTime} ve verzi, kterou nástroj ověřil, stejným
 * přechodem jako zákazník přes odkaz ({@see EndReason::Withdrawn}). Domluvený termín nezruší: ruší se podle dosavadních
 * pravidel, Bára ho předá řemeslníkovi. Zákazníka ani místnost argument neurčuje.
 *
 * Kartu termínu (otázku k podržení i návrh řešení srážky) stáhne konzument {@see StaleQuestions} z události uvolnění, stejně jako po
 * stažení přes odkaz. Řemeslník dostane jedinou větu {@see TurnNotice} nad termínem, se stejným textem jako po stažení
 * přes odkaz ({@see AppointmentReleased::noticeText()}): krok parťáka ve složce větu o změně od zákazníka nemá, takže
 * druhou nedá myšlení ani pojistka kódem (#231), a s povolením oblasti ji „proveď a oznam“ vezme pod týmž klíčem. Žádná otázka ani předání (#1181).
 * Kartu poptávky zakázce staženého termínu konec téhož tahu nezaloží ({@see TurnEnquiryCards}, {@see WithdrawnInTurn}).
 * Kontrola odpovědi dostane podklad {@see self::REACHED} s časem staženého termínu ({@see self::reachDetails()}).
 *
 * Obnovené volání vezme hotové stažení ({@see Actions::completed()}): kontrola před akcí by na uvolněný termín už
 * nenarazila. Jen režim zákazník (#707, `ToolModeSidesTest`); TODO(#1019) telefon.
 *
 * TODO(#746): eval sada neumí výchozí stav s termínem čekajícím na řemeslníka (`fixtures.appointments` zakládá jen
 * domluvené termíny); chybí případ „zákazník odvolá podržený termín“ i „zákazník jen váhá“. Texty: {@see WithdrawHeldTimeTexts}.
 */
final readonly class WithdrawHeldTimeTool implements ReachDetails
{
    public const string NAME = 'withdraw_held_time';

    /** Událost u řemeslníka pro kontrolu odpovědi (#745): žádost zákazníka se stáhla a řemeslník o tom dostal větu. */
    public const string REACHED = 'held_time_withdrawn';

    public function __construct(
        private Actions $actions,
        private TurnNotice $notice,
        private CustomerAppointments $appointments,
        private CustomerJobs $jobs,
        private WithdrawnInTurn $withdrawnInTurn,
        private AppointmentFacts $facts,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $schema = StrictSchema::object([
            'starts_at' => ['type' => 'string', 'description' => WithdrawHeldTimeTexts::STARTS_AT],
            'job_id' => ['type' => ['string', 'null'], 'description' => WithdrawHeldTimeTexts::JOB_ID],
        ]);

        return new Tool(self::NAME, WithdrawHeldTimeTexts::DESCRIPTION, json_encode($schema, StrictSchema::JSON_FLAGS), strict: true);
    }

    public function riskType(): string
    {
        return WithdrawHeldTime::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return CompanyContext::run($turn->companyId, fn () => RoomCustomer::of($turn->subjectId));
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Customer];
    }

    /** Čas staženého termínu pro kontrolu odpovědi: den a hodina, které Bára zákazníkovi smí říct, že už nedrží. */
    public function reachDetails(string $event, AssistantTurn $turn, Closure $results): array
    {
        return $event === self::REACHED ? EndedReachDetails::of($turn, $results()) : [];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $done = $this->actions->completed($run->actor(), WithdrawHeldTime::class, $run->idempotencyKey);
        if ($done !== null) {
            return $this->withdrawn($call, $run, $done);
        }
        $start = IsoTimeRange::instant($call->input['starts_at'] ?? null);
        if ($start === null) {
            return ToolOutcome::error(WithdrawHeldTimeTexts::INVALID_TIME);
        }
        $jobId = $call->input['job_id'] ?? null;
        $person = CompanyContext::run($run->turn->companyId, fn () => RoomCustomer::of($run->turn->subjectId));
        $job = is_string($jobId) && $person !== null ? CompanyContext::run($run->turn->companyId, fn () => $this->jobs->openId($person, $jobId)) : null;
        if ($jobId !== null && $job === null) {
            return ToolOutcome::error(WithdrawHeldTimeTexts::NOT_OPEN_JOB);
        }
        $held = $this->appointments->allStartingAt($run->turn, $start, AppointmentState::AwaitingTradesman, $job);
        if (count($held) > 1) {
            return $this->ambiguous($run->turn, $held);
        }
        $elsewhere = $held === [] && $job !== null ? $this->appointments->allStartingAt($run->turn, $start, AppointmentState::AwaitingTradesman) : [];
        if ($elsewhere !== []) {
            return ToolOutcome::error(sprintf(WithdrawHeldTimeTexts::OTHER_JOB, $this->jobsOf($run->turn, $elsewhere)));
        }
        if ($held === []) {
            return $this->notHeld($run->turn, $start);
        }
        $result = $this->actions->run($run->actor(), new WithdrawHeldTime($held[0]->id, $held[0]->version), $run->idempotencyKey);

        return $result->ok() ? $this->withdrawn($call, $run, $result) : ToolOutcome::fromAction($result, "Nic se neuvolnilo: {$result->reason}");
    }

    /**
     * Víc čekajících termínů zákazníka v tom čase: u víc zakázek Bára dostane jejich `job_id` a názvy; u jedné zakázky
     * (vybrané přes `job_id`, nebo všechny u ní) zakázka nerozhodne a Bára předá věc řemeslníkovi. Nic se neprovedlo.
     *
     * @param  list<Appointment>  $held
     */
    private function ambiguous(AssistantTurn $turn, array $held): ToolOutcome
    {
        $jobIds = array_unique(array_map(fn (Appointment $appointment) => strtolower($appointment->job_id), $held));

        return ToolOutcome::error(count($jobIds) < 2 ? WithdrawHeldTimeTexts::UNCLEAR : sprintf(WithdrawHeldTimeTexts::AMBIGUOUS, $this->jobsOf($turn, $held)));
    }

    /**
     * Zakázky termínů `$appointments` jako `job_id` a název, v pořadí otevřených zakázek zákazníka (JSON pro model).
     *
     * @param  list<Appointment>  $appointments
     */
    private function jobsOf(AssistantTurn $turn, array $appointments): string
    {
        $jobIds = array_map(fn (Appointment $appointment) => strtolower($appointment->job_id), $appointments);
        $open = CompanyContext::run($turn->companyId, fn () => $this->jobs->open(RoomCustomer::of($turn->subjectId)));
        $jobs = array_values(array_map(fn (array $job) => ['job_id' => $job['id'], 'title' => $job['title']], array_filter($open, fn (array $job) => in_array(strtolower($job['id']), $jobIds, true))));

        return json_encode($jobs, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Na začátek `$start` nečeká žádná žádost zákazníka. Po pravdě podle toho, co v tom čase je: termín, který Bára
     * v tahu už stáhla, domluvený termín, nebo nabídka řemeslníka čekající na zákazníka (obojí předá řemeslníkovi);
     * jinak začátky čekajících termínů zákazníka, ať trefí ten, který odvolal. Všechno je výsledek s chybou: nic se
     * neprovedlo a s povolením oblasti by „proveď a oznam“ řemeslníkovi hlásil uvolnění, které nenastalo.
     */
    private function notHeld(AssistantTurn $turn, CarbonImmutable $start): ToolOutcome
    {
        $earlier = array_values(array_filter($this->withdrawnInTurn->of($turn), fn (Appointment $appointment) => CompanyContext::run($turn->companyId, fn () => $appointment->startsAt()->equalTo($start))));
        if ($earlier !== []) {
            return ToolOutcome::error(sprintf(WithdrawHeldTimeTexts::WITHDRAWN_IN_TURN, $earlier[0]->id));
        }
        foreach ([AppointmentState::Agreed->value => WithdrawHeldTimeTexts::AGREED, AppointmentState::AwaitingCustomer->value => WithdrawHeldTimeTexts::OFFERED] as $state => $text) {
            $found = $this->appointments->allStartingAt($turn, $start, AppointmentState::from($state));
            if ($found !== []) {
                return ToolOutcome::error(sprintf($text, $found[0]->id));
            }
        }
        $timezone = CompanyContext::run($turn->companyId, fn () => Company::current()->timezone);
        $starts = array_map(fn (CarbonImmutable $starts) => IsoTimeRange::instantIn($starts, $timezone), array_values($this->appointments->startsInState($turn, AppointmentState::AwaitingTradesman)));

        return ToolOutcome::error($starts === [] ? WithdrawHeldTimeTexts::NOT_HELD : WithdrawHeldTimeTexts::NOT_HELD.' '.sprintf(WithdrawHeldTimeTexts::HELD_TIMES, implode(', ', $starts)));
    }

    /** Stažené (i obnovené) volání: jedna věta řemeslníkovi nad termínem pod klíčem volání a fakta pro model. */
    private function withdrawn(ToolCall $call, ToolRun $run, Result $result): ToolOutcome
    {
        $id = $result->data['appointment_id'] ?? null;
        if (! is_string($id)) {
            throw new LogicException('Stažení termínu nevrátilo jeho ID.');
        }
        $text = (new AppointmentReleased)->noticeText(['reason' => EndReason::Withdrawn->value], null) ?? throw new LogicException('Stažená žádost nemá větu pro řemeslníka.');
        $proposalId = $this->notice->tell($call, $run, $text, 'Zprávu řemeslníkovi o stažené žádosti', About::areaOf(ReleaseAppointment::class), new SubjectRef(AppointmentSubject::NAME, $id));
        $original = CompanyContext::run($run->turn->companyId, fn (): ?string => Appointment::query()->find($id)?->replaces_appointment_id);
        $facts = json_encode([
            'appointment_id' => $id,
            'state' => $result->data['state'] ?? null,
            'parts' => $this->facts->of($run->turn, $id)['parts'],
            ...($original === null ? [] : ['original_appointment' => $this->facts->of($run->turn, $original)]),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $advice = $original === null ? WithdrawHeldTimeTexts::WITHDRAWN : WithdrawHeldTimeTexts::WITHDRAWN.' '.WithdrawHeldTimeTexts::ORIGINAL_STAYS;

        return new ToolOutcome(TurnNotice::saying($advice, $this->notice->heard($run, $proposalId), WithdrawHeldTimeTexts::TOLD)."\n".$facts, false, $result->invocationId, $proposalId, notice: new ToolNotice($text), reachedTradesman: self::REACHED);
    }
}
