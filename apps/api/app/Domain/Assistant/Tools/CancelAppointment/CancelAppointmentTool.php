<?php

namespace App\Domain\Assistant\Tools\CancelAppointment;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Tradesman\Writing\CustomerBans;
use App\Domain\Assistant\Outgoing\Dictated\FilledTime;
use App\Domain\Assistant\Outgoing\Dictated\TimeOrigin;
use App\Domain\Assistant\Tools\AttemptFailure;
use App\Domain\Assistant\Tools\CancelMistakenAppointment\CancelMistakenAppointmentTool;
use App\Domain\Assistant\Tools\CardByAgreement\CardByAgreement;
use App\Domain\Assistant\Tools\CustomerVoice\CustomerVoice;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\DraftCustomerMessage\Dictation\DictationCheck;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\OfferAppointment\OfferedTimeText;
use App\Domain\Assistant\Tools\OwnAttemptLimit;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Person;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\CancelForTradesman\CancelForTradesmanCommand;
use App\Domain\Proposals\Commands\CancelWithoutMessage\CancelWithoutMessageCommand;
use App\Domain\Proposals\Commands\Chain\ChainCommand;
use App\Domain\Proposals\Commands\EndedTimeMessage\EndedTimeMessageCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rooms\Outbound\ReachableRoom;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\SpokenTime;

/**
 * Zrušení termínu se zprávou zákazníkovi z věty řemeslníka (#1602, story #1597 UC-4): `cancel_appointment(said,
 * appointment_id, text, claims)`. Řemeslník řekne „Nováka ve středu zruš, nestihnu to“ a Bára založí kartu se zněním
 * zprávy (zakladatel 25. 11. 2026: „Karta bez Face ID (Doporučeno)“). Po schválení řetěz termín zruší (domluvený)
 * nebo stáhne (nabídka čekající na zákazníka) a pak odešle zprávu; když zrušení selže, zpráva neodejde. S platnou dohodou
 * o termínech kartu hned schválí dohoda ({@see CardByAgreement}, #1613 část C) a provede se tentýž řetěz jako po ťuknutí.
 *
 * Třída rizika je založení návrhu ({@see RaiseProposal}) jako u `offer_appointment`: nástroj jen založí kartu, zruší a
 * napíše až schválení, takže režim řemeslníka zákazníkovi sám nepíše (invariant §1.3, `TradesmanModeTest`). Třídu
 * rizika samotného zrušení nese krok řetězu ({@see CancelForTradesmanCommand}, `RiskClassListTest`). Omyl, o kterém
 * zákazník neví, je jiný nástroj se svou třídou ({@see CancelMistakenAppointmentTool}, review #1792 S1).
 * Který termín myslí, posoudí model (ADR 0041); kód hlídá jeho slova ({@see HisWordsInTurn}), termín, stav a začátek
 * ({@see CancellableAppointment}), dosažitelnost zákazníka ({@see ReachableRoom}), čas ve zprávě ({@see OfferedTimeText})
 * a zprávu proti jeho slovům ({@see DictationCheck}). Jen režim řemeslníka.
 *
 * U zákazníka se zákazem ({@see CustomerBans}) zrušení proběhne bez zprávy (zakladatel 21. 12. 2026). Zákaz od řemeslníka:
 * po zrušení vznikne otázka, jestli má tahle jedna zpráva odejít ({@see CancelWithoutMessageCommand}, zakladatel
 * 22. 12. 2026). Zákaz kontaktu, který si vyžádal zákazník: jen zrušení ({@see CancelForTradesmanCommand}), zpráva neodejde
 * nikdy a Bára oznámí, že mu má dát vědět řemeslník. Která z nich karta je, říká její příkaz, takže obnovený tah řekne totéž.
 *
 * Věta nad kartou říká jen komu a který termín; znění zprávy a čas rušeného termínu ukáže karta (#1600, #1978).
 */
final readonly class CancelAppointmentTool implements OwnAttemptLimit
{
    public const string NAME = 'cancel_appointment';

    private const string DESCRIPTION = 'Zruší termín a napíše o tom zákazníkovi, když ti řemeslník v téhle zprávě výslovně řekne, ať ho zrušíš („Nováka ve středu zruš, nestihnu to“). Domluvený termín se zruší, nabídka, která čeká na zákazníka, se stáhne. Vznikne karta se zprávou: termín se zruší a zpráva odejde, až ji schválí on, nebo hned dohoda o termínech. '
        .'Termín najdi přes get_day_schedule, get_week_schedule nebo get_record a pošli jeho appointment_id; když jeho slovům sedí víc termínů, nevolej to a zeptej se, který myslí. Když jen přemýšlí nahlas, nevolej to. '
        .'text je tvoje zpráva zákazníkovi, krátce a slušně, nic, co neřekl, nepřidávej. '.CustomerVoice::NO_OPENING.' Místo dne a hodiny dej do textu {time:1}, kód tam doplní čas termínu i s předložkou; den, datum, hodinu ani předložku před {time:1} sama nepiš. Do claims dej jeho zprávy, o které se zpráva opírá. '
        .'Když termín zapsal omylem a zákazník o něm nic neví, volej '.CancelMistakenAppointmentTool::NAME.'.';

    private const string SAID_DESCRIPTION = 'Jeho věta nebo část věty, ve které říká, ať termín zrušíš, doslova z jeho zprávy, jak ji napsal. Nic nepřidávej.';

    public const string UNREACHABLE = CancellableAppointment::NOT_CANCELLED.'Tomuhle zákazníkovi teď nemáš kam napsat, nic se nepřipravilo. Řekni mu to a nabídni, že termín zrušíš bez zprávy ('.CancelMistakenAppointmentTool::NAME.'), až mu dá vědět sám.';

    public const string READY = 'Termín zatím platí a zákazníkovi nic neodešlo: až to řemeslník schválí, termín se zruší a zpráva odejde.';

    /** Karta zrušení čeká a zákazníkovi Bára podle řemeslníka sama nepíše; na zprávu se ptá až výsledek zrušení. */
    public const string READY_SILENT = 'Termín zatím platí: zruší se, až to řemeslník potvrdí. Zákazníkovi se zrušením nic neodejde, podle řemeslníka mu sama nepíšeš. Teď jde jen o zrušení; jestli má zákazník dostat zprávu, je otázka až po něm.';

    /** Karta zrušení čeká a zákazník si zprávy nepřeje; za ní {@see self::REFUSED}. */
    public const string READY_REFUSED = 'Termín zatím platí: zruší se, až to řemeslník potvrdí.';

    /** Za výsledek zrušení u zákazníka, který si zprávy nepřeje: oznámení, ne otázka. */
    public const string REFUSED = 'Zákazníkovi o zrušení nic neodejde ani na pokyn řemeslníka: sám požádal, abys mu nepsala. Řekni řemeslníkovi, ať mu dá vědět sám.';

    private const string FAILED = 'Nepodařilo se to připravit';

    public const string NOT_HIS_WORDS = HisWordsInTurn::NOT_HIS_WORDS;

    /** Věta karty podle stavu termínu: komu a jaký termín; znění zprávy ukáže karta. */
    public const array CARD = [
        'agreed' => 'Komu: %1$s. Zruším domluvený termín %2$s. Můžu to poslat?',
        'awaiting_customer' => 'Komu: %1$s. Stáhnu nabídku termínu %2$s. Můžu to poslat?',
    ];

    /** Věta karty zrušení bez zprávy, když Bára podle řemeslníka zákazníkovi sama nepíše, podle stavu termínu. */
    public const array CARD_SILENT = [
        'agreed' => 'Zákazník: %1$s. Zruším domluvený termín %2$s, zákazníkovi teď nic nenapíšu. Můžu to zrušit?',
        'awaiting_customer' => 'Zákazník: %1$s. Stáhnu nabídku termínu %2$s, zákazníkovi teď nic nenapíšu. Můžu ji stáhnout?',
    ];

    /** Věta karty zrušení u zákazníka, který si zprávy nepřeje, podle stavu termínu. */
    public const array CARD_REFUSED = [
        'agreed' => 'Zákazník: %1$s. Zruším domluvený termín %2$s. Nechce, abych mu psala, dej mu prosím vědět sám. Můžu to zrušit?',
        'awaiting_customer' => 'Zákazník: %1$s. Stáhnu nabídku termínu %2$s. Nechce, abych mu psala, dej mu prosím vědět sám. Můžu ji stáhnout?',
    ];

    /** Otázka na jednu zprávu po zrušení, podle stavu, ve kterém termín byl; znění ukáže karta. */
    public const array NOTICE = [
        'agreed' => 'Komu: %1$s. Termín %2$s je zrušený a zákazník o tom ode mě neví. Mám mu výjimečně poslat tuhle jednu zprávu, nebo mu dáš vědět sám?',
        'awaiting_customer' => 'Komu: %1$s. Nabídka termínu %2$s je stažená a zákazník o tom ode mě neví. Mám mu výjimečně poslat tuhle jednu zprávu, nebo mu dáš vědět sám?',
    ];

    /** Zákazník bez jména i identifikátoru; v kartě stojí samostatně. */
    private const string UNNAMED = 'zákazník';

    public function __construct(private Actions $actions, private Proposals $proposals, private ClaimKinds $claims, private HisWordsInTurn $words, private CardByAgreement $agreement) {}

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
                'text' => ['type' => 'string', 'minLength' => 1, 'description' => 'Zpráva pro zákazníka s {time:1} místo dne a hodiny; den, datum ani hodinu jinde v textu nepiš. '.CustomerVoice::ABOUT_HIM],
                'claims' => [
                    'type' => 'array',
                    'minItems' => 1,
                    // Stejný strop jako `draft_customer_message`: kontrola je táž.
                    'maxItems' => 10,
                    'description' => 'O co se zpráva opírá: jeho zprávy, aspoň jedna.',
                    'items' => ['anyOf' => array_map(fn (ClaimKind $kind) => $kind->schema(), $this->claims->side(tradesman: true))],
                ],
            ],
            'required' => ['said', 'appointment_id', 'text', 'claims'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Třída rizika je typ akce (ADR 0041): nástroj jen založí návrh, zruší a napíše až schválení. */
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
     * Karta s řetězem zrušení a zprávy, nebo instruktivní výsledek, proč karta nevznikla. Odmítnutí cesty před kontrolou
     * (termín, zákazník, zákaz) nese druh {@see AttemptFailure::Refusal} a pokus ze stropu společného nástrojům termínů
     * nespotřebuje (#2051); slovo, které neřekl, a čas mimo místo v textu jsou formální chyby modelu.
     */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        // Obnovený tah: karta pod tímto klíčem už je, druhá nevznikne.
        $raised = $this->actions->completed($run->actor(), RaiseProposal::class, $run->idempotencyKey);
        if ($raised !== null) {
            return $this->told($run, $raised);
        }
        $said = $call->input['said'] ?? null;
        if (! is_string($said) || $this->words->messages($run, trim($said)) === null) {
            return ToolOutcome::error(self::NOT_HIS_WORDS)->failedAs(AttemptFailure::Formal);
        }
        $card = $this->card($call, $run);
        if (! is_array($card)) {
            return is_string($card) ? ToolOutcome::error($card)->failedAs(AttemptFailure::Refusal) : $card;
        }
        [$deferral, $message, $time] = $card;
        $refused = $message === null || $time === null ? null : app(DictationCheck::class)->refusal($call, $run, $message, $time);
        if ($refused !== null) {
            return $refused;
        }

        return $this->told($run, $this->proposals->raise($run->actor(), $run->approval($call, $deferral)));
    }

    /**
     * Věta karty podle stavu termínu.
     *
     * @param  array<string, string>  $byState
     * @param  list<string>  $named
     */
    private static function sentence(array $byState, Appointment $appointment, array $named): string
    {
        return sprintf($byState[$appointment->state->value] ?? $byState['agreed'], ...$named);
    }

    /** Výsledek pro Báru podle příkazu založené karty: čekající zrušení se zprávou, bez ní, nebo se zákazem zákazníka. */
    private function told(ToolRun $run, Result $raised): ToolOutcome
    {
        $id = $raised->data['proposal_id'] ?? null;
        $command = is_string($id) ? CompanyContext::run($run->turn->companyId, fn (): mixed => data_get(Proposal::query()->find($id)?->payload, 'command.type')) : null;
        [$ready, $fact] = [CancelWithoutMessageCommand::NAME => [self::READY_SILENT, null], CancelForTradesmanCommand::NAME => [self::READY_REFUSED, self::REFUSED]][is_string($command) ? $command : ''] ?? [self::READY, null];
        $outcome = $this->agreement->outcome($run, $raised, $ready, self::FAILED);

        return $fact === null || $outcome->isError ? $outcome : $outcome->saying("{$outcome->text} {$fact}");
    }

    /**
     * Karta s řetězem zrušení a zprávy, znění zprávy s časem a čas rušeného termínu z kalendáře pro kontrolu proti jeho
     * slovům (fakt systému, #2064), nebo odmítnutí cesty (text), nebo formální chyba textu. U zákazníka, který si zprávy
     * nepřeje, karta jen zruší, zpráva ani její kontrola nejsou.
     *
     * @return array{Deferral, ?string, ?FilledTime}|string|ToolOutcome
     */
    private function card(ToolCall $call, ToolRun $run): array|string|ToolOutcome
    {
        $appointment = CancellableAppointment::open($call, $run->turn->companyId);
        if (is_string($appointment)) {
            return $appointment;
        }

        return CompanyContext::run($run->turn->companyId, fn (): array|string|ToolOutcome => $this->composed($call, $run, $appointment));
    }

    /** @return array{Deferral, ?string, ?FilledTime}|string|ToolOutcome */
    private function composed(ToolCall $call, ToolRun $run, Appointment $appointment): array|string|ToolOutcome
    {
        $customer = Person::query()->find(JobCustomer::of($appointment->job_id));
        if ($customer === null || ! app(ReachableRoom::class)->reaches($customer->id)) {
            return self::UNREACHABLE;
        }
        $timezone = TradesmanCalendar::timezone($run);
        $draft = is_string($call->input['text'] ?? null) ? trim($call->input['text']) : '';
        $text = OfferedTimeText::card($draft, $appointment->startsAt(), $timezone, $violation);
        if ($text === null) {
            return ToolOutcome::error(CancellableAppointment::NOT_CANCELLED.$violation)->failedAs(AttemptFailure::Formal);
        }
        // Zákazníkovi, který ještě nenapsal, založí místnost (předmět karty) až nad kartou, ve které jinak nic nechybí (#1926). Neprojde-li
        // pak kontrola diktátu nebo založení karty, místnost zůstane prázdná a další pokus použije tutéž.
        $room = app(ReachableRoom::class)->open($run->actor(), $customer->id, $run->idempotencyKey);
        if ($room === null) {
            return self::UNREACHABLE;
        }
        // `CancellableAppointment::open()` pustí jen domluvený termín a nabídku čekající na zákazníka.
        // TODO(#296): věta je kopie osobních údajů v obsahu návrhu; výmaz člověka ji musí smazat.
        $named = [$customer->shownName() ?? self::UNNAMED, SpokenTime::on($appointment->startsAt(), $timezone)];
        // Zákazníkovi se zákazem Bára nepíše, termín ale zruší a dohoda o termínech platí pro úkon dál (zakladatel
        // 21. 12. 2026: „Zrušit bez zpráv a zeptat se jestli mu má dát vědět, že má zákaz“).
        $banned = app(CustomerBans::class)->of($room, $appointment->job_id);
        $subject = new SubjectRef(RoomSubject::NAME, $room);
        if ($banned !== null && ! $banned['releasable']) {
            return [new Deferral($subject, self::sentence(self::CARD_REFUSED, $appointment, $named), new CommandCall(CancelForTradesmanCommand::NAME, CancelForTradesmanCommand::input($appointment, $timezone))), null, null];
        }
        $card = $banned === null
            ? new Deferral($subject, self::sentence(self::CARD, $appointment, $named), new CommandCall(ChainCommand::NAME, ['steps' => [
                ['type' => CancelForTradesmanCommand::NAME, 'input' => CancelForTradesmanCommand::input($appointment, $timezone)],
                ['type' => EndedTimeMessageCommand::NAME, 'input' => EndedTimeMessageCommand::input($appointment->id, $text)],
            ]]))
            : new Deferral($subject, self::sentence(self::CARD_SILENT, $appointment, $named), new CommandCall(CancelWithoutMessageCommand::NAME, CancelWithoutMessageCommand::input($appointment, $timezone, $text, self::sentence(self::NOTICE, $appointment, $named))));

        return [$card, $text, OfferedTimeText::filled($draft, $appointment->startsAt(), $timezone, TimeOrigin::Calendar)];
    }
}
