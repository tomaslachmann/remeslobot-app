<?php

namespace App\Domain\Assistant\Modes\Tradesman\Writing;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\InitiatedMessage\Writing\CustomerWriting;
use App\Domain\Assistant\Outgoing\InstructedMessage\InstructedMessageChannel;
use App\Domain\Assistant\Tools\DraftCustomerMessage\DraftCustomerMessageTool;
use App\Domain\Assistant\Tools\PendingNotice;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\Recipient\CustomerRecipient;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WriteCustomer\OwnTextAgreement;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText\OwnTextReply;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\ReachableRoom;
use LogicException;

/**
 * Bára píše zákazníkovi z rozhovoru s řemeslníkem (#1997): doptání nebo vzkaz na jeho pokyn svými slovy, pod dohodou
 * o zprávách (zakladatel 13. 12. 2026: „ano? to je clekem core feunkionalita báry proč by to neměla umět ?“). Příjemce
 * je z databáze jako u karty se zněním ({@see CustomerRecipient}: `room_id`, `person_id`, číslo nebo celé jméno); kdo
 * ještě nenapsal, dostane místnost na zapsaný kontakt ({@see ReachableRoom::open()}).
 *
 * Původ podle pokynu (zakladatel 16. 12. 2026: „Na můj pokyn odejde hned (Doporučeno)“; jak to model řekne, rozhodl
 * orchestrátor 16. 12. 2026): s `on_instruction` (řemeslník to v rozhovoru výslovně řekl) jde zpráva s původem
 * `tradesman`, odejde hned, bez tichých hodin a mimo strop zahajovaných zpráv; bez něj jde jako zpráva z vlastní iniciativy
 * s původem `assistant` a drží ji tiché hodiny i strop jako u Hlídače. Zákaz kontaktu, „nikdy nezahajuj“ a „mluvím jen já“
 * platí vždy. Pojistky čte {@see TradesmanStops}.
 *
 * Co mu Bára předává z jeho slov (cenu, termín, co slíbil), opře polem `tradesman_message_ids` o jeho zprávy z tohoto
 * tahu a kontrola tvrzení je dostane jako podklad `tradesman_said` ({@see TradesmanSaid}, #1997 díl 2c); co v nich není, neodejde.
 *
 * Tah zprávou nekončí: nejvýš jedna zpráva témuž zákazníkovi za tah, pak Bára řemeslníkovi řekne, co napsala; oznámení
 * navíc nevzniká. Když dohoda o zprávách říká „zeptej se“ (nebo žádná není) a když zpráva z vlastní iniciativy narazí na
 * tiché hodiny nebo strop, vznikne z téhož ověřeného znění karta ({@see needsApproval()}, #2072). Zákaz kontaktu, „nikdy
 * nezahajuj“ a „mluvím jen já“ kartu nemají: nic neodejde a Bára to řemeslníkovi řekne (zakladatel 17. 12. 2026: „Nic,
 * řekne Vám to (Doporučeno)“; zákaz se ruší změnou pravidla, ne schválením karty). Totéž platí při schválení karty, když
 * zákaz přišel mezitím ({@see OwnTextReply::refusal()}).
 */
final readonly class TradesmanWriting implements CustomerWriting
{
    /** Pole, kterým model řekne, že zprávu píše na výslovný pokyn řemeslníka v tomhle rozhovoru. */
    public const string ON_INSTRUCTION = 'on_instruction';

    /**
     * Pole s id jeho zpráv z tohoto tahu, o které se zpráva opírá (#1997 díl 2c). Jméno je jiné než tvrzení `tradesman_said`
     * u `draft_customer_message` (`{kind, conversation_entry_id}`), ať model dva tvary nesplete (review #2061).
     */
    public const string MESSAGE_IDS = 'tradesman_message_ids';

    /** TODO(#746): nový text pro model bez evalu (i všechny texty níž). */
    public const string BRIEF = 'V rozhovoru s řemeslníkem píšeš, když ti řekne, ať se zákazníkovi ozveš, se ho na něco zeptáš nebo mu něco vyřídíš („ozvi se mu, ať pošle fotky“, „napiš jí, že přijdu zítra v osm“), nebo když se ho potřebuješ sama doptat na údaj, který chybí. Co mu předáváš z jeho slov (cenu, termín, co slíbil), opři v tradesman_message_ids o jeho zprávy z tohoto tahu. Zákazníka urči jistě (person_id, room_id z jeho zprávy, číslo nebo celé jméno v 1. pádě). Témuž zákazníkovi pošleš nejvýš jednu zprávu za tah a pak řemeslníkovi v odpovědi řekni, co jsi napsala nebo na co ses zeptala. Když ti vzkaz diktuje jeho jménem nebo chce znění před odesláním vidět, použij místo toho draft_customer_message. Když řekne „pošli mu to e-mailem“, dej kanál do channel.';

    public const string ON_INSTRUCTION_DESCRIPTION = 'Jen v rozhovoru s řemeslníkem. true, když ti v tomhle rozhovoru výslovně řekl, ať zákazníkovi napíšeš nebo se ho zeptáš: zpráva odejde hned i večer. Když se doptáváš z vlastní iniciativy, vynech: zpráva pak čeká na okno zpráv a drží denní strop.';

    public const string MESSAGE_IDS_DESCRIPTION = 'Jen v rozhovoru s řemeslníkem. id jeho zpráv z tohoto tahu (pole id u vstupu), ve kterých ti řekl, co zákazníkovi předáváš: cenu, termín, dostupnost nebo co slíbil. Kontrola pak zprávu porovná i s jeho slovy a co v nich není, neodejde. Doptání bez jeho údaje to nepotřebuje, pak vynech.';

    public const string SENT = 'Zpráva je zařazená a zákazníkovi odejde hned. Pokračuj a v odpovědi řemeslníkovi krátce řekni, co jsi zákazníkovi napsala nebo na co ses ho zeptala.';

    public const string SILENT = 'S tímhle zákazníkem mluví jen řemeslník (režim „mluvím jen já“), tak mu nepíšeš, nic neodešlo. Řekni to řemeslníkovi: zákazníkovi může napsat sám.';

    public const string REFUSED = 'Zákazník nechce, abys mu psala, nic neodešlo. Řekni to řemeslníkovi: zákazníkovi může napsat sám.';

    public const string NEVER = 'Podle dohody s řemeslníkem tomuhle zákazníkovi sama nepíšeš, nic neodešlo. Řekni mu to: zákazníkovi může napsat sám, nebo dohodu změnit.';

    public const string ALREADY = 'Tomuhle zákazníkovi jsi v tomhle tahu už napsala, druhá zpráva neodejde. Co chceš doplnit, řekni řemeslníkovi.';

    /** Druhé volání témuž zákazníkovi, když první zpráva tahu čeká na souhlas (#2072). */
    public const string ALREADY_PENDING = 'Tomuhle zákazníkovi jsi v tomhle tahu už připravila zprávu a ta čeká na souhlas řemeslníka, zákazníkovi zatím nic neodešlo a druhá zpráva neodejde. Řekni řemeslníkovi, co jsi připravila a že to odejde, až to potvrdí; co chceš doplnit, řekni mu taky.';

    public const string AFTER_CANDIDATES = 'Nic neodešlo. Sedí-li jeho věta na jediného kandidáta, pošli to znovu s jeho person_id. Když je jich víc nebo věta nesedí, zeptej se řemeslníka, koho myslí.';

    public const string CONFLICT = 'Nic neodešlo: room_id a person_id nebo jméno neukazují na téhož člověka. Pošli to znovu jen s jedním z nich, s tím, které sedí na to, koho myslí řemeslník.';

    public const string ROOM_NOBODY = 'Nic neodešlo: room_id neurčuje žádného zákazníka firmy. Urči ho jinak (person_id, číslo nebo celé jméno), nebo se zeptej řemeslníka, koho myslí.';

    public const string UNREACHABLE = 'Tomuhle člověku teď nemáš kam napsat, nic neodešlo. Řekni to řemeslníkovi a nabídni mu, co jde, třeba číslo přes get_person_contact.';

    /** `%s` je důvod odchozích zpráv. */
    public const string NOT_SENT = 'Zpráva zákazníkovi neodešla: %s Řekni to řemeslníkovi; když to má zákazník dostat, připrav to na kartu se zněním (draft_customer_message).';

    /** Kolik lidí se stejným jménem model dostane na výběr (stejně jako `draft_customer_message`). */
    private const int CANDIDATES = 5;

    /** Text ke každému kódu obsloužení zákazníka v tahu ({@see TradesmanStops::handedTo()}). */
    private const array HANDED = [
        TradesmanStops::HANDED_MESSAGE => self::ALREADY,
        TradesmanStops::HANDED_CARD => self::ALREADY_PENDING,
    ];

    /** Text ke každému kódu zákazu ({@see TradesmanStops::forbidden()}). */
    private const array REFUSALS = [
        TradesmanStops::REFUSED => self::REFUSED,
        TradesmanStops::NEVER => self::NEVER,
    ];

    public function __construct(private TradesmanStops $stops) {}

    public function name(): string
    {
        return AssistantMode::Tradesman->value;
    }

    public function brief(): string
    {
        return self::BRIEF;
    }

    public function fields(): array
    {
        return [
            ...DraftCustomerMessageTool::recipientFields(),
            self::ON_INSTRUCTION => ['type' => 'boolean', 'description' => self::ON_INSTRUCTION_DESCRIPTION],
            // Strop jako u tvrzení diktátu (`draft_customer_message`): každá zpráva zvětší data kontroly.
            self::MESSAGE_IDS => ['type' => 'array', 'maxItems' => 10, 'items' => ['type' => 'string'], 'description' => self::MESSAGE_IDS_DESCRIPTION],
        ];
    }

    public function channel(): string
    {
        return InstructedMessageChannel::NAME;
    }

    /** Zákazníka určí až volání ({@see target()}); tah řemeslníka zákazníka nemá. */
    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    /** Strop je na zákazníka, ne na tah: hlídá ho {@see refusal()}, až je příjemce známý. */
    public function already(ToolRun $run): ?ToolOutcome
    {
        return null;
    }

    public function target(ToolCall $call, ToolRun $run): array|ToolOutcome
    {
        $found = CustomerRecipient::of($call, self::CANDIDATES, self::CONFLICT);
        if ($found instanceof ToolOutcome) {
            return $found;
        }
        [$person, $candidates] = $found;
        if ($person === null) {
            // Místnost bez člověka (cizí, neexistující, skryté číslo) nikoho neurčuje; jinak nikdo nebo kandidáti podle jména.
            return isset($call->input['room_id'])
                ? ToolOutcome::error(self::ROOM_NOBODY)
                : PersonTargets::unresolved(WriteCustomerTool::NAME, $candidates, self::AFTER_CANDIDATES)->touching(...PersonTargets::addresses($candidates));
        }
        $room = app(ReachableRoom::class)->open($run->actor(), $person->id, $run->idempotencyKey);

        return $room === null
            ? (new ToolOutcome(self::UNREACHABLE))->touching(...PersonTargets::addresses([$person]))
            : ['room_id' => $room, 'person_id' => $person->id, 'job_id' => null];
    }

    public function noChannel(): string
    {
        return self::UNREACHABLE;
    }

    /**
     * Druhá zpráva témuž zákazníkovi v tahu (i karta), „mluvím jen já“, zákaz kontaktu a „nikdy nezahajuj“. Představení
     * hlídá nástroj pro všechny režimy stejně (`OpeningCheck`) a platí pro odeslání i kartu. Tiché hodiny, strop a dohoda
     * zprávu neodmítnou, jen ji pošlou ke schválení ({@see needsApproval()}).
     */
    public function refusal(ToolCall $call, ToolRun $run, array $target, ?string $topic): ?string
    {
        $room = $target['room_id'];
        $handed = $this->stops->handedTo($run, $room);
        if ($handed !== null) {
            return self::HANDED[$handed] ?? throw new LogicException("Kód obsloužení {$handed} nemá text pro tah řemeslníka.");
        }
        if (CustomerStop::silent($room, allowedWhenSilent: false) !== null) {
            return self::SILENT;
        }
        $code = $this->stops->forbidden($room, $topic);

        return $code === null ? null : self::REFUSALS[$code] ?? throw new LogicException("Kód odmítnutí {$code} nemá text pro tah řemeslníka.");
    }

    /** Tah řemeslníka větu o představení v kontextu nemá: dostane ji od nástroje. */
    public function openingInContext(): bool
    {
        return false;
    }

    /**
     * Ke schválení jde zpráva z vlastní iniciativy mimo okno zpráv nebo nad denním stropem ({@see TradesmanStops::ownInitiative()})
     * a každá zpráva, kterou dohoda o zprávách (nebo přísnější dohoda tématu) sama nedovolí ({@see OwnTextAgreement::refusal()}).
     * Pravidla jsou z kontejneru až při volání jako výš.
     */
    public function needsApproval(ToolCall $call, ToolRun $run, array $target, ?string $topic): bool
    {
        $room = $target['room_id'];

        return ($this->origin($call) === InitiatedBy::Tradesman ? null : $this->stops->ownInitiative($room)) !== null
            || app(OwnTextAgreement::class)->refusal($run, $room, $target['person_id'], $topic) !== null;
    }

    /**
     * Jeho zprávy z tohoto tahu, na které volání odkázalo, s příjemcem zprávy ({@see TradesmanSaid}); z kontejneru až při
     * volání jako pravidla výš.
     */
    public function facts(ToolCall $call, ToolRun $run, array $target): array|string
    {
        $ids = $call->input[self::MESSAGE_IDS] ?? [];

        return app(TradesmanSaid::class)->of($run, is_array($ids) ? array_values(array_filter($ids, is_string(...))) : [], $target['person_id']);
    }

    public function origin(ToolCall $call): InitiatedBy
    {
        return ($call->input[self::ON_INSTRUCTION] ?? false) === true ? InitiatedBy::Tradesman : InitiatedBy::Assistant;
    }

    public function notSent(): string
    {
        return self::NOT_SENT;
    }

    public function queued(): string
    {
        return self::SENT;
    }

    public function endsTurn(): bool
    {
        return false;
    }

    /** Co napsala, řekne Bára řemeslníkovi v odpovědi; oznámení navíc nevzniká. */
    public function notice(ToolCall $call, ToolRun $run, ?string $topic): ?PendingNotice
    {
        return null;
    }
}
