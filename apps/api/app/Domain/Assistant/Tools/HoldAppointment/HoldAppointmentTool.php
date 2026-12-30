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
use App\Domain\Appointments\Booking\HoldDeadline;
use App\Domain\Appointments\Booking\OfferedTimes;
use App\Domain\Appointments\Kinds\AppointmentKinds;
use App\Domain\Appointments\Parties\Parties;
use App\Domain\Appointments\Travel\ReachableTimes;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Outcome\ToolCards;
use App\Domain\Assistant\Outcome\ToolNotice;
use App\Domain\Assistant\Subjects\Room\MootCards\MootCards;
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
use App\Domain\People\Person;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Question\Contents\AppointmentRequest\RequestContent;
use App\Domain\Proposals\Types\Question\Contents\CollisionResolution\CollisionResolutionContent;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use LogicException;

/**
 * Podržení termínu `hold_appointment(kind, parts, job_id, title)` v rozhovoru se zákazníkem
 * (#345, rozhodnutí manažera G1, G2 a G5): jeden nástroj pro každý druh termínu z registru druhů,
 * jádro se podle druhu nevětví. Zaměření i práci lze podržet podle kontextu a kalendáře (#444).
 *
 * - Bez povolení oblasti se čas podrží hned jako termín čekající na řemeslníka s lhůtou na potvrzení
 *   ({@see HoldDeadline}) a řemeslník dostane jedinou otázku (potvrdit / jiný čas / odmítnout, {@see RequestContent}),
 *   žádný návrh „smím podržet?“. Nabízí se jen čas, jehož lhůta je v budoucnu ({@see OfferedTimes}).
 * - S povolením oblasti je termín rovnou domluvený a řemeslník dostane zprávu („proveď a oznam“).
 * - Kryje-li se s jiným čekajícím termínem, čeká a řemeslník dostane jedinou kartu, návrh řešení srážky
 *   z myšlení ({@see CollisionResolutionContent}, #352, D1; s povolením navíc zprávu); ta nahrazuje předání
 *   tahu (rozhodnutí k PR #401, srážka termínu v tahu zákazníka).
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
 * Podržení je vždy nová samostatná návštěva a domluvený termín téže zakázky nechá platit (#137): výsledek ho modelu řekne
 * ({@see self::otherAgreed()}). Druhá návštěva je v pořádku, nic se neodmítá; změna domluveného je `move_agreed_time`.
 *
 * Srážky a čas, který podržet nejde: nástroj vrátí modelu fakta s volnými časy, které podržet jde
 * i s cestou řemeslníka ({@see ReachableTimes}, #143), a model je zákazníkovi nabídne; žádná nová pravidla (#345).
 *
 * Termín, který podržení rovnou domluvilo, zákazníkovi řekne Bára tvrzením `accepted_time` bez karty (#1790), jiný
 * domluvený termín tvrzením `appointment` (#628); dokud čeká na řemeslníka, tvrzení oporu nedá a Bára řekne, že to ověří.
 * Že mu termín drží a ozve se, až ho řemeslník potvrdí, dokládá `reached_tradesman` ({@see HeldReachDetails}, #1179).
 * Volná okna a časy z `list_free_slots` řekne zákazníkovi tvrzením `free_window` (#711).
 * Termín, který potvrdí řemeslník z karty, zákazníkovi potvrdí šablona (konzument
 * `appointments.customer_confirmations`, #673); řekne jen začátek, délku práce zákazník říct nemusel.
 */
final readonly class HoldAppointmentTool implements OpensEnquiry, ReachDetails
{
    public const string NAME = 'hold_appointment';

    /** Událost u řemeslníka pro kontrolu odpovědi (#745): podržený termín čeká na jeho potvrzení. */
    public const string REACHED = 'appointment_awaiting_tradesman';

    /** S povolením oblasti je termín rovnou domluvený a řemeslník o něm dostal zprávu (#137). */
    public const string AGREED = 'appointment_agreed';

    /** Proč se nepodrží volný čas, do kterého se nevejde cesta; odkud řemeslník jede, zákazník neví. */
    public const string NO_TRAVEL = 'V kalendáři je volno, ale řemeslník by v ten čas nestihl cestu k zákazníkovi nebo od něj. Zákazníkovi řekni jen, že ten čas nevychází.';

    /** Odmítnutí času, ke kterým model dostane volné časy, které nabídnout jde. */
    private const array TIME_REFUSALS = ['before_hold_deadline', 'time_not_free', 'time_taken', 'invalid_length', 'invalid_times'];

    public function __construct(
        private TurnQuestion $question,
        private AppointmentKinds $kinds,
        private MootCards $moot,
        private TurnModes $modes,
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
            'job_id' => ['type' => ['string', 'null'], 'description' => 'ID otevřené zakázky zákazníka, ke které žádost patří (z open_jobs v kontextu, z list_jobs, z new_enquiry_job_id tohoto nástroje v tahu nebo z výsledku create_enquiry). Nutné, jen když jich zákazník má víc. null: s jednou otevřenou zakázkou termín patří k ní, bez otevřené zakázky založí novou poptávku. Jinou práci založ nejdřív přes create_enquiry se separate_job.'],
            'title' => ['type' => ['string', 'null'], 'description' => 'Krátký název práce pro novou poptávku, když zákazník žádnou otevřenou zakázku nemá; jinak null.'],
        ]);

        return new Tool(self::NAME, 'Podrží zákazníkovi novou návštěvu (zaměření nebo práci) ve volném čase z list_free_slots, který si sám vybral nebo přesně řekl. Změna domluveného termínu je move_agreed_time. Výsledek řekne, zda čeká na potvrzení řemeslníka, nebo je domluvený.', json_encode($schema, StrictSchema::JSON_FLAGS), strict: true);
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

    public function reachDetails(AssistantTurn $turn, Result $result): array
    {
        return HeldReachDetails::of($turn, $result);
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
        // Obsazený čas odmítne akce a řekne proč. Nová poptávka místo realizace ještě nemá, cesta se u ní neověřuje.
        if ($jobId !== null && $this->timeRefusal($run, $scene, $request) === null
            && ! app(ReachableTimes::class)->fits($run->turn->companyId, $scene->workerUserId, $request->parts, $jobId)) {
            return $this->refused($run, self::NO_TRAVEL, 'time_not_free', $scene, $request);
        }
        if ($jobId === null) {
            // Poptávku, kterou volání už založilo, kontrola před ní neopakuje (B1).
            $enquiry = $scene->enquiry->opened ?? $this->openEnquiry($run, $scene, $request);
            if ($enquiry instanceof ToolOutcome) {
                return $enquiry;
            }
            $jobId = self::jobOf($enquiry) ?? throw new LogicException('Poptávka nevrátila ID zakázky.');
        }
        $hold = $actions->run($run->actor(), new HoldAppointment($jobId, $scene->workerUserId, $request->kind, $request->parts, jobProposed: $request->jobId !== null), $run->idempotencyKey);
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
        $rejection = $this->timeRefusal($run, $scene, $request);
        if ($rejection !== null) {
            return $this->refused($run, $rejection->getMessage(), $rejection->reasonCode, $scene, $request);
        }
        $enquiry = $scene->enquiry->open($run, $request->title, $this->enquiryKey($run->idempotencyKey));

        return $enquiry->ok() ? $enquiry : ToolOutcome::fromAction($enquiry, "Poptávku nešlo založit, nic se nepodrželo: {$enquiry->reason}");
    }

    /** Proč akce podržení čas odmítne (kalendář, lhůta), nebo `null`. */
    private function timeRefusal(ToolRun $run, HoldScene $scene, HoldRequest $request): ?Rejection
    {
        try {
            CompanyContext::run($run->turn->companyId, fn () => app(OfferedTimes::class)->check(app(Parties::class)->of($run->actor()), $scene->workerUserId, $request->kind, $request->parts));

            return null;
        } catch (Rejection $rejection) {
            return $rejection;
        }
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

    /** Dá se zákazníkovi zakázky ozvat ({@see Person::hasContact()})? Oznámení řemeslníkovi řekne, když ne (#1791). */
    private static function customerHasContact(string $jobId): bool
    {
        return Job::query()->with('customer.identifiers')->find($jobId)?->customer?->hasContact() ?? false;
    }

    /**
     * Domluvené termíny zakázky vedle termínu `$held`, které ještě neskončily: podržení je nechalo platit. Čte ve firmě tahu.
     *
     * @return list<array{id: string, state: string, parts: list<array{starts_at: string, ends_at: string}>}>
     */
    private function otherAgreed(Appointment $held, ToolRun $run, Timezone $timezone): array
    {
        $times = $this->modes->toolTimesOf($run->turn->mode);
        $agreed = Appointment::ofJob($held->job_id)->whereKeyNot($held->id)->where('state', AppointmentState::Agreed->value)->get()
            ->filter(fn (Appointment $appointment): bool => array_any($appointment->parts(), fn (TimeRange $part): bool => $part->end->isFuture()));

        return array_values($agreed->map(fn (Appointment $appointment): array => $appointment->factsWith(fn (TimeRange $part): array => $times->slot($part, $timezone)))->all());
    }

    private static function jobOf(?Result $enquiry): ?string
    {
        $jobId = $enquiry?->data['job_id'] ?? null;

        return is_string($jobId) ? $jobId : null;
    }

    private function refused(ToolRun $run, string $reason, string $code, HoldScene $scene, HoldRequest $request, ?Result $hold = null, ?string $enquiryJobId = null): ToolOutcome
    {
        $slots = in_array($code, self::TIME_REFUSALS, true) ? app(ReachableTimes::class)->insteadOf($run->turn->companyId, $scene->workerUserId, $request->kind, $request->parts[0], $scene->enquiry->jobId ?? $enquiryJobId) : [];
        [$timezone, $picked] = CompanyContext::run($run->turn->companyId, fn () => [Company::current()->timezone, self::pickedJob($request, $scene->enquiry->jobId, $enquiryJobId)]);

        return new ToolOutcome(HoldTexts::refused($reason, $slots, $timezone, $enquiryJobId, $this->modes->toolTimesOf($run->turn->mode), $picked), true, $hold?->invocationId);
    }

    /**
     * Podržení, které prošlo (i obnovené): texty ze stavu termínu. Čeká-li na řemeslníka, dostane
     * řemeslník jedinou otázku (G1): otázku k podržení, nebo u srážky návrh řešení, který založí myšlení
     * probuzené událostí srážky (#352, D1 a D3); ten výsledek nese jako otázku zajištěnou mimo tah, aby tah nepřidal předání
     * (rozhodnutí k PR #401, srážka termínu v tahu zákazníka). Starší otázky tahu se stahují až po úspěšném založení karty;
     * test pro selhání založení chybí, protože šev (fake model) ho nevyvolá a `TurnQuestion` i `RequestContent` jsou final.
     */
    private function held(ToolCall $call, ToolRun $run, Result $hold, HoldRequest $request, ?string $enquiryJobId): ToolOutcome
    {
        $kept = HoldTexts::collidesWith($hold);
        $collision = $kept === null ? null : CollisionResolutionContent::NAME;
        [$appointment, $notice, $timezone, $picked, $jobId, $agreed] = CompanyContext::run($run->turn->companyId, function () use ($hold, $request, $enquiryJobId, $run): array {
            $timezone = Company::current()->timezone;
            $appointment = Appointment::query()->whereKey($hold->data['appointment_id'] ?? null)->firstOrFail();

            return [
                $appointment,
                HoldTexts::notice($hold, $request->parts[0]->start, $timezone, $enquiryJobId, app(AssistantPersonas::class)->of($run->turn->companyId), self::customerHasContact($appointment->job_id)),
                $timezone,
                self::pickedJob($request, $appointment->job_id, $enquiryJobId),
                $appointment->job_id,
                $this->otherAgreed($appointment, $run, $timezone),
            ];
        });
        $slots = $kept === null ? [] : app(ReachableTimes::class)->insteadOf($run->turn->companyId, $appointment->worker_user_id, $request->kind, $request->parts[0], $jobId, $appointment->id);
        $held = fn (bool $told): string => HoldTexts::held($hold, $enquiryJobId, $slots, $timezone, $request->parts, $this->modes->toolTimesOf($run->turn->mode), $picked, $told, $agreed);
        $text = $held(true);
        $awaiting = $hold->data['state'] === AppointmentState::AwaitingTradesman->value;
        if (! $awaiting || $collision !== null) {
            // Karta termínu (rovnou domluvený termín, návrh řešení srážky) je jediná karta k rozhodnutí o termínu (#1181).
            $this->moot->withdrawOfTurn($run->turn, DecisionTopic::WORK_DATE, $run->idempotencyKey);

            // Rovnou domluvený termín: oznámení nese zakázku, je kartou poptávky se zakázkou, adresou a kontaktem (#1794);
            // karta poptávky na konci tahu u zakázky s termínem, který drží čas, nevzniká (`TurnEnquiryCards`).
            return new ToolOutcome(
                $text,
                false,
                $hold->invocationId,
                notice: new ToolNotice($notice, jobId: $awaiting ? null : $jobId, unannounced: $awaiting ? null : $held(false)),
                cards: new ToolCards(pendingQuestion: $collision),
                reachedTradesman: $awaiting ? self::REACHED : self::AGREED,
            );
        }
        $content = ['kind' => RequestContent::NAME, 'appointment_id' => $hold->data['appointment_id'], 'version' => $hold->data['version']];
        $asked = $this->question->ask($call, $run, $content, $text, TurnKey::question($run->idempotencyKey));
        if (! $asked->isError) {
            $this->moot->withdrawOfTurn($run->turn, DecisionTopic::WORK_DATE, $run->idempotencyKey);
        }

        return new ToolOutcome(
            $asked->isError ? "{$text}\n{$asked->text}" : $text,
            false,
            $hold->invocationId,
            $asked->proposalId,
            notice: new ToolNotice($notice),
            reachedTradesman: $asked->isError ? null : self::REACHED,
        );
    }
}
