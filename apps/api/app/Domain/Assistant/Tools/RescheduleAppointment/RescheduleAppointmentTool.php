<?php

namespace App\Domain\Assistant\Tools\RescheduleAppointment;

use App\Domain\Actions\Actions;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Tradesman\Writing\CustomerBans;
use App\Domain\Assistant\Outgoing\Dictated\FilledTime;
use App\Domain\Assistant\Outgoing\Dictated\TimeOrigin;
use App\Domain\Assistant\Tools\AttemptFailure;
use App\Domain\Assistant\Tools\CancelAppointment\CancellableAppointment;
use App\Domain\Assistant\Tools\CardByAgreement\CardByAgreement;
use App\Domain\Assistant\Tools\CustomerVoice\CustomerVoice;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\DraftCustomerMessage\Dictation\DictationCheck;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Assistant\Tools\OfferAppointment\OfferedTimeText;
use App\Domain\Assistant\Tools\OwnAttemptLimit;
use App\Domain\Assistant\Tools\RecordAgreedAppointment\AgreedParts;
use App\Domain\Assistant\Tools\RecordAgreedReschedule\RecordAgreedRescheduleTool;
use App\Domain\Assistant\Tools\ReplacingCard\ReplacingCard;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Person;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\Appointment\PreviousTime;
use App\Domain\Proposals\Commands\Chain\ChainCommand;
use App\Domain\Proposals\Commands\OfferedTimeMessage\OfferedTimeMessageCommand;
use App\Domain\Proposals\Commands\ProposeAppointmentTime\ProposeAppointmentTimeCommand;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rooms\Outbound\ReachableRoom;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\SpokenTime;
use App\Support\Time\TimeRange;

/**
 * Přesun termínu z věty řemeslníka se zprávou zákazníkovi (#1601, story #1597 UC-3): `reschedule_appointment(said,
 * appointment_id, parts, text, claims)`. Řemeslník řekne „přesuň Nováka na čtvrtek na deset“ a Bára založí kartu se
 * zněním zprávy (zakladatel 25. 11. 2026: „Karta bez Face ID (Doporučeno)“). Po schválení řetěz navrhne nový čas za
 * řemeslníka ({@see ProposeAppointmentTimeCommand}, přechod `propose`: u domluveného termínu vznikne přesun, který čeká
 * na zákazníka, a původní platí, dokud zákazník nový nepotvrdí) a pak odešle zprávu ({@see OfferedTimeMessageCommand}),
 * stejnou cestou jako nabídka termínu (#1599). Selhaný návrh zprávu nepošle a zpráva bez čekajícího času neodejde.
 *
 * Třída rizika je založení návrhu ({@see RaiseProposal}) jako u `offer_appointment` a `cancel_appointment`: bez karty
 * zákazníkovi nic neodejde. Na jeden termín čeká nejvýš jedna karta přesunu, jiný čas před schválením ji nahradí
 * ({@see ReplacingCard}). S platnou dohodou o termínech kartu hned schválí dohoda ({@see CardByAgreement}; zakladatel
 * 8. 12. 2026 k úkonům termínů z jeho pokynu: „Vše do termínů (Doporučeno)“) a provede se tentýž řetěz jako po ťuknutí.
 * Lhůtu, do kdy zákazník nový čas potvrdí, dá akce přesunu z jediné definice (`OfferedTimes`).
 * Přesun domluvený mimo aplikaci (i pro zákazníka, kterému není kam napsat) zapíše {@see RecordAgreedRescheduleTool} (#1913).
 * Kód hlídá jeho slova ({@see HisWordsInTurn}), termín a stav ({@see MovableAppointment}), volný čas, dosažitelnost
 * zákazníka ({@see ReachableRoom}), čas ve zprávě ({@see OfferedTimeText}) a zprávu proti jeho slovům ({@see DictationCheck}).
 *
 * Věta nad kartou říká jen komu a kdy; znění zprávy a původní i nový čas ukáže karta (#1600, #1978).
 */
final readonly class RescheduleAppointmentTool implements OwnAttemptLimit
{
    public const string NAME = 'reschedule_appointment';

    private const string DESCRIPTION = 'Přesune termín na jiný čas a napíše o tom zákazníkovi, když ti řemeslník v téhle zprávě výslovně řekne, ať ho přesuneš („přesuň Nováka na čtvrtek na deset“). Vznikne karta se zprávou; až ji řemeslník schválí, nebo ji hned schválí dohoda o termínech, nový čas čeká, až ho zákazník potvrdí, a zpráva odejde. Původní termín platí, dokud zákazník nový nepotvrdí. Když řekne, že přesun má se zákazníkem už domluvený, tohle nevolej a zapiš ho přes '.RecordAgreedRescheduleTool::NAME.'. '
        .'Termín najdi přes get_day_schedule, get_week_schedule nebo get_record a pošli jeho appointment_id; když jeho slovům sedí víc termínů, nevolej to a zeptej se, který myslí. parts nového času pošli stejně jako u record_agreed_appointment. '
        .'text je tvoje zpráva zákazníkovi, krátce a slušně, a zeptej se, jestli se mu nový čas hodí. '.CustomerVoice::NO_OPENING.' Místo nového dne a hodiny dej do textu {time:1}, kód tam doplní čas i s předložkou; den, datum, hodinu ani předložku před {time:1} sama nepiš. Nic, co neřekl, nepřidávej. Do claims dej jeho zprávy, o které se zpráva opírá. '
        .'Když je nový čas obsazený, řekni mu s čím a podle get_free_time mu nabídni volno.';

    private const string SAID_DESCRIPTION = 'Jeho věta nebo část věty, ve které říká, ať termín přesuneš, doslova z jeho zprávy, jak ji napsal. Nic nepřidávej.';

    public const string UNREACHABLE = OfferAppointmentTool::NOT_RAISED.'Tomuhle zákazníkovi teď nemáš kam napsat, takže mu přesun nabídnout nejde. Přesun zapiš jako domluvený přes '.RecordAgreedRescheduleTool::NAME.' (stejný termín a čas) a řekni řemeslníkovi, že zákazníkovi to nenapíšeš.';

    public const string READY = 'Termín zatím platí v původním čase a zákazníkovi nic neodešlo: až to řemeslník schválí, nový čas počká na zákazníka a zpráva odejde.';

    private const string FAILED = 'Nepodařilo se to připravit';

    /** Věta karty podle stavu termínu: komu, původní čas a nový čas; znění zprávy ukáže karta. */
    public const array CARD = [
        'agreed' => 'Komu: %1$s. Domluvený termín %2$s platí, dokud zákazník nový nepotvrdí. Nabídnu termín %3$s. Můžu to poslat?',
        'awaiting_customer' => 'Komu: %1$s. Nabídku termínu %2$s změním na termín %3$s. Můžu to poslat?',
    ];

    /** Zákazník bez jména i identifikátoru; v kartě stojí samostatně. */
    private const string UNNAMED = 'zákazník';

    public function __construct(private Actions $actions, private ClaimKinds $claims, private HisWordsInTurn $words, private CardByAgreement $agreement, private ReplacingCard $cards) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'said' => ['type' => 'string', 'minLength' => HisWordsInTurn::MIN_LENGTH, 'description' => self::SAID_DESCRIPTION],
                'appointment_id' => ['type' => 'string', 'description' => 'ID termínu (z get_day_schedule, get_week_schedule nebo get_record).'],
                'parts' => AgreedParts::schema('Dny nového času. from_time a to_time jsou HH:MM v pásmu firmy (konec dne 24:00), null = neřekl.'),
                'text' => ['type' => 'string', 'minLength' => 1, 'description' => 'Zpráva pro zákazníka s {time:1} místo nového dne a hodiny; den, datum ani hodinu jinde v textu nepiš. '.CustomerVoice::ABOUT_HIM],
                'claims' => [
                    'type' => 'array',
                    'minItems' => 1,
                    // Stejný strop jako `draft_customer_message`: kontrola je táž.
                    'maxItems' => 10,
                    'description' => 'O co se zpráva opírá: jeho zprávy, aspoň jedna.',
                    'items' => ['anyOf' => array_map(fn (ClaimKind $kind) => $kind->schema(), $this->claims->side(tradesman: true))],
                ],
            ],
            'required' => ['said', 'appointment_id', 'parts', 'text', 'claims'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Třída rizika je typ akce (ADR 0041): nástroj jen založí návrh, přesune a napíše až schválení. */
    public function riskType(): string
    {
        return RaiseProposal::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return CancellableAppointment::person($call, $turn);
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    /**
     * Karta s řetězem přesunu a zprávy, nebo instruktivní výsledek, proč karta nevznikla. Odmítnutí cesty před kontrolou
     * (termín, čas, zákazník, zákaz) nese druh {@see AttemptFailure::Refusal} a pokus ze stropu společného nástrojům termínů
     * nespotřebuje (#2051); slovo, které neřekl, a čas mimo místo v textu jsou formální chyby modelu.
     */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        // Obnovený tah: karta pod tímto klíčem už je, druhá nevznikne.
        $raised = $this->actions->completed($run->actor(), RaiseProposal::class, $run->idempotencyKey);
        if ($raised !== null) {
            return $this->agreement->outcome($run, $raised, self::READY, self::FAILED);
        }
        $said = $call->input['said'] ?? null;
        if (! is_string($said) || $this->words->messages($run, trim($said)) === null) {
            return ToolOutcome::error(HisWordsInTurn::NOT_HIS_WORDS)->failedAs(AttemptFailure::Formal);
        }
        $appointment = MovableAppointment::open($call, $run->turn->companyId);
        $card = is_string($appointment) ? $appointment
            : CompanyContext::run($run->turn->companyId, fn (): array|string|ToolOutcome => $this->card($call, $run, $appointment));
        if (! is_array($card)) {
            return is_string($card) ? ToolOutcome::error($card)->failedAs(AttemptFailure::Refusal) : $card;
        }
        [$deferral, $message, $time] = $card;

        // Kontrola proti jeho slovům až nad kartou, která může vzniknout: obsazený čas ani nedosažitelný zákazník volání modelu nestojí.
        // Jedna čekající karta přesunu na termín: jiný čas před schválením starou kartu nahradí (review #1920 S2).
        return app(DictationCheck::class)->refusal($call, $run, $message, $time)
            ?? $this->cards->raise($call, $run, $deferral, self::NAME.':'.$appointment->id, self::READY, self::FAILED);
    }

    /**
     * Karta s řetězem přesunu a zprávy, znění zprávy s novým časem a nový čas pro kontrolu proti jeho slovům (vybrala ho
     * Bára z jeho slov, #2064), nebo odmítnutí cesty (text), nebo formální chyba textu; čte v kontextu firmy tahu.
     *
     * @return array{Deferral, string, FilledTime}|string|ToolOutcome
     */
    private function card(ToolCall $call, ToolRun $run, Appointment $appointment): array|string|ToolOutcome
    {
        $customer = Person::query()->find(JobCustomer::of($appointment->job_id));
        if ($customer === null || ! app(ReachableRoom::class)->reaches($customer->id)) {
            return self::UNREACHABLE;
        }
        $timezone = TradesmanCalendar::timezone($run);
        $during = MovableAppointment::during($appointment, $call->input['parts'] ?? null, $timezone, $run->turn->companyId);
        if (is_string($during)) {
            return $during;
        }
        $draft = is_string($call->input['text'] ?? null) ? trim($call->input['text']) : '';
        $text = OfferedTimeText::card($draft, $during[0]->start, $timezone, $violation);
        if ($text === null) {
            return ToolOutcome::error((string) $violation)->failedAs(AttemptFailure::Formal);
        }
        $propose = PreviousTime::with(['appointment_id' => $appointment->id, 'version' => $appointment->version, 'parts' => array_map(fn (TimeRange $part) => IsoTimeRange::toFieldsIn($part, $timezone), $during)], $appointment, $timezone);
        // Zákazníkovi, který ještě nenapsal, založí místnost (předmět karty) až nad kartou, ve které jinak nic nechybí (#1926). Neprojde-li
        // pak kontrola diktátu nebo založení karty, místnost zůstane prázdná a další pokus použije tutéž.
        $room = app(ReachableRoom::class)->open($run->actor(), $customer->id, $run->idempotencyKey);
        if ($room === null) {
            return self::UNREACHABLE;
        }
        // Zákaz platí před kartou, ať úkon bez zprávy neproběhne: nic nevznikne a Bára řekne proč, stejně jako u write_customer (#2064).
        $banned = app(CustomerBans::class)->of($room, $appointment->job_id);
        if ($banned !== null) {
            return OfferAppointmentTool::NOT_RAISED.$banned['text'];
        }
        $message = OfferedTimeMessageCommand::input($appointment->job_id, IsoTimeRange::instantIn($during[0]->start, $timezone), $draft, $text);
        // `MovableAppointment::open()` pustí jen domluvený termín a nabídku čekající na zákazníka.
        // TODO(#296): věta je kopie osobních údajů v obsahu návrhu; výmaz člověka ji musí smazat.
        $sentence = sprintf(self::CARD[$appointment->state->value] ?? self::CARD['agreed'], $customer->shownName() ?? self::UNNAMED, SpokenTime::on($appointment->startsAt(), $timezone), SpokenTime::on($during[0]->start, $timezone));

        return [new Deferral(new SubjectRef(RoomSubject::NAME, $room), $sentence, new CommandCall(ChainCommand::NAME, ['steps' => [
            ['type' => ProposeAppointmentTimeCommand::NAME, 'input' => $propose],
            ['type' => OfferedTimeMessageCommand::NAME, 'input' => $message],
        ]])), $text, OfferedTimeText::filled($draft, $during[0]->start, $timezone, TimeOrigin::HisWords)];
    }
}
