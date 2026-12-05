<?php

namespace App\Domain\Assistant\Tools\CancelAppointment;

use App\Domain\Actions\Actions;
use App\Domain\Actions\InvocationKeys;
use App\Domain\Actions\Result;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Actions\CancelForTradesman;
use App\Domain\Appointments\Actions\CancelMistakenAppointment;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\CallRiskTypes;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\DraftCustomerMessage\Dictation\DictationCheck;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\OfferAppointment\OfferedTimeText;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Person;
use App\Domain\Proposals\Commands\CancelForTradesman\CancelForTradesmanCommand;
use App\Domain\Proposals\Commands\Chain\ChainCommand;
use App\Domain\Proposals\Commands\EndedTimeMessage\EndedTimeMessageCommand;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Zrušení termínu z věty řemeslníka (#1602, story #1597 UC-4): `cancel_appointment(said, appointment_id, text, claims)`.
 * Domluvený termín se zruší, nabídka čekající na zákazníka se uvolní; zrušení je stav, nic se nemaže.
 *
 * - Zákazník se to má dozvědět („Nováka ve středu zruš, nestihnu to“): `text` je zpráva zákazníkovi se zástupným místem
 *   času ({@see OfferedTimeText}) a brána volání rozhodne jako zrušení ({@see CancelForTradesman}, na potvrzení, dokud
 *   řemeslník oblast nepovolí; zakladatel 25. 11. 2026: „Karta bez Face ID (Doporučeno)“). Bez povolení vznikne karta
 *   ({@see self::defer()}) s řetězem zrušení a zprávy; zpráva odejde, jen když zrušení prošlo.
 * - Omyl, o kterém zákazník neví („to jsem zapsal omylem“): `text` null, Bára termín zruší sama na jeho výslovný pokyn,
 *   bez zprávy ({@see CancelMistakenAppointment}, zakladatel 25. 11. 2026: „Sama na výslovný pokyn (Doporučeno)“) a
 *   v deníku zůstane krok `CancelAppointmentStep`.
 *
 * Který termín myslí a jestli o něm zákazník ví, posoudí model z rozhovoru a z čtecích nástrojů (ADR 0041; víc termínů a
 * nejasná věta jsou jeho otázka). Kód hlídá jeho slova ({@see HisWordsInTurn}), termín ve firmě tahu, stav a začátek
 * (proběhlý termín zrušit nejde; zrušený oznámí jako zrušený), dosažitelnost zákazníka a zprávu proti jeho slovům
 * ({@see DictationCheck}). Jen režim řemeslníka: řemeslník a zákazník nesdílejí nástroje (`ToolModeSidesTest`).
 *
 * TODO(#1600): mobil zatím kartu ukáže jen větou karty, proto nese celé znění zprávy.
 */
final readonly class CancelAppointmentTool implements CallRiskTypes
{
    public const string NAME = 'cancel_appointment';

    private const string DESCRIPTION = 'Zruší termín, když ti řemeslník v téhle zprávě výslovně řekne, ať ho zrušíš („Nováka ve středu zruš, nestihnu to“, „to jsem zapsal omylem“). Domluvený termín se zruší, nabídka, která čeká na zákazníka, se stáhne. '
        .'Termín najdi přes get_day_schedule, get_week_schedule nebo get_record a pošli jeho appointment_id; když jeho slovům sedí víc termínů, nevolej to a zeptej se, který myslí. Když jen přemýšlí nahlas, nevolej to. '
        .'Když se to má zákazník dozvědět, napiš do text zprávu zákazníkovi: odejde pod jeho jménem jako jeho vlastní, v 1. osobě, krátce a slušně, nic, co neřekl, nepřidávej. Místo dne a hodiny dej do textu {time:1}, kód tam doplní čas termínu i s předložkou; den, datum, hodinu ani předložku před {time:1} sama nepiš. Do claims dej jeho zprávy, o které se zpráva opírá. Vznikne karta: termín se zruší a zpráva odejde, až ji schválí. '
        .'Text null a claims prázdné pošli jen tehdy, když termín zapsal omylem a zákazník o něm nic nedostal (třeba ho zapsal jako domluvený a není to pravda): zrušíš ho hned bez zprávy. Když nevíš, jestli o něm zákazník ví, zeptej se: „Má mu to přijít zprávou, nebo o tom neví?“';

    private const string SAID_DESCRIPTION = 'Jeho věta nebo část věty, ve které říká, ať termín zrušíš, doslova z jeho zprávy, jak ji napsal. Nic nepřidávej.';

    public const string NOT_CANCELLED = 'Nic se nezrušilo. ';

    public const string NOT_FOUND = self::NOT_CANCELLED.'Takový termín nenajdu. Najdi ho přes get_day_schedule, get_week_schedule nebo get_record a pošli jeho appointment_id.';

    /** Termín skončil dřív (zákazník ho zrušil, stáhl, uvolnil se); `%s` je JSON se stavem a důvodem konce. */
    public const string ENDED = self::NOT_CANCELLED.'Ten termín už zrušený je, nebo už neplatí: %s. Řekni mu po pravdě, že je zrušený; znovu ho rušit nejde.';

    public const string STARTED = self::NOT_CANCELLED.'Ten termín už začal nebo proběhl, zrušit ho nejde. Řekni mu to.';

    public const string AWAITS_HIM = self::NOT_CANCELLED.'Tenhle termín čeká na jeho odpověď (žádost zákazníka), zrušit ho nejde. Když ho chce odmítnout, zapiš to na kartu žádosti přes answer_appointment_card.';

    public const string UNREACHABLE = self::NOT_CANCELLED.'Tomuhle zákazníkovi teď nemáš kam napsat, karta nevznikla. Řekni mu to a nabídni, že termín zrušíš bez zprávy (text null), až mu dá vědět sám.';

    public const string CANCELLED = 'Termín je zrušený bez zprávy, zákazník nic nedostal. Řekni mu, který termín jsi zrušila (kdy přesně), a že to jde vrátit. Termín: %s';

    public const string ALREADY_CANCELLED = 'Termín už je z téže zprávy zrušený, nic dalšího se nezměnilo. Termín: %s';

    /** TODO(#1446): s povolením oblasti termínů zrušit a poslat zprávu rovnou; zprávu na pokyn řemeslníka dnes odešle jen schválená karta. */
    public const string NO_DIRECT_MESSAGE = self::NOT_CANCELLED.'Termín pořád platí a zákazníkovi nic neodešlo: zrušení se zprávou zákazníkovi jde zatím jen přes kartu, kterou schválí, a bez ní ho provést neumím. Řekni mu to po pravdě; když o termínu zákazník neví, můžeš ho zrušit bez zprávy (text null).';

    public const string NOT_HIS_WORDS = HisWordsInTurn::NOT_HIS_WORDS;

    /** Věta karty podle stavu termínu: komu, jaký termín a znění zprávy; ženský, mužský tvar. */
    public const array CARD = [
        'agreed' => ['Komu: %1$s. Zruším domluvený termín %2$s a napsala bych takhle: „%3$s“ Můžu to poslat?', 'Komu: %1$s. Zruším domluvený termín %2$s a napsal bych takhle: „%3$s“ Můžu to poslat?'],
        'awaiting_customer' => ['Komu: %1$s. Stáhnu nabídku termínu %2$s a napsala bych takhle: „%3$s“ Můžu to poslat?', 'Komu: %1$s. Stáhnu nabídku termínu %2$s a napsal bych takhle: „%3$s“ Můžu to poslat?'],
    ];

    /** Zákazník bez jména i identifikátoru; v kartě stojí samostatně. */
    private const string UNNAMED = 'zákazník';

    public function __construct(private Actions $actions, private ClaimKinds $claims, private HisWordsInTurn $words) {}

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
                'text' => ['type' => ['string', 'null'], 'description' => 'Zpráva pro zákazníka s {time:1} místo dne a hodiny; null jen u omylu, o kterém zákazník neví.'],
                'claims' => [
                    'type' => 'array',
                    // Stejný strop jako `draft_customer_message`: kontrola je táž.
                    'maxItems' => 10,
                    'description' => 'O co se zpráva opírá: jeho zprávy. U text null prázdné.',
                    'items' => ['anyOf' => array_map(fn (ClaimKind $kind) => $kind->schema(), $this->claims->side(tradesman: true))],
                ],
            ],
            'required' => ['said', 'appointment_id', 'text', 'claims'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Třída rizika omylu bez zprávy (ADR 0041): volná za uživatele, zákazníkovi nikdy. */
    public function riskType(): string
    {
        return CancelMistakenAppointment::class;
    }

    /** Se zprávou zákazníkovi je to zrušení na potvrzení, dokud řemeslník oblast termínů nepovolí. */
    public function callRiskTypes(ToolCall $call): array
    {
        return self::tellsCustomer($call) ? [CancelForTradesman::class] : [];
    }

    /** Zákazník zakázky termínu z `appointment_id`, nikdy argument modelu. */
    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        $id = self::appointmentId($call);

        return $id === null ? null : CompanyContext::run($turn->companyId, fn (): ?string => ($job = Appointment::query()->find($id)?->job_id) === null ? null : JobCustomer::of($job));
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    /** Karta se zprávou: řetěz zrušení a zprávy, nebo instruktivní výsledek, proč karta nevznikla. */
    public function defer(ToolCall $call, ToolRun $run): Deferral|ToolOutcome
    {
        $card = $this->checked($call, $run) ?? CompanyContext::run($run->turn->companyId, fn (): array|string => $this->card($call, $run));
        if (is_string($card)) {
            return ToolOutcome::error($card);
        }
        [$deferral, $message] = $card;

        return app(DictationCheck::class)->refusal($call, $run, $message) ?? $deferral;
    }

    /** Omyl bez zprávy; zrušení se zprávou provede jen schválená karta. */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        if (self::tellsCustomer($call)) {
            return ToolOutcome::error(self::NO_DIRECT_MESSAGE);
        }
        $appointment = $this->checked($call, $run) ?? CompanyContext::run($run->turn->companyId, fn (): Appointment|string => $this->open($call));
        if (is_string($appointment)) {
            return ToolOutcome::error($appointment);
        }
        $key = InvocationKeys::fromMessage('mistaken_appointment', $run->turn->lastInput(), $appointment->id);
        $result = $this->actions->run($run->actor(), new CancelMistakenAppointment($appointment->id, $appointment->version), $key);
        if (! $result->ok()) {
            return ToolOutcome::fromAction($result, $this->refused($result));
        }

        return ToolOutcome::fromAction($result, sprintf($result->replayed ? self::ALREADY_CANCELLED : self::CANCELLED, $this->summary($run, $result)));
    }

    /** Jsou to doslova jeho slova? `null` = ano, jinak text pro model. */
    private function checked(ToolCall $call, ToolRun $run): ?string
    {
        $said = $call->input['said'] ?? null;

        return is_string($said) && $this->words->messages($run, trim($said)) !== null ? null : self::NOT_HIS_WORDS;
    }

    /** Termín z volání, který jde zrušit, nebo text pro model, proč ne; čte v kontextu firmy tahu. */
    private function open(ToolCall $call): Appointment|string
    {
        $id = self::appointmentId($call);
        $appointment = $id === null ? null : Appointment::query()->find($id);

        return match (true) {
            $appointment === null => self::NOT_FOUND,
            in_array($appointment->state, [AppointmentState::Cancelled, AppointmentState::Released], true) => sprintf(self::ENDED, json_encode(['state' => $appointment->state->value, 'end_reason' => $appointment->end_reason?->value], JSON_THROW_ON_ERROR)),
            $appointment->state === AppointmentState::AwaitingTradesman => self::AWAITS_HIM,
            $appointment->startsAt() <= CarbonImmutable::now() => self::STARTED,
            default => $appointment,
        };
    }

    /**
     * Karta s řetězem zrušení a zprávy a znění zprávy s časem, nebo instruktivní chyba.
     *
     * @return array{Deferral, string}|string
     */
    private function card(ToolCall $call, ToolRun $run): array|string
    {
        $appointment = $this->open($call);
        if (is_string($appointment)) {
            return $appointment;
        }
        $customer = Person::query()->find(JobCustomer::of($appointment->job_id));
        $room = $customer === null ? null : RoomCustomer::roomIdOfPerson($customer->id);
        if ($customer === null || $room === null || app(CustomerOutbox::class)->offer($room)->replyChannel === null) {
            return self::UNREACHABLE;
        }
        $timezone = TradesmanCalendar::timezone($run);
        $draft = is_string($call->input['text'] ?? null) ? trim($call->input['text']) : '';
        $text = OfferedTimeText::card($draft, $appointment->startsAt(), $timezone, $violation);
        if ($text === null) {
            return self::NOT_CANCELLED.$violation;
        }
        // `open()` pustí jen domluvený termín a nabídku čekající na zákazníka; jiný stav se sem nedostane.
        $gender = app(AssistantPersonas::class)->of($run->turn->companyId)->gender;
        // TODO(#296): věta je kopie osobních údajů v obsahu návrhu; výmaz člověka ji musí smazat.
        $sentence = sprintf($gender->pick(...(self::CARD[$appointment->state->value] ?? self::CARD['agreed'])), $customer->shownName() ?? self::UNNAMED, SpokenTime::on($appointment->startsAt(), $timezone), $text);

        return [new Deferral(new SubjectRef(RoomSubject::NAME, $room), $sentence, new CommandCall(ChainCommand::NAME, ['steps' => [
            ['type' => CancelForTradesmanCommand::NAME, 'input' => CancelForTradesmanCommand::input($appointment->id, $appointment->version)],
            ['type' => EndedTimeMessageCommand::NAME, 'input' => EndedTimeMessageCommand::input($appointment->id, $text)],
        ]])), $text];
    }

    /** Proč se nic nezrušilo, po pravdě; termín, který mezitím skončil nebo začal, řekne svůj stav. */
    private function refused(Result $result): string
    {
        return match ($result->rejectionCode('')) {
            CancelForTradesman::ENDED => sprintf(self::ENDED, json_encode(['state' => $result->data['state'] ?? null, 'end_reason' => $result->data['end_reason'] ?? null], JSON_THROW_ON_ERROR)),
            CancelForTradesman::STARTED => self::STARTED,
            'transition_not_allowed' => self::AWAITS_HIM,
            default => self::NOT_CANCELLED.(string) $result->reason,
        };
    }

    /** Zrušený termín pro model: id, stav a čas v pásmu firmy. */
    private function summary(ToolRun $run, Result $result): string
    {
        $timezone = TradesmanCalendar::timezone($run);
        $at = fn (string $key): ?string => is_int($result->data[$key] ?? null) ? IsoTimeRange::instantIn(CarbonImmutable::createFromTimestampUTC($result->data[$key]), $timezone) : null;

        return json_encode(['appointment_id' => $result->data['appointment_id'] ?? null, 'state' => $result->data['state'] ?? null, 'starts_at' => $at('starts_unix'), 'ends_at' => $at('ends_unix')], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /** Zpráva zákazníkovi ve volání: `text` jiný než null (i prázdný, ten pak karta odmítne). */
    private static function tellsCustomer(ToolCall $call): bool
    {
        return ($call->input['text'] ?? null) !== null;
    }

    private static function appointmentId(ToolCall $call): ?string
    {
        $id = $call->input['appointment_id'] ?? null;

        return is_string($id) && Str::isUuid($id) ? strtolower($id) : null;
    }
}
