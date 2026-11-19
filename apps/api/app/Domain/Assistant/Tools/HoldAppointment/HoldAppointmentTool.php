<?php

namespace App\Domain\Assistant\Tools\HoldAppointment;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Appointments\Booking\OfferedTimes;
use App\Domain\Appointments\Kinds\AppointmentKinds;
use App\Domain\Appointments\Parties\Parties;
use App\Domain\Appointments\Questions\CollisionQuestions;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\EnquiryOfTurn\EnquiryOfTurn;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\OpensEnquiry;
use App\Domain\Assistant\Tools\ReachDetails;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Jobs\Actions\OpenEnquiry;
use App\Domain\Jobs\Job;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Question\Contents\AppointmentRequest\RequestContent;
use App\Support\Tenancy\CompanyContext;
use LogicException;

/**
 * Podržení termínu `hold_appointment(kind, parts, job_id, title)` v rozhovoru se zákazníkem
 * (#345, rozhodnutí manažera G1, G2 a G5): jeden nástroj pro každý druh termínu z registru druhů,
 * jádro se podle druhu nevětví. Zaměření i práci lze podržet podle kontextu a kalendáře (#444).
 *
 * - Bez povolení oblasti se čas podrží hned jako termín čekající na řemeslníka s lhůtou z #27
 *   a řemeslník dostane jedinou otázku (potvrdit / jiný čas / odmítnout, {@see RequestContent}),
 *   žádný návrh „smím podržet?“. Nabízí se jen čas po lhůtě ({@see OfferedTimes}).
 * - S povolením oblasti je termín rovnou domluvený a řemeslník dostane zprávu („proveď a oznam“).
 * - Kryje-li se s jiným čekajícím termínem, čeká a řemeslník dostane jedinou otázku, otázku srážky
 *   ({@see CollisionQuestions}, s povolením navíc zprávu); ta nahrazuje předání tahu (rozhodnutí
 *   k PR #401, srážka termínu v tahu zákazníka).
 * - `job_id` null: zakázku určí sdílené místo poptávky ({@see HoldScene}, #1188). Má-li zákazník jednu
 *   otevřenou zakázku, termín patří k ní; nemá-li žádnou, založí poptávku zákazníka tahu ({@see OpenEnquiry}).
 *   Název je z argumentu, zákazník a subjekt vždy z tahu. Jinou práci téhož zákazníka zakládá jen
 *   `create_enquiry` se `separate_job`, podržení s jejím `job_id`. Když zakázku vybral kód, výsledek
 *   (podržený i odmítnutý) nese její `job_id` a název, aby model poznal, u které práce termín je (review #1206, S1).
 *   Poptávka a termín jsou dva agregáty, tedy dvě akce za sebou (ADR 0038); dřív, než poptávka
 *   vznikne, nástroj čas ověří stejnou kontrolou jako akce, aby nezůstala poptávka bez termínu.
 *
 * Obnovené volání (stejný klíč) kontroly před akcemi neopakuje: akce, které už proběhly, vrátí
 * původní výsledek ({@see Actions::completed()}) a otázka i zpráva řemeslníkovi mají vlastní klíče
 * (review #401, B1). Když podržení po založení poptávky odmítne souběh, který kontrola předem
 * nezná (`time_taken`), poptávka zůstane: poptávka a termín jsou dva agregáty a dvě akce (ADR 0038),
 * takže založenou poptávku nejde vrátit spolu s termínem a zavřít ji by znamenalo vymyslet jí stav
 * a důvod. Řemeslník ji uvidí v předání tahu (žádná otázka ho nenahradila). Model dostane
 * `new_enquiry_job_id`, takže další pokus v tahu ji použije místo druhé poptávky.
 * Obnovené volání, které poptávku už založilo, ji dostane ze sdíleného místa zpět, ne jako otevřenou zakázku.
 *
 * Srážky a čas, který podržet nejde: nástroj vrátí modelu fakta s volnými časy po lhůtě
 * ({@see AlternativeSlots}) a model je zákazníkovi nabídne; žádná nová pravidla (#345).
 *
 * Domluvený termín zákazníkovi řekne Bára v odpovědi tvrzením `appointment` (#628); dokud čeká na
 * řemeslníka, tvrzení oporu nedá a Bára zákazníkovi řekne, že to ověří. Že mu termín drží a ozve se, až ho
 * řemeslník potvrdí, dokládá kontrole podklad `reached_tradesman` s fakty podržení ({@see self::reachDetails()}, #1179).
 * Volná okna a časy z `list_free_slots` řekne zákazníkovi tvrzením `free_window` (#711).
 * Termín, který potvrdí řemeslník z karty, zákazníkovi potvrdí šablona (konzument
 * `appointments.customer_confirmations`, #673); řekne jen začátek, délku práce zákazník říct nemusel.
 */
final readonly class HoldAppointmentTool implements OpensEnquiry, ReachDetails
{
    public const string NAME = 'hold_appointment';

    /** Událost u řemeslníka pro kontrolu odpovědi (#745): termín čeká, domluvený dokládá tvrzení `appointment`. */
    public const string REACHED = 'appointment_awaiting_tradesman';

    /**
     * Co podržení čekající na řemeslníka dokládá navíc (#1179): čas je zákazníkovi podržený, čeká na potvrzení
     * řemeslníka a potvrzení dostane zákazník zvlášť (šablona konzumentu `appointments.customer_confirmations`, #673).
     * K tomu `parts`, na kdy termín drží ({@see self::awaiting()}).
     * TODO(#793): když zákazník mezitím napíše, potvrzení se stáhne a zákazník se ho zatím nedozví.
     */
    private const array REACH_DETAILS = ['held_for' => 'customer', 'awaiting' => 'tradesman_confirmation', 'on_confirmation' => 'customer_notified'];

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
        $time = ['type' => 'string', 'description' => 'ISO 8601 s posunem, např. 2026-11-10T09:00:00+01:00.'];
        $schema = StrictSchema::object([
            'kind' => ['type' => 'string', 'enum' => $this->kinds->names(), 'description' => 'Druh termínu.'],
            'parts' => ['type' => 'array', 'description' => 'Části termínu po sobě; zaměření má jednu.', 'items' => StrictSchema::object(['starts_at' => $time, 'ends_at' => $time])],
            'job_id' => ['type' => ['string', 'null'], 'description' => 'ID otevřené zakázky zákazníka, ke které žádost patří (z list_open_jobs, z new_enquiry_job_id tohoto nástroje v tahu nebo z výsledku create_enquiry). Nutné, jen když jich zákazník má víc. null: s jednou otevřenou zakázkou termín patří k ní, bez otevřené zakázky založí novou poptávku. Jinou práci založ nejdřív přes create_enquiry se separate_job.'],
            'title' => ['type' => ['string', 'null'], 'description' => 'Krátký název práce pro novou poptávku, když zákazník žádnou otevřenou zakázku nemá; jinak null.'],
        ]);

        return new Tool(self::NAME, 'Podrží zákazníkovi zaměření nebo práci ve volném čase z list_free_slots, který si sám vybral nebo přesně řekl. Výsledek řekne, zda čeká na potvrzení řemeslníka, nebo je domluvený.', json_encode($schema, StrictSchema::JSON_FLAGS), strict: true);
    }

    public function riskType(): string
    {
        return HoldAppointment::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return JobPerson::of($call, $turn);
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    /** Poptávka, kterou volání založí před svou akcí, má klíč odvozený z klíče volání. */
    public function enquiryKey(string $callKey): string
    {
        return TurnKey::enquiry($callKey);
    }

    public function modes(): array
    {
        return [AssistantMode::Customer, AssistantMode::Phone];
    }

    public function reachDetails(string $event, AssistantTurn $turn, array $results): array
    {
        if ($event !== self::REACHED) {
            return [];
        }
        $awaiting = CompanyContext::run($turn->companyId, fn () => self::awaiting($results));

        return $awaiting === null ? self::REACH_DETAILS : [...self::REACH_DETAILS, 'parts' => $awaiting['parts']];
    }

    /**
     * Termín, který podržení v tahu doopravdy podrželo (výsledek příkazu, nejnovější první) a který dál čeká na
     * řemeslníka, jak ho zná kód (#1179): den a hodina podrženého času. Jinak `null`: termín, který řemeslník
     * mezitím potvrdil nebo který skončil, podržený už není.
     *
     * @param  list<Result>  $results
     * @return array{id: string, state: string, parts: list<array{starts_at: string, ends_at: string}>}|null
     */
    private static function awaiting(array $results): ?array
    {
        foreach (array_reverse($results) as $result) {
            $id = $result->data['appointment_id'] ?? null;
            $appointment = is_string($id) ? Appointment::query()->find($id) : null;
            if ($appointment?->state === AppointmentState::AwaitingTradesman) {
                return $appointment->facts(Company::current()->timezone);
            }
        }

        return null;
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $request = HoldRequest::of($call->input);
        if (is_string($request)) {
            return ToolOutcome::error($request);
        }
        $actions = app(Actions::class);
        $earlier = $actions->completed($run->actor(), HoldAppointment::class, $run->idempotencyKey);
        if ($earlier !== null) {
            // Obnovené volání (review #401, B1): podržení už proběhlo a kontroly před ním by narazily
            // na ně samo (vlastní čas, posunutá lhůta). Původní výsledek; chybějící otázku i zprávu
            // řemeslníkovi doplní jejich klíče.
            return $this->held($call, $run, $earlier, $request, self::jobOf(EnquiryOfTurn::openedEarlier($run, $this->enquiryKey($run->idempotencyKey))));
        }
        $chosen = EnquiryOfTurn::of($run, $this->enquiryKey($run->idempotencyKey), $request->jobId);
        $scene = is_string($chosen) ? $chosen : HoldScene::of($run, $chosen);
        if (is_string($scene)) {
            return ToolOutcome::error($scene);
        }
        $jobId = $scene->enquiry->jobId;
        if ($jobId === null) {
            // Poptávku, kterou volání už založilo, kontrola před ní neopakuje (B1).
            $enquiry = $scene->enquiry->opened ?? $this->openEnquiry($run, $scene, $request);
            if ($enquiry instanceof ToolOutcome) {
                return $enquiry;
            }
            $jobId = self::jobOf($enquiry) ?? throw new LogicException('Poptávka nevrátila ID zakázky.');
        }
        $hold = $actions->run($run->actor(), new HoldAppointment($jobId, $scene->workerUserId, $request->kind, $request->parts), $run->idempotencyKey);
        $enquiryJobId = $scene->enquiry->jobId === null ? $jobId : null;

        return $hold->ok()
            ? $this->held($call, $run, $hold, $request, $enquiryJobId)
            : $this->refused($run, $hold->reason ?? '', $hold->rejectionCode('rejected'), $scene, $request, $hold, $enquiryJobId);
    }

    /**
     * Založí poptávku zákazníka tahu, nebo vrátí, proč se nepodrží (G5): dřív, než poptávka vznikne,
     * stejnou kontrolou času jako akce sama. Po založení rozhoduje už jen akce.
     */
    private function openEnquiry(ToolRun $run, HoldScene $scene, HoldRequest $request): Result|ToolOutcome
    {
        if ($request->title === null) {
            return ToolOutcome::error(HoldRequest::NO_TITLE);
        }
        try {
            CompanyContext::run($run->turn->companyId, function () use ($run, $scene, $request): void {
                $party = app(Parties::class)->of($run->actor());
                $offered = app(OfferedTimes::class);
                $offered->check($party, $scene->workerUserId, $request->kind, $request->parts, offeredTo: $scene->enquiry->customerId, awaitsConfirmation: $offered->awaitsConfirmation($party, $run->actor()));
            });
        } catch (Rejection $rejection) {
            return $this->refused($run, $rejection->getMessage(), $rejection->reasonCode, $scene, $request);
        }
        $enquiry = $scene->enquiry->open($run, $request->title, $this->enquiryKey($run->idempotencyKey));

        return $enquiry->ok() ? $enquiry : ToolOutcome::fromAction($enquiry, "Poptávku nešlo založit, nic se nepodrželo: {$enquiry->reason}");
    }

    /**
     * Zakázka, ke které podržení `$jobId` pověsilo sdílené místo poptávky, ne model (review #1206, S1): model
     * poslal `job_id` null a poptávka nevznikla, takže je to jediná otevřená zakázka zákazníka. Výsledek ji nese,
     * aby model poznal, u které práce termín je. Rozhoduje se podle struktury volání, ne podle názvu (ADR 0041).
     * Čte ve firmě tahu.
     *
     * @return ?array{id: string, title: string, status: string, has_address: bool}
     */
    private static function pickedJob(HoldRequest $request, ?string $jobId, ?string $enquiryJobId): ?array
    {
        $job = $request->jobId === null && $enquiryJobId === null && $jobId !== null ? Job::query()->find($jobId) : null;

        return $job === null ? null : CustomerJobs::facts($job);
    }

    private static function jobOf(?Result $enquiry): ?string
    {
        $jobId = $enquiry?->data['job_id'] ?? null;

        return is_string($jobId) ? $jobId : null;
    }

    private function refused(ToolRun $run, string $reason, string $code, HoldScene $scene, HoldRequest $request, ?Result $hold = null, ?string $enquiryJobId = null): ToolOutcome
    {
        [$slots, $timezone, $picked] = CompanyContext::run($run->turn->companyId, fn () => [
            in_array($code, self::TIME_REFUSALS, true) ? app(AlternativeSlots::class)->of($scene->workerUserId, $request->kind, $request->parts[0]) : [],
            Company::current()->timezone,
            self::pickedJob($request, $scene->enquiry->jobId, $enquiryJobId),
        ]);

        return new ToolOutcome(HoldTexts::refused($reason, $slots, $timezone, $enquiryJobId, $picked), true, $hold?->invocationId);
    }

    /**
     * Podržení, které prošlo (i obnovené): texty ze stavu termínu. Čeká-li na řemeslníka, dostane
     * řemeslník jedinou otázku (G1): otázku k podržení, nebo u srážky otázku srážky, kterou založí
     * konzument logu; tu výsledek nese jako otázku zajištěnou mimo tah, aby tah nepřidal předání
     * (rozhodnutí k PR #401, srážka termínu v tahu zákazníka).
     */
    private function held(ToolCall $call, ToolRun $run, Result $hold, HoldRequest $request, ?string $enquiryJobId): ToolOutcome
    {
        $kept = HoldTexts::collidesWith($hold);
        [$slots, $collision, $notice, $timezone, $picked] = CompanyContext::run($run->turn->companyId, function () use ($hold, $kept, $request, $enquiryJobId, $run): array {
            $timezone = Company::current()->timezone;
            $appointment = Appointment::query()->whereKey($hold->data['appointment_id'] ?? null)->firstOrFail();

            return [
                $kept === null ? [] : app(AlternativeSlots::class)->for($appointment),
                $kept === null ? null : app(CollisionQuestions::class)->kind($kept),
                HoldTexts::notice($hold, $request->parts[0]->start, $timezone, $enquiryJobId, app(AssistantPersonas::class)->of($run->turn->companyId)),
                $timezone,
                self::pickedJob($request, $appointment->job_id, $enquiryJobId),
            ];
        });
        $text = HoldTexts::held($hold, $enquiryJobId, $slots, $timezone, $picked);
        $awaiting = $hold->data['state'] === AppointmentState::AwaitingTradesman->value;
        if (! $awaiting || $collision !== null) {
            return new ToolOutcome($text, false, $hold->invocationId, notice: $notice, pendingQuestion: $collision, reachedTradesman: $awaiting ? self::REACHED : null);
        }
        $content = ['kind' => RequestContent::NAME, 'appointment_id' => $hold->data['appointment_id'], 'version' => $hold->data['version']];
        $asked = $this->question->ask($call, $run, $content, $text, TurnKey::question($run->idempotencyKey));

        return new ToolOutcome($asked->isError ? "{$text}\n{$asked->text}" : $text, false, $hold->invocationId, $asked->proposalId, $notice, reachedTradesman: $asked->isError ? null : self::REACHED);
    }
}
