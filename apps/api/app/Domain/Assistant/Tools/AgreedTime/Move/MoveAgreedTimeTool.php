<?php

namespace App\Domain\Assistant\Tools\AgreedTime\Move;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Actions\ProposeAppointmentTime;
use App\Domain\Appointments\Actions\RescheduleForCustomer;
use App\Domain\Appointments\Booking\HoldDeadline;
use App\Domain\Appointments\Events\AppointmentRequested;
use App\Domain\Appointments\Notices\NoticedAppointment;
use App\Domain\Appointments\Notices\NoticedAppointments;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Outcome\ToolNotice;
use App\Domain\Assistant\Subjects\Room\MootCards\MootCards;
use App\Domain\Assistant\Tools\AgreedTime\AgreedTimeOfTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\HoldAppointment\HeldReachDetails;
use App\Domain\Assistant\Tools\HoldAppointment\HoldAppointmentTool;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\ReachDetails;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnNotice;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Company\Company;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Question\Contents\AppointmentRequest\RequestContent;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use Closure;
use LogicException;

/**
 * Zákazník v rozhovoru chce domluvený termín jinam („ve středu nemůžu“): `move_agreed_time(starts_at, job_id, parts)` (#1605,
 * zakladatel 25. 11. 2026: „Vyřídí sama (Doporučeno)“, popis volby: „u přesunu nabídne dva volné časy a nový čas potvrdí
 * řemeslník; původní termín platí do potvrzení“). Dva volné časy nabídne, jen když zákazník nový čas sám neřekl nebo volný
 * není (zakladatel 30. 12. 2026, #137): najde je čtením volna (`list_free_slots`) a řekne tvrzením `free_window`. Novou
 * návštěvu vedle domluvené drží {@see HoldAppointmentTool}. Termín najde
 * {@see AgreedTimeOfTurn}, přesun založí akce {@see RescheduleForCustomer} (týž přesun jako přes odkaz, čas z kalendáře
 * s lhůtou {@see HoldDeadline}). Nový termín čeká na řemeslníka a původní platí; řemeslník dostane tutéž kartu jako
 * u podržení (UC-1, {@see RequestContent}): potvrdí, jiný čas, nebo odmítne. Po potvrzení přesun původní nahradí a zákazník
 * dostane potvrzení šablonou (`CustomerConfirmations`); po odmítnutí původní platí a zákazník dostane „ozve se vám sám“.
 *
 * Kontrola odpovědi dostane tentýž podklad jako po podržení ({@see HoldAppointmentTool::REACHED}, {@see HeldReachDetails}):
 * nový čas je zákazníkovi podržený a čeká na potvrzení řemeslníka. Že původní platí, řekne Bára tvrzením `appointment`.
 * Řemeslník dostane vždy i jedinou větu o přesunu ({@see self::NOTICE}) s časem původního termínu z dat termínu ve formátu
 * oznámení ({@see NoticedAppointments}), přes {@see TurnNotice} nad původním termínem pod klíčem volání: s povolením oblasti ji
 * „proveď a oznam“ vezme pod týmž klíčem a druhá nevznikne (review #1779, S1). Obnovené volání vezme hotový přesun
 * ({@see Actions::completed()}); karta i věta mají klíč odvozený z klíče volání.
 *
 * Schéma není strict: strict schémata režimu customer jsou na stropu velikosti gramatiky (`SchemaBudget::MAX_SCHEMA_SIZE`)
 * a zvýšit ho jde jen po živém volání (#104). Vstup ověří nástroj sám ({@see AgreedTimeOfTurn}, `IsoTimeRange`).
 */
final readonly class MoveAgreedTimeTool implements ReachDetails
{
    public const string NAME = 'move_agreed_time';

    public const string DESCRIPTION = 'Zavolej, když zákazník chce svůj domluvený termín přesunout na volný čas z list_free_slots, který si sám vybral nebo přesně řekl. '
        .'Když čas neřekl nebo jeho čas volný není, nabídni mu nejdřív dva volné časy. '
        .'Nový čas čeká na potvrzení řemeslníka a původní termín platí, dokud ho řemeslník nepotvrdí. Když zákazník termín ruší úplně, je to cancel_agreed_time.';

    public const string PARTS = 'Části nového času po sobě; zaměření má jednu.';

    public const string MOVED = 'Přesun čeká na potvrzení řemeslníka: nový čas je zákazníkovi podržený a řemeslník dostal kartu. '
        .'Původní termín (replaces_appointment_id) platí, dokud řemeslník přesun nepotvrdí; když ho potvrdí, dostane zákazník zprávu. '
        .'Napiš zákazníkovi svými slovy, že nový čas ověříš a původní termín zatím platí. Nový čas mu jako domluvený neříkej.';

    public const string PENDING = 'Přesun tohoto termínu už čeká na potvrzení (appointment_id %s); druhý nezaložíš a nic se nezměnilo, původní termín platí. '
        .'Když ten přesun čeká na řemeslníka a zákazník chce místo něj jiný čas, odvolej ho přes withdraw_held_time a pak zavolej tenhle nástroj znovu. '
        .'Když je to čas od řemeslníka, který čeká na zákazníka, přijme ho confirm_offered_time.';

    public const string REFUSED = 'Nový čas nejde: %s Nic se nezměnilo a původní termín platí. Nabídni zákazníkovi jiný volný čas z list_free_slots.';

    /** Věta řemeslníkovi: kdo (jméno ze záznamů, jinak „Zákazník“) a čas původního termínu jako v ostatních oznámeních. */
    public const string NOTICE = '%s chce přesunout domluvený termín %s. Původní termín platí, dokud přesun nepotvrdíš.';

    public const string INVALID_TIME = 'Části času potřebují začátek a konec v ISO 8601 s posunem, začátek před koncem. Nic se nezměnilo; oprav čas a zavolej nástroj znovu.';

    public function __construct(
        private Actions $actions,
        private TurnQuestion $question,
        private MootCards $moot,
        private AgreedTimeOfTurn $agreed,
        private TurnNotice $notice,
        private NoticedAppointments $noticed,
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
            'starts_at' => ['type' => 'string', 'description' => AgreedTimeOfTurn::STARTS_AT],
            'job_id' => ['type' => ['string', 'null'], 'description' => AgreedTimeOfTurn::JOB_ID],
            'parts' => ['type' => 'array', 'description' => self::PARTS, 'items' => StrictSchema::object(['starts_at' => $time, 'ends_at' => $time])],
        ]);

        return new Tool(self::NAME, self::DESCRIPTION, json_encode($schema, StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        return RescheduleForCustomer::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return JobPerson::of($call, $turn);
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Customer, AssistantMode::Phone];
    }

    public function reachDetails(string $event, AssistantTurn $turn, Closure $results): array
    {
        return $event === HoldAppointmentTool::REACHED ? HeldReachDetails::of($turn, $results()) : [];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $done = $this->actions->completed($run->actor(), RescheduleForCustomer::class, $run->idempotencyKey);
        if ($done !== null) {
            return $this->moved($call, $run, $done);
        }
        $appointment = $this->agreed->of($call, $run->turn);
        if (is_string($appointment)) {
            return ToolOutcome::error($appointment);
        }
        $parts = IsoTimeRange::listFromFields($call->input['parts'] ?? null);
        if ($parts === null) {
            return ToolOutcome::error(self::INVALID_TIME);
        }
        $result = $this->actions->run($run->actor(), new RescheduleForCustomer($appointment->id, $parts, $appointment->version), $run->idempotencyKey);

        return $result->ok() ? $this->moved($call, $run, $result) : $this->refused($result);
    }

    /** Proč přesun neprošel: čekající přesun téhož termínu, nebo čas, který nejde; původní termín platí. */
    private function refused(Result $result): ToolOutcome
    {
        $code = $result->outcome === Outcome::Rejected ? $result->rejectionCode('') : '';
        $pending = $result->data['appointment_id'] ?? null;

        return $code === ProposeAppointmentTime::RESCHEDULE_PENDING && is_string($pending)
            ? ToolOutcome::fromAction($result, sprintf(self::PENDING, $pending))
            : ToolOutcome::fromAction($result, sprintf(self::REFUSED, $result->reason ?? ''));
    }

    /**
     * Přesun, který prošel (i obnovený): karta žádosti řemeslníkovi nad novým termínem pod klíčem odvozeným z volání, jako
     * u podržení jediná karta k rozhodnutí o termínu (#1181), věta řemeslníkovi o přesunu a fakta pro model.
     */
    private function moved(ToolCall $call, ToolRun $run, Result $result): ToolOutcome
    {
        $id = $result->data['appointment_id'] ?? null;
        $original = $result->data['replaces_appointment_id'] ?? null;
        if (! is_string($id) || ! is_string($original)) {
            throw new LogicException('Přesun termínu nevrátil nový ani původní termín.');
        }
        $timezone = CompanyContext::run($run->turn->companyId, fn () => Company::current()->timezone);
        $facts = json_encode([
            'appointment_id' => $id,
            'replaces_appointment_id' => $original,
            'state' => $result->data['state'] ?? null,
            ...$this->modes->toolTimesOf($run->turn->mode)->sentParts(IsoTimeRange::listFromFields($call->input['parts'] ?? null) ?? [], $timezone),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $text = self::MOVED."\n".$facts;
        $content = ['kind' => RequestContent::NAME, 'appointment_id' => $id, 'version' => $result->data['version'] ?? null];
        $asked = $this->question->ask($call, $run, $content, $text, TurnKey::question($run->idempotencyKey));
        if (! $asked->isError) {
            $this->moot->withdrawOfTurn($run->turn, DecisionTopic::WORK_DATE, $run->idempotencyKey);
        }
        $notice = $this->noticeText($run, $original);
        $this->notice->tell($call, $run, $notice, 'Zprávu řemeslníkovi o přesunu termínu', new SubjectRef(AppointmentSubject::NAME, $original));

        return new ToolOutcome(
            $asked->isError ? "{$text}\n{$asked->text}" : $text,
            false,
            $result->invocationId,
            $asked->proposalId,
            notice: new ToolNotice($notice),
            reachedTradesman: $asked->isError ? null : HoldAppointmentTool::REACHED,
        );
    }

    /** Věta o přesunu s časem původního termínu `$original`; termín, který nejde přečíst, dostane obecnou větu události. */
    private function noticeText(ToolRun $run, string $original): string
    {
        $appointment = CompanyContext::run($run->turn->companyId, fn (): ?NoticedAppointment => $this->noticed->of($original));

        return $appointment === null
            ? (new AppointmentRequested)->noticeText(['replaces_appointment_id' => $original, 'initial' => true], null)
            : sprintf(self::NOTICE, $appointment->customer ?? 'Zákazník', $appointment->start);
    }
}
