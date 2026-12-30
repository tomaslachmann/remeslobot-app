<?php

namespace App\Domain\Assistant\Tools\AgreedTime\Change;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Actions\ProposeAppointmentTime;
use App\Domain\Appointments\Actions\RescheduleForCustomer;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\HoldDeadline;
use App\Domain\Appointments\Consumers\StaleQuestions;
use App\Domain\Appointments\Events\AppointmentRequested;
use App\Domain\Appointments\Notices\NoticedAppointment;
use App\Domain\Appointments\Notices\NoticedAppointments;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Outcome\ToolNotice;
use App\Domain\Assistant\Subjects\Room\MootCards\MootCards;
use App\Domain\Assistant\Tools\AgreedTime\AgreedTimeOfTurn;
use App\Domain\Assistant\Tools\AppointmentFacts\AppointmentFacts;
use App\Domain\Assistant\Tools\CreateAppointment\CreateAppointmentTool;
use App\Domain\Assistant\Tools\CreateAppointment\HeldReachDetails;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\ReachDetails;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnNotice;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Question\Contents\AppointmentRequest\RequestContent;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use Closure;
use LogicException;

/**
 * Zákazník v rozhovoru chce jiný čas návštěvy, kterou už má: `change_appointment_time(starts_at, job_id, parts)` (#1605, #137;
 * zakladatel 30. 12. 2026 schválil jeden nástroj pro domluvenou i čekající návštěvu). Bára nerozlišuje stav, čas
 * mění akce {@see RescheduleForCustomer} zápisem společným s odkazem zákazníka:
 * - domluvená návštěva: nový čas čeká na řemeslníka a původní platí, dokud ho nepotvrdí;
 * - návštěva, která čeká na řemeslníka: tentýž termín dostane nový čas; když neprojde, drží dál ten dosavadní;
 * - domluvená s přesunem, který čeká na řemeslníka: změní se čas přesunu ({@see self::target()}), původní platí.
 * Čas, který nabídl řemeslník a čeká na zákazníka, nástroj nemění. Volný čas najde Bára přes `list_free_slots` a řekne
 * tvrzením `free_window`. Novou návštěvu zakládá {@see CreateAppointmentTool}. Termín najde {@see AgreedTimeOfTurn}, lhůtu
 * dá {@see HoldDeadline}. Řemeslník dostane tutéž kartu jako u nové návštěvy ({@see RequestContent}) s verzí termínu;
 * kartu k dřívějšímu času stáhne {@see StaleQuestions} a odpověď na ni skončí konfliktem verze (ADR 0006).
 *
 * Kontrola odpovědi dostane tentýž podklad jako po podržení ({@see CreateAppointmentTool::REACHED}, {@see HeldReachDetails}):
 * nový čas je zákazníkovi podržený a čeká na potvrzení řemeslníka. Že původní platí, řekne Bára tvrzením `appointment`.
 * K přesunu domluvené návštěvy dostane řemeslník i jedinou větu ({@see self::NOTICE}) s časem původního termínu ve formátu
 * oznámení ({@see NoticedAppointments}), přes {@see TurnNotice} nad původním termínem pod klíčem volání: s povolením oblasti ji
 * „proveď a oznam“ vezme pod týmž klíčem a druhá nevznikne (review #1779, S1). Změna čekajícího času
 * má jen novou kartu, větu události ({@see AppointmentRequested::noticeText()}) použije jen „proveď a oznam“. Obnovené volání vezme hotový přesun
 * ({@see Actions::completed()}); karta i věta mají klíč odvozený z klíče volání.
 *
 * Schéma není strict: strict schémata režimu customer jsou na stropu velikosti gramatiky (`SchemaBudget::MAX_SCHEMA_SIZE`)
 * a zvýšit ho jde jen po živém volání (#104). Vstup ověří nástroj sám ({@see AgreedTimeOfTurn}, `IsoTimeRange`).
 */
final readonly class ChangeAppointmentTimeTool implements ReachDetails
{
    public const string NAME = 'change_appointment_time';

    public const string DESCRIPTION = 'Změní čas návštěvy, kterou už zákazník má, domluvené i čekající na řemeslníka. '
        .'Nový čas musí být volný podle list_free_slots; když ho zákazník neřekl nebo volný není, nabídni mu jiné. '
        .'Výsledek řekne, který čas teď platí.';

    public const string STARTS_AT = 'Dosavadní začátek návštěvy, kterou zákazník mění, ISO 8601 s posunem, např. 2026-11-12T09:00:00+01:00 (z get_job_details nebo z rozhovoru).';

    public const string PARTS = 'Části nového času po sobě; zaměření má jednu.';

    public const string MOVED = 'Přesun čeká na potvrzení řemeslníka: nový čas je zákazníkovi podržený a řemeslník dostal kartu. '
        .'Původní termín (original_appointment) platí, dokud řemeslník přesun nepotvrdí; když ho potvrdí, dostane zákazník zprávu. '
        .'Napiš zákazníkovi svými slovy, že nový čas ověříš a původní termín zatím platí. Nový čas mu jako domluvený neříkej.';

    public const string CHANGED = 'Návštěva má nový čas a čeká na potvrzení řemeslníka, který dostal novou kartu. '
        .'Když řemeslník nový čas potvrdí, dostane zákazník zprávu. Napiš zákazníkovi svými slovy, že nový čas ověříš. Jako domluvený mu ho neříkej.';

    /** Za {@see self::CHANGED} i {@see self::MOVED}, když se změnil čas, který už čekal na řemeslníka. */
    public const string PREVIOUS = ' Dřívější čas (previous_parts) už podržený není.';

    public const string PENDING = 'Přesun tohoto termínu už čeká na potvrzení (appointment_id %s) a nic se nezměnilo, původní termín platí. '
        .'Když je to čas od řemeslníka, který čeká na zákazníka, přijme ho confirm_offered_time; když zákazník chce jiný, předej to řemeslníkovi přes ask_tradesman. '
        .'Když čeká na řemeslníka, zavolej tenhle nástroj znovu.';

    public const string REFUSED = 'Nový čas nejde: %s Nic se nezměnilo a dosavadní čas zůstává. Nabídni zákazníkovi jiný volný čas z list_free_slots.';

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
        private AppointmentFacts $facts,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $time = ['type' => 'string', 'description' => 'ISO 8601 s posunem, např. 2026-11-10T09:00:00+01:00.'];
        $schema = StrictSchema::object([
            'starts_at' => ['type' => 'string', 'description' => self::STARTS_AT],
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
        return $event === CreateAppointmentTool::REACHED ? HeldReachDetails::of($turn, $results()) : [];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $done = $this->actions->completed($run->actor(), RescheduleForCustomer::class, $run->idempotencyKey);
        if ($done !== null) {
            return $this->moved($call, $run, $done);
        }
        $appointment = $this->agreed->of($call, $run->turn, AppointmentState::Agreed, AppointmentState::AwaitingTradesman);
        if (is_string($appointment)) {
            return ToolOutcome::error($appointment);
        }
        $parts = IsoTimeRange::listFromFields($call->input['parts'] ?? null);
        if ($parts === null) {
            return ToolOutcome::error(self::INVALID_TIME);
        }
        $appointment = $this->target($run, $appointment);
        $result = $this->actions->run($run->actor(), new RescheduleForCustomer($appointment->id, $parts, $appointment->version), $run->idempotencyKey);

        return $result->ok() ? $this->moved($call, $run, $result) : $this->refused($result);
    }

    /** Který termín dostane nový čas: přesun návštěvy `$appointment`, který čeká na řemeslníka, jinak ona sama. */
    private function target(ToolRun $run, Appointment $appointment): Appointment
    {
        return CompanyContext::run($run->turn->companyId, fn (): ?Appointment => Appointment::pendingRescheduleOf($appointment->id)
            ->where('state', AppointmentState::AwaitingTradesman->value)->first()) ?? $appointment;
    }

    /** Proč změna neprošla: nabídka řemeslníka k téže návštěvě, nebo čas, který nejde; dosavadní čas zůstává. */
    private function refused(Result $result): ToolOutcome
    {
        $code = $result->outcome === Outcome::Rejected ? $result->rejectionCode('') : '';
        $pending = $result->data['appointment_id'] ?? null;

        return $code === ProposeAppointmentTime::RESCHEDULE_PENDING && is_string($pending)
            ? ToolOutcome::fromAction($result, sprintf(self::PENDING, $pending))
            : ToolOutcome::fromAction($result, sprintf(self::REFUSED, $result->reason ?? ''));
    }

    /**
     * Změna, která prošla (i obnovená): karta žádosti řemeslníkovi nad termínem s novým časem pod klíčem odvozeným z volání,
     * jako u nové návštěvy jediná karta k rozhodnutí o termínu (#1181), a fakta pro model. Větu řemeslníkovi má jen nově založený přesun.
     */
    private function moved(ToolCall $call, ToolRun $run, Result $result): ToolOutcome
    {
        $id = $result->data['appointment_id'] ?? null;
        if (! is_string($id)) {
            throw new LogicException('Změna času nevrátila termín.');
        }
        [$timezone, $original] = CompanyContext::run($run->turn->companyId, fn (): array => [Company::current()->timezone, Appointment::query()->findOrFail($id)->replaces_appointment_id]);
        $times = $this->modes->toolTimesOf($run->turn->mode);
        $previous = IsoTimeRange::listFromFields($result->data['previous_parts'] ?? null);
        $facts = json_encode([
            'appointment_id' => $id,
            'state' => $result->data['state'] ?? null,
            ...$times->sentParts(IsoTimeRange::listFromFields($call->input['parts'] ?? null) ?? [], $timezone),
            ...($original === null ? [] : ['original_appointment' => $this->facts->of($run->turn, $original)]),
            ...($previous === null ? [] : ['previous_parts' => array_map(fn (TimeRange $part): array => $times->slot($part, $timezone), $previous)]),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $text = ($original === null ? self::CHANGED : self::MOVED).($previous === null ? '' : self::PREVIOUS)."\n".$facts;
        $content = ['kind' => RequestContent::NAME, 'appointment_id' => $id, 'version' => $result->data['version'] ?? null];
        $asked = $this->question->ask($call, $run, $content, $text, TurnKey::question($run->idempotencyKey));
        if (! $asked->isError) {
            $this->moot->withdrawOfTurn($run->turn, DecisionTopic::WORK_DATE, $run->idempotencyKey);
        }
        $moved = $result->data['replaces_appointment_id'] ?? null;
        $notice = is_string($moved) ? $this->noticeText($run, $moved) : (new AppointmentRequested)->noticeText(['replaces_appointment_id' => $original, 'initial' => false], null);
        if (is_string($moved)) {
            $this->notice->tell($call, $run, $notice, 'Zprávu řemeslníkovi o přesunu termínu', new SubjectRef(AppointmentSubject::NAME, $moved));
        }

        return new ToolOutcome(
            $asked->isError ? "{$text}\n{$asked->text}" : $text,
            false,
            $result->invocationId,
            $asked->proposalId,
            notice: new ToolNotice($notice),
            reachedTradesman: $asked->isError ? null : CreateAppointmentTool::REACHED,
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
