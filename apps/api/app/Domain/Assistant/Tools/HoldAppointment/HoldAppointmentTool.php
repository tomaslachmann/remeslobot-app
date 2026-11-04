<?php

namespace App\Domain\Assistant\Tools\HoldAppointment;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Appointments\Booking\OfferedTimes;
use App\Domain\Appointments\Kinds\AppointmentKinds;
use App\Domain\Appointments\Limits\AssistantSurveysOnly\AssistantSurveysOnly;
use App\Domain\Appointments\Parties\Parties;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Jobs\Actions\OpenEnquiry;
use App\Domain\Jobs\Job;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Question\Contents\AppointmentRequest\RequestContent;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use Illuminate\Support\Str;
use LogicException;

/**
 * Podržení termínu `hold_appointment(kind, parts, job_id, title)` v rozhovoru se zákazníkem
 * (#345, rozhodnutí manažera G1, G2 a G5): jeden nástroj pro každý druh termínu z registru druhů,
 * jádro se podle druhu nevětví (co parťák smí, říká modul druhu a pevná hranice).
 *
 * - Bez povolení oblasti se čas podrží hned jako termín čekající na řemeslníka s lhůtou z #27
 *   a řemeslník dostane jedinou otázku (potvrdit / jiný čas / odmítnout, {@see RequestContent}),
 *   žádný návrh „smím podržet?“. Nabízí se jen čas po lhůtě ({@see OfferedTimes}).
 * - S povolením oblasti je termín rovnou domluvený a řemeslník dostane zprávu („proveď a oznam“).
 *   Kryje-li se s jiným čekajícím termínem, čeká a srážku rozhodne řemeslník otázkou srážky.
 * - Nepatří-li žádost k otevřené zakázce zákazníka (`job_id` null), založí poptávku zákazníka tahu
 *   ({@see OpenEnquiry}); název je z argumentu, zákazník a subjekt vždy z tahu ({@see HoldScene}).
 *   Poptávka a termín jsou dva agregáty, tedy dvě akce za sebou (ADR 0038); dřív, než poptávka
 *   vznikne, nástroj čas ověří stejnou kontrolou jako akce, aby nezůstala poptávka bez termínu.
 *
 * Srážky a čas, který podržet nejde: nástroj vrátí modelu fakta s volnými časy po lhůtě
 * ({@see AlternativeSlots}) a model je zákazníkovi nabídne; žádná nová pravidla (#345).
 *
 * TODO(#217): případ v eval sadě (trajektorie volání `hold_appointment`), až runner trajektorie umí.
 * TODO(#214): termín, který domluví parťák, zákazník zatím dostane jen přes předání řemeslníkovi.
 */
final readonly class HoldAppointmentTool implements TurnTool
{
    public const string NAME = 'hold_appointment';

    /** Odmítnutí času, ke kterým model dostane volné časy, které nabídnout jde. */
    private const array TIME_REFUSALS = ['before_hold_deadline', 'time_not_free', 'time_taken', 'invalid_length', 'invalid_times'];

    public function __construct(
        private TurnQuestion $question,
        private AppointmentKinds $kinds,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $time = '{"type":"string","description":"ISO 8601 s posunem, např. 2026-11-10T09:00:00+01:00."}';
        $schema = '{"type":"object","additionalProperties":false,"required":["kind","parts","job_id","title"],"properties":{'
            .'"kind":{"type":"string","enum":'.json_encode($this->kinds->names(), JSON_THROW_ON_ERROR).',"description":"Druh termínu."},'
            .'"parts":{"type":"array","description":"Části termínu po sobě; zaměření má jednu.","items":{"type":"object","additionalProperties":false,"required":["starts_at","ends_at"],"properties":{"starts_at":'.$time.',"ends_at":'.$time.'}}},'
            .'"job_id":{"type":["string","null"],"description":"ID otevřené zakázky zákazníka z open_jobs, ke které žádost patří; null = nová poptávka."},'
            .'"title":{"type":["string","null"],"description":"Krátký název nové poptávky (co zákazník chce); u otevřené zakázky null."}'
            .'}}';

        return new Tool(self::NAME, 'Podrží zákazníkovi termín z kalendáře. Řemeslník ho potvrdí, nebo je rovnou domluvený, když to výsledek řekne.', $schema, strict: true);
    }

    public function riskType(): string
    {
        return HoldAppointment::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        $jobId = $call->input['job_id'] ?? null;

        return CompanyContext::run($turn->companyId, fn () => is_string($jobId) && Str::isUuid($jobId)
            ? (Job::query()->find($jobId)->customer_person_id ?? RoomCustomer::of($turn->subjectId))
            : RoomCustomer::of($turn->subjectId));
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Customer, AssistantMode::Phone];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $request = HoldRequest::of($call->input);
        if (is_string($request)) {
            return ToolOutcome::error($request);
        }
        $scene = CompanyContext::run($run->turn->companyId, fn () => HoldScene::of($run->turn, $request));
        if (is_string($scene)) {
            return ToolOutcome::error($scene);
        }
        $jobId = $scene->jobId;
        if ($jobId === null) {
            $refused = $this->refusalBeforeEnquiry($run, $scene, $request);
            if ($refused !== null) {
                return $refused;
            }
            $enquiry = app(Actions::class)->run($run->actor(), new OpenEnquiry($scene->customerId, (string) $request->title, $scene->sourceChannel), TurnKey::enquiry($run->idempotencyKey));
            if (! $enquiry->ok()) {
                return ToolOutcome::fromAction($enquiry, "Poptávku nešlo založit, nic se nepodrželo: {$enquiry->reason}");
            }
            $jobId = $enquiry->data['job_id'] ?? null;
            if (! is_string($jobId)) {
                throw new LogicException('Poptávka nevrátila ID zakázky.');
            }
        }
        $hold = app(Actions::class)->run($run->actor(), new HoldAppointment($jobId, $scene->workerUserId, $request->kind, $request->parts), $run->idempotencyKey);

        return $hold->ok()
            ? $this->held($call, $run, $hold, $scene, $request, $scene->jobId === null ? $jobId : null)
            : $this->refused($run, $hold->reason ?? '', $hold->rejectionCode('rejected'), $scene, $request, $hold);
    }

    /**
     * Odmítne podržení dřív, než k němu vznikne poptávka (G5): stejnou pevnou hranicí a kontrolou
     * času jako akce sama. Po založení poptávky rozhoduje už jen akce.
     */
    private function refusalBeforeEnquiry(ToolRun $run, HoldScene $scene, HoldRequest $request): ?ToolOutcome
    {
        $limit = app(AssistantSurveysOnly::class)->refusal($run->actor(), $request->kind);
        if ($limit !== null) {
            return ToolOutcome::error("Termín se nepodržel: {$limit}");
        }
        try {
            CompanyContext::run($run->turn->companyId, fn () => app(OfferedTimes::class)->check(app(Parties::class)->of($run->actor()), $scene->workerUserId, $request->kind, $request->parts));
        } catch (Rejection $rejection) {
            return $this->refused($run, $rejection->getMessage(), $rejection->reasonCode, $scene, $request);
        }

        return null;
    }

    private function refused(ToolRun $run, string $reason, string $code, HoldScene $scene, HoldRequest $request, ?Result $hold = null): ToolOutcome
    {
        $slots = in_array($code, self::TIME_REFUSALS, true) ? $this->freeSlots($run, $scene, $request) : [];

        return new ToolOutcome(HoldTexts::refused($reason, $slots), true, $hold?->invocationId);
    }

    private function held(ToolCall $call, ToolRun $run, Result $hold, HoldScene $scene, HoldRequest $request, ?string $enquiryJobId): ToolOutcome
    {
        $collides = HoldTexts::collides($hold);
        $text = HoldTexts::held($hold, $enquiryJobId, $collides ? $this->freeSlots($run, $scene, $request) : []);
        $notice = CompanyContext::run($run->turn->companyId, fn () => HoldTexts::notice($hold, $request->parts[0]->start, Company::current()->timezone));
        if ($hold->data['state'] !== AppointmentState::AwaitingTradesman->value || $collides) {
            return new ToolOutcome($text, false, $hold->invocationId, notice: $notice);
        }
        // Jediná otázka řemeslníkovi k podrženému termínu (G1); u srážky se ptá otázka srážky.
        $content = ['kind' => RequestContent::NAME, 'appointment_id' => $hold->data['appointment_id'], 'version' => $hold->data['version']];
        $asked = $this->question->ask($call, $run, $content, $text, TurnKey::question($run->idempotencyKey));

        return new ToolOutcome($asked->isError ? "{$text}\n{$asked->text}" : $text, false, $hold->invocationId, $asked->proposalId, $notice);
    }

    /** @return list<TimeRange> */
    private function freeSlots(ToolRun $run, HoldScene $scene, HoldRequest $request): array
    {
        return CompanyContext::run($run->turn->companyId, fn () => app(AlternativeSlots::class)->of($scene->workerUserId, $request->kind, $request->parts[0]));
    }
}
