<?php

namespace App\Domain\Assistant\Modes\Tradesman\Writing;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\InitiatedMessage\Writing\CustomerWriting;
use App\Domain\Assistant\Outgoing\InstructedMessage\InstructedMessageChannel;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\DraftCustomerMessage\Dictation\DictationRoom;
use App\Domain\Assistant\Tools\PendingNotice;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\Recipient\CustomerRecipient;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WriteCustomer\OwnTextAgreement;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Jobs\Job;
use App\Domain\People\ReplyMode;
use App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText\OwnTextReply;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\ContactPerson\ContactThread;
use App\Domain\Rooms\Outbound\ReachableRoom;
use App\Domain\Rooms\RoomCustomer;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * Bára píše zákazníkovi z rozhovoru s řemeslníkem (#1997): doptání nebo vzkaz na jeho pokyn svými slovy, pod dohodou
 * o zprávách (zakladatel 13. 12. 2026: „ano? to je clekem core feunkionalita báry proč by to neměla umět ?“). Příjemce
 * je z databáze jako u karty se zněním ({@see CustomerRecipient}: `room_id`, `person_id`, číslo nebo celé jméno); kdo
 * ještě nenapsal, dostane místnost na zapsaný kontakt ({@see ReachableRoom::open()}). Kontaktní osobě, která píše do
 * místnosti zákazníka, jde zpráva v ní ({@see ContactThread}, #137) a platí pro ni i zákazy zákazníka.
 *
 * Původ podle pokynu (zakladatel 16. 12. 2026: „Na můj pokyn odejde hned (Doporučeno)“): pokyn je odkaz, ne tvrzení
 * modelu (návrh #2064 díl 2). Odkazuje-li `tradesman_message_ids` na jeho zprávu z tohoto tahu ({@see TradesmanSaid::instructs()}),
 * jde zpráva s původem `tradesman`, odejde hned, bez tichých hodin a mimo strop zahajovaných zpráv; bez odkazu jde jako
 * zpráva z vlastní iniciativy s původem `assistant` a drží ji tiché hodiny i strop jako u Hlídače. Zapomenutý odkaz zprávu
 * jen zbrzdí (mimo okno karta), nikdy naopak. Zákaz kontaktu, „nikdy nezahajuj“ a „mluvím jen já“ platí vždy. Pojistky
 * čte {@see TradesmanStops}, zákazy {@see CustomerBans}. Diktuje-li z místnosti zákazníka, smí `room_id` mířit jen do ní ({@see DictationRoom}, #1212).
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
    /**
     * Pole s id jeho zpráv z tohoto tahu, o které se zpráva opírá (#1997 díl 2c), včetně té s pokynem (původ, návrh #2064 díl 2). Jméno je jiné než tvrzení `tradesman_said`
     * u nástrojů termínů (`{kind, conversation_entry_id}`), ať model dva tvary nesplete (review #2061).
     */
    public const string MESSAGE_IDS = 'tradesman_message_ids';

    /**
     * Řemeslník chce znění vidět, než odejde („napiš jí to, ale ukaž mi to nejdřív“): zpráva počká na jeho ano i při dohodě
     * „sama“ (zakladatel 21. 12. 2026: „Karta se zněním (Doporučeno)“, výslovné přání jen zpřísní dohodu). Že to chce, pozná
     * model z jeho věty (ADR 0041); pole nic nepovolí, jen pošle zprávu ke schválení ({@see needsApproval()}).
     */
    public const string SHOW_FIRST = 'show_first';

    /** TODO(#746): nový text pro model bez evalu (i všechny texty níž). */
    public const string BRIEF = 'V rozhovoru s řemeslníkem píšeš, když ti řekne, ať se zákazníkovi ozveš, se ho na něco zeptáš nebo mu něco vyřídíš („ozvi se mu, ať pošle fotky“, „napiš jí, že přijdu zítra v osm“), nebo když se ho potřebuješ sama doptat na údaj, který chybí. Do tradesman_message_ids dej id jeho zprávy z tohoto tahu, ve které ti to řekl, a zpráv, ze kterých zákazníkovi předáváš cenu, termín nebo co slíbil. Zákazníka urči jistě (person_id, room_id z jeho zprávy, číslo nebo celé jméno v 1. pádě). Témuž zákazníkovi pošleš nejvýš jednu zprávu za tah a pak řemeslníkovi v odpovědi řekni, co jsi napsala nebo na co ses zeptala. Zpráva nemusí odejít hned a zákazník ji může číst jiný den, než kdy vznikla, proto den ve zprávě piš dnem v týdnu nebo datem (stačí jedno z nich), ne jen slovem „dnes“ nebo „zítra“. Den i hodinu napiš slovy: místo {time:1} tenhle nástroj nemá a kód by ho nevyplnil. Výchozí je začít rovnou věcí. Krátkým pozdravem, třeba „Dobrý den,“, začni jen tehdy, když máš v tomto tahu last_message_age z get_person_contact a ukazuje delší ticho (posuď sama); bez last_message_age začni rovnou věcí. Když chce znění vidět, než odejde („ukaž mi to nejdřív“), dej show_first: true; výsledek ti řekne, jestli zpráva odešla, nebo čeká na jeho ano. Když řekne „pošli mu to e-mailem“, dej kanál do channel.';

    public const string MESSAGE_IDS_DESCRIPTION = 'Jen v rozhovoru s řemeslníkem. id jeho zpráv z tohoto tahu (pole id u vstupu): té, ve které ti řekl, ať zákazníkovi napíšeš nebo se ho zeptáš (pak zpráva odejde hned i večer), a těch, ve kterých ti řekl, co zákazníkovi předáváš: cenu, termín, dostupnost nebo co slíbil. Kontrola pak zprávu porovná i s jeho slovy a co v nich není, neodejde. Když se doptáváš z vlastní iniciativy, vynech: zpráva pak mimo okno zpráv nebo nad denním stropem počká na jeho ano.';

    /** TODO(#746): nový text pro model bez evalu. */
    public const string SHOW_FIRST_DESCRIPTION = 'Jen v rozhovoru s řemeslníkem. true, když řemeslník chce znění vidět, než odejde („ukaž mi to nejdřív“): zpráva pak počká na jeho ano, i když ji dohoda dovoluje poslat hned. Jinak vynech.';

    /** Volání míří jinam než do místnosti, ze které řemeslník píše ({@see DictationRoom}). TODO(#746): text pro model bez evalu. */
    public const string ELSEWHERE = 'Nic neodešlo: room_id neodpovídá místnosti, ze které ti řemeslník píše. Pošli room_id z jeho zprávy; jinému člověku napiš přes person_id nebo jeho jméno.';

    public const string SENT = 'Zpráva je zařazená a zákazníkovi odejde hned. Pokračuj a v odpovědi řemeslníkovi krátce řekni, co jsi zákazníkovi napsala nebo na co ses ho zeptala.';

    public const string SILENT = CustomerBans::SILENT;

    public const string REFUSED = CustomerBans::REFUSED;

    public const string NEVER = CustomerBans::NEVER;

    /**
     * Kontaktní osoba zákazníka v režimu „mluvím jen já“ (#137, zakladatel 22. 12. 2026: „Platí i pro kontaktní osobu, vynutit
     * kódem (Doporučeno)“).
     */
    public const string SILENT_CONTACT = 'Tohle je kontaktní osoba zákazníka, se kterým mluví jen řemeslník: nastavil u něj „mluvím jen já“ a platí to i pro ni. Nic neodešlo. Řekni mu, že to necháváš na něm: napsat jí může sám.';

    public const string ALREADY = 'Tomuhle zákazníkovi jsi v tomhle tahu už napsala, druhá zpráva neodejde. Co chceš doplnit, řekni řemeslníkovi.';

    /** Druhé volání témuž zákazníkovi, když první zpráva tahu čeká na souhlas (#2072). */
    public const string ALREADY_PENDING = 'Tomuhle zákazníkovi jsi v tomhle tahu už připravila zprávu a ta čeká na souhlas řemeslníka, zákazníkovi zatím nic neodešlo a druhá zpráva neodejde. Řekni řemeslníkovi, co jsi připravila a že to odejde, až to potvrdí; co chceš doplnit, řekni mu taky.';

    public const string AFTER_CANDIDATES = 'Nic neodešlo. Sedí-li jeho věta na jediného kandidáta, pošli to znovu s jeho person_id. Když je jich víc nebo věta nesedí, zeptej se řemeslníka, koho myslí.';

    /** `%s` je zákazník místnosti z `room_id` ({@see CustomerRecipient::of()}). */
    public const string CONFLICT = 'Nic neodešlo: room_id a person_id nebo jméno neukazují na téhož člověka (zákazník místnosti z room_id: %s). Když řemeslník myslí jiného člověka, pošli to znovu jen s jeho jménem nebo person_id a room_id vynech; když myslí zákazníka té místnosti, pošli jen room_id.';

    public const string ROOM_NOBODY = 'Nic neodešlo: room_id neurčuje žádného zákazníka firmy. Urči ho jinak (person_id, číslo nebo celé jméno), nebo se zeptej řemeslníka, koho myslí.';

    public const string UNREACHABLE = 'Tomuhle člověku teď nemáš kam napsat, nic neodešlo. Řekni to řemeslníkovi a nabídni mu, co jde, třeba číslo přes get_person_contact.';

    /** `%s` je důvod odchozích zpráv. */
    public const string NOT_SENT = 'Zpráva zákazníkovi neodešla: %s Řekni to řemeslníkovi a nabídni, co jde.';

    /** Kolik lidí se stejným jménem model dostane na výběr (stejně jako `open_person_room`). */
    private const int CANDIDATES = 5;

    /** Text ke každému kódu obsloužení zákazníka v tahu ({@see TradesmanStops::handedTo()}). */
    private const array HANDED = [
        TradesmanStops::HANDED_MESSAGE => self::ALREADY,
        TradesmanStops::HANDED_CARD => self::ALREADY_PENDING,
    ];

    public function __construct(private TradesmanStops $stops, private CustomerBans $bans) {}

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
            ...CustomerRecipient::fields(),
            // Strop jako u tvrzení nástrojů termínů: každá zpráva zvětší data kontroly.
            self::MESSAGE_IDS => ['type' => 'array', 'maxItems' => 10, 'items' => ['type' => 'string'], 'description' => self::MESSAGE_IDS_DESCRIPTION],
            self::SHOW_FIRST => ['type' => 'boolean', 'description' => self::SHOW_FIRST_DESCRIPTION],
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
        if (app(DictationRoom::class)->mismatch($call, $run, $this->messageIds($call))) {
            return ToolOutcome::error(self::ELSEWHERE);
        }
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
        // Vlastní místnost má i kontaktní osoba: drží její zákazy ({@see refusal()}), i když zpráva patří k zákazníkovi.
        $room = app(ReachableRoom::class)->open($run->actor(), $person->id, $run->idempotencyKey);

        return $room === null
            ? (new ToolOutcome(self::UNREACHABLE))->touching(...PersonTargets::addresses([$person]))
            : ['room_id' => app(ContactThread::class)->roomFor($person->id) ?? $room, 'person_id' => $person->id, 'job_id' => null];
    }

    public function noChannel(): string
    {
        return self::UNREACHABLE;
    }

    /**
     * Druhá zpráva témuž příjemci v tahu (i karta), „mluvím jen já“, zákaz kontaktu a „nikdy nezahajuj“, u kontaktní osoby
     * zákazníka jeho „mluvím jen já“ a zákazy její i místnosti, kam zpráva jde. Představení
     * hlídá nástroj pro všechny režimy stejně (`OpeningCheck`) a platí pro odeslání i kartu. Tiché hodiny, strop a dohoda
     * zprávu neodmítnou, jen ji pošlou ke schválení ({@see needsApproval()}).
     */
    public function refusal(ToolCall $call, ToolRun $run, array $target, ?string $topic): ?string
    {
        $room = $target['room_id'];
        $person = $target['person_id'];
        $handed = $this->stops->handedTo($run, $room, $person);
        if ($handed !== null) {
            return self::HANDED[$handed] ?? throw new LogicException("Kód obsloužení {$handed} nemá text pro tah řemeslníka.");
        }

        if ($person !== null && self::silentCustomer($person)) {
            return self::SILENT_CONTACT;
        }
        $own = $person === null ? null : RoomCustomer::roomIdOfPerson($person);

        return $this->bans->of($room, $target['job_id'])['text'] ?? ($own === null || $own === $room ? null : $this->bans->of($own, null)['text'] ?? null);
    }

    /** Je `$personId` kontaktní osobou na některé zakázce zákazníka v režimu „mluvím jen já“? I když ještě nenapsala. */
    private static function silentCustomer(string $personId): bool
    {
        return Job::query()->where('customer_person_id', '<>', $personId)
            ->whereHas('contacts', fn (Builder $contacts) => $contacts->where('person_id', $personId))
            ->whereHas('customer', fn (Builder $customer) => $customer->where('reply_mode', ReplyMode::Silent))->exists();
    }

    /** Tah řemeslníka větu o představení v kontextu nemá: dostane ji od nástroje. */
    public function openingInContext(): bool
    {
        return false;
    }

    /**
     * Ke schválení jde zpráva, kterou chce řemeslník nejdřív vidět ({@see self::SHOW_FIRST}), zpráva z vlastní iniciativy mimo okno zpráv nebo nad denním stropem ({@see TradesmanStops::ownInitiative()})
     * a každá zpráva, kterou dohoda o zprávách (nebo přísnější dohoda tématu) sama nedovolí ({@see OwnTextAgreement::refusal()}).
     * U kontaktní osoby platí i dohoda se zákazníkem, v jehož místnosti jí píše (#137). Pravidla jsou z kontejneru až při volání jako výš.
     */
    public function needsApproval(ToolCall $call, ToolRun $run, array $target, ?string $topic): bool
    {
        $room = $target['room_id'];

        return ($call->input[self::SHOW_FIRST] ?? false) === true
            || ($this->origin($call, $run) === InitiatedBy::Tradesman ? null : $this->stops->ownInitiative($room)) !== null
            || array_any(array_unique([$target['person_id'], RoomCustomer::of($room)]), fn (?string $person): bool => app(OwnTextAgreement::class)->refusal($run, $room, $person, $topic) !== null);
    }

    /**
     * Jeho zprávy z tohoto tahu, na které volání odkázalo, s příjemcem zprávy ({@see TradesmanSaid}); z kontejneru až při
     * volání jako pravidla výš.
     */
    public function facts(ToolCall $call, ToolRun $run, array $target): array|string
    {
        return app(TradesmanSaid::class)->of($run, $this->messageIds($call), $target['person_id']);
    }

    /** Na jeho pokyn (odkaz na jeho zprávu z tohoto tahu) `tradesman`, jinak vlastní iniciativa; z kontejneru jako výš. */
    public function origin(ToolCall $call, ToolRun $run): InitiatedBy
    {
        return app(TradesmanSaid::class)->instructs($run, $this->messageIds($call)) ? InitiatedBy::Tradesman : InitiatedBy::Assistant;
    }

    /**
     * ID jeho zpráv, na které volání odkázalo.
     *
     * @return list<string>
     */
    private function messageIds(ToolCall $call): array
    {
        $ids = $call->input[self::MESSAGE_IDS] ?? [];

        return is_array($ids) ? array_values(array_filter($ids, is_string(...))) : [];
    }

    public function notSent(): string
    {
        return self::NOT_SENT;
    }

    /**
     * Komu zpráva opravdu jde, nese výsledek jako fakt z místnosti, ne z jeho věty (živá zkouška #2142: S3): příjemce volání,
     * stejný jako příjemce trasy ({@see ContactThread::inputOf()}).
     */
    public function queued(ToolRun $run, ?string $personId): string
    {
        return self::SENT.app(CustomerCard::class)->recipientFact($run->turn->companyId, $personId);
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
