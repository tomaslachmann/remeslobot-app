<?php

namespace App\Domain\Assistant\Modes\Tradesman\Writing;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\InitiatedMessage\Writing\BanRelease;
use App\Domain\Assistant\InitiatedMessage\Writing\CustomerWriting;
use App\Domain\Assistant\InitiatedMessage\Writing\OwnTextRuling;
use App\Domain\Assistant\Outgoing\InstructedMessage\InstructedMessageChannel;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\DraftCustomerMessage\Dictation\DictationRoom;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\PendingNotice;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\Recipient\CustomerRecipient;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WriteCustomer\OwnTextAgreement;
use App\Domain\Assistant\Tools\WriteCustomer\Paper\PaperAttachment;
use App\Domain\Assistant\Tools\WriteCustomer\Times\MessageTimes;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText\OwnTextReply;
use App\Domain\Rooms\InboundRouting\InboundRoutes;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\ContactPerson\ContactThread;
use App\Domain\Rooms\Outbound\ReachableRoom;
use App\Domain\Rooms\Outbound\Stops\StopPeople;
use LogicException;

/**
 * Bára píše zákazníkovi z rozhovoru s řemeslníkem (#1997): doptání nebo vzkaz na jeho pokyn svými slovy, pod dohodou
 * o zprávách (zakladatel 13. 12. 2026: „ano? to je clekem core feunkionalita báry proč by to neměla umět ?“). Příjemce
 * je z databáze jako u karty se zněním ({@see CustomerRecipient}: `room_id`, `person_id`, číslo nebo celé jméno); kdo
 * ještě nenapsal, dostane místnost na zapsaný kontakt ({@see ReachableRoom::open()}). Kontaktní osobě, která píše do
 * místnosti zákazníka, jde zpráva v ní ({@see ContactThread}, #137) a platí pro ni i zákazy zákazníka.
 *
 * Původ (#2064 D2; zakladatel 21. 12. 2026: „jo jdi doporucenou cestou“, 16. 12. 2026: „Na můj pokyn odejde hned
 * (Doporučeno)“): model o pokynu nic neposílá, jestli zprávu chtěl řemeslník, řekne z jeho slov tatáž kontrola, která
 * hledá údaje bez opory ({@see InstructedMessageChannel::INSTRUCTED}). Pokyn dá zprávě původ `tradesman`: odejde hned
 * i mimo okno zpráv a do stropu zahajovaných zpráv se nepočítá. Bez pokynu, i v tahu bez jeho slov (po neprovedené kartě),
 * je to vlastní iniciativa s původem `assistant`: drží ji tiché hodiny a strop jako u Hlídače a starší otázky zákazníka
 * nezodpovídá. Zákaz kontaktu, „nikdy nezahajuj“ a „mluvím jen já“ platí vždy. Pojistky
 * čte {@see TradesmanStops}, zákazy {@see CustomerBans}. Diktuje-li z místnosti zákazníka, smí `room_id` mířit jen do ní ({@see DictationRoom}, #1212).
 *
 * Co mu Bára předává z jeho slov (cenu, termín, co slíbil), porovná kontrola tvrzení s jeho zprávami z tohoto rozhovoru,
 * které jí server dá jako podklad `tradesman_said` ({@see TradesmanSaid}); co v nich není, samo neodejde: znění s nálezem
 * hned čeká na jeho ano ({@see InstructedMessageChannel::fallback()}, #2311).
 *
 * Tah zprávou nekončí: nejvýš jedna zpráva témuž zákazníkovi za tah, pak Bára řemeslníkovi řekne, co napsala; oznámení
 * navíc nevzniká. Když dohoda o zprávách říká „zeptej se“ (nebo žádná není) a když zpráva z vlastní iniciativy narazí na
 * tiché hodiny nebo strop, vznikne z téhož ověřeného znění karta ({@see needsApproval()}, {@see held()}, #2072). Zákaz kontaktu, „nikdy
 * nezahajuj“ a „mluvím jen já“ kartu nemají: nic neodejde a Bára to řemeslníkovi řekne (zakladatel 17. 12. 2026: „Nic,
 * řekne Vám to (Doporučeno)“; zákaz se ruší změnou pravidla, ne schválením karty). Totéž platí při schválení karty, když
 * zákaz přišel mezitím ({@see OwnTextReply::refusal()}). Výjimkou je zpráva, kterou řemeslník sám chtěl proti vlastní
 * dohodě „nikdy nezahajuj“: karta se zeptá, jestli má odejít jen tahle jedna ({@see release()}, #2537).
 */
final readonly class TradesmanWriting implements CustomerWriting
{
    /**
     * Řemeslník chce znění vidět, než odejde („napiš jí to, ale ukaž mi to nejdřív“): zpráva počká na jeho ano i při dohodě
     * „sama“ (zakladatel 21. 12. 2026: „Karta se zněním (Doporučeno)“, výslovné přání jen zpřísní dohodu). Že to chce, pozná
     * model z jeho věty (ADR 0041); pole nic nepovolí, jen pošle zprávu ke schválení ({@see needsApproval()}).
     *
     * Totéž platí pro „co bys mu napsala?“ (#2311): znění je čekající krok (ADR 0049) a jeho „Ano.“ ho schválí větou jako
     * každou kartu (`answer_card`), bez další kontroly. Delší znění vět o `show_first` je zpět (živě: se zkráceným založilo „co bys napsala?“ kartu jen 1 ze 3, s tímhle 5 z 5). Že se Bára ptá sama od sebe, pole neřeší (živá zkouška: 0 ze 7);
     * zprávu po jeho „Ano.“ na otázku jen v odpovědi posoudí kontrola a s nálezem čeká na jeho ano ({@see InstructedMessageChannel::fallback()}).
     */
    public const string SHOW_FIRST = 'show_first';

    /** TODO(#746): nový text pro model bez evalu (i všechny texty níž). */
    public const string BRIEF = 'V rozhovoru s řemeslníkem píšeš, když ti řekne, ať se zákazníkovi ozveš, se ho na něco zeptáš nebo mu něco vyřídíš („ozvi se mu, ať pošle fotky“, „napiš jí, že přijdu zítra v osm“), nebo když se ho potřebuješ sama doptat na údaj, který chybí. Cenu, termín nebo slib ber z toho, co ti v tomhle rozhovoru sám napsal, i v dřívější zprávě: zpráva, ve které je něco, co v nich není, sama neodejde a počká na jeho ano. Zákazníka urči jistě (person_id, room_id z jeho zprávy, číslo nebo celé jméno v 1. pádě). Témuž zákazníkovi pošleš nejvýš jednu zprávu za tah a pak řemeslníkovi v odpovědi řekni, co jsi napsala nebo na co ses zeptala. Zpráva nemusí odejít hned a zákazník ji může číst jiný den, než kdy vznikla, proto den ve zprávě piš dnem v týdnu nebo datem (stačí jedno z nich), ne jen slovem „dnes“ nebo „zítra“. Den nebo hodinu, kdy se podle něj něco stane („přijdu v úterý v osm“), dej do times a v textu na její místo napiš {time:1} (další {time:2}); kód tam vypíše celé „v úterý 10. listopadu v 8:00“, i s předložkou, tak den, hodinu ani předložku k místu nepiš („Pan Hájek přijde {time:1}.“). Lhůtu, rozsah a přibližný čas („do pátku“, „od pondělí“, „mezi osmou a desátou“, „kolem osmé“) i den, který napsal zákazník, piš slovy. Výchozí je začít rovnou věcí. Krátkým pozdravem, třeba „Dobrý den,“, začni jen tehdy, když máš v tomto tahu last_message_age z get_person_contact a ukazuje delší ticho (posuď sama); bez last_message_age začni rovnou věcí. Když má zpráva počkat na jeho ano, protože chce znění vidět, než odejde („ukaž mi to nejdřív“, „co bys mu napsala?“), nebo se ho sama chceš zeptat, jestli ji poslat, dej show_first: true a ptej se až nad připravenou zprávou: otázka jen v odpovědi žádnou zprávu nepřipraví, takže jeho ano na ni nemá co poslat. Výsledek ti řekne, jestli zpráva odešla, nebo čeká na jeho ano. Když řekne „pošli mu to e-mailem“, dej kanál do channel.';

    /** TODO(#746): nový text pro model bez evalu. */
    public const string SHOW_FIRST_DESCRIPTION = 'Jen v rozhovoru s řemeslníkem. true, když má zpráva počkat na jeho ano: chce znění vidět, než odejde („ukaž mi to nejdřív“, „co bys mu napsala?“), nebo se ho sama chceš zeptat, jestli ji poslat. Zpráva se připraví s tímhle zněním, nic neodejde a pošle ji až jeho ano, i když ji dohoda dovoluje poslat hned. Jinak vynech.';

    /** Volání míří jinam než do místnosti, ze které řemeslník píše ({@see DictationRoom}). TODO(#746): text pro model bez evalu. */
    public const string ELSEWHERE = 'Nic neodešlo: room_id neodpovídá místnosti, ze které ti řemeslník píše. Pošli room_id z jeho zprávy; jinému člověku napiš přes person_id nebo jeho jméno.';

    public const string SENT = 'Zpráva je zařazená a zákazníkovi odejde hned. Pokračuj a v odpovědi řemeslníkovi krátce řekni, co jsi zákazníkovi napsala nebo na co ses ho zeptala.';

    public const string SILENT = CustomerBans::SILENT;

    public const string REFUSED = CustomerBans::REFUSED;

    public const string NEVER = CustomerBans::NEVER;

    public const string SILENT_CONTACT = CustomerBans::SILENT_CONTACT;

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

    /**
     * Zakázka, o které zpráva je, když to řemeslník řekl (ADR 0051, scénář 14): bez ní se zpráva může týkat kterékoli
     * otevřené zakázky zákazníka a drží ji i zákaz jen na jedné z nich ({@see CustomerBans::WHICH_JOB}). Kód ověří, že je
     * to zakázka někoho z lidí zprávy (příjemce nebo zákazník, za kterého příjemce píše); dohody pak platí
     * podle ní. Zakázku ale Bára jen navrhuje: když by dohody bez ní byly přísnější, jde zpráva na kartu a řemeslník ji
     * potvrdí ({@see needsApproval()}). TODO(#746): nové pole a texty pro model bez evalu.
     */
    public const string JOB = 'job_id';

    public const string JOB_DESCRIPTION = 'Jen v rozhovoru s řemeslníkem. ID nebo adresa jobs/… zakázky, o které zpráva je, když to od něj víš (třeba když ses ho na to ptala). Jinak vynech.';

    public const string OTHER_JOB = 'Nic neodešlo: job_id není zakázka tohohle zákazníka. Pošli job_id jeho zakázky z search_records nebo get_record, nebo ho vynech.';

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
            self::SHOW_FIRST => ['type' => 'boolean', 'description' => self::SHOW_FIRST_DESCRIPTION],
            PaperAttachment::FIELD => ['type' => 'string', 'description' => PaperAttachment::DESCRIPTION],
            self::JOB => ['type' => 'string', 'description' => self::JOB_DESCRIPTION],
            MessageTimes::FIELD => MessageTimes::schema(),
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
        if (app(DictationRoom::class)->mismatch($call, $run)) {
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
        $job = JobPerson::jobId($call);
        // Zakázka patří někomu z lidí zprávy: příjemci, nebo zákazníkovi, za kterého příjemce píše (#137, {@see StopPeople::ofText()}).
        if (isset($call->input[self::JOB]) && ($job === null || ! JobCustomer::isAnyOf($job, [$person->id, ...app(InboundRoutes::class)->customersOf($person->id)]))) {
            return ToolOutcome::error(self::OTHER_JOB);
        }
        $room = app(ReachableRoom::class)->open($run->actor(), $person->id, $run->idempotencyKey);

        return $room === null
            ? (new ToolOutcome(self::UNREACHABLE))->touching(...PersonTargets::addresses([$person]))
            : ['room_id' => app(ContactThread::class)->roomFor($person->id) ?? $room, 'person_id' => $person->id, 'job_id' => $job, 'job_proposed' => $job !== null];
    }

    public function noChannel(): string
    {
        return self::UNREACHABLE;
    }

    /**
     * Druhá zpráva témuž příjemci v tahu (i karta), „mluvím jen já“, zákaz kontaktu a „nikdy nezahajuj“, u kontaktní osoby
     * i zákazy zákazníka, za kterého píše ({@see CustomerBans::ofText()}); o zákazu z dohod rozhoduje jedno rozhodnutí nad
     * celým úkonem ({@see OwnTextAgreement::ruling()}). Představení
     * hlídá nástroj pro všechny režimy stejně (`OpeningCheck`) a platí pro odeslání i kartu. Tiché hodiny, strop a dohoda
     * zprávu neodmítnou, jen ji pošlou ke schválení ({@see held()}).
     */
    public function refusal(ToolCall $call, ToolRun $run, array $target, OwnTextRuling $ruling): ?string
    {
        $room = $target['room_id'];
        $person = $target['person_id'];
        $handed = $this->stops->handedTo($run, $room, $person);
        if ($handed !== null) {
            return self::HANDED[$handed] ?? throw new LogicException("Kód obsloužení {$handed} nemá text pro tah řemeslníka.");
        }

        return $this->bans->ofText($room, $person, $ruling);
    }

    /**
     * Zákaz z jeho vlastní dohody („Novákové sama nepiš“) smí řemeslník pro jednu zprávu pustit, když v tomhle tahu sám
     * něco řekl (zakladatel 27. 12. 2026: „Ano, karta s touto větou (Recommended)“); jestli zprávu opravdu chtěl, řekne
     * až kontrola ({@see origin()}). Zpráva s dokumentem se nepouští: o dokumentu rozhoduje jiná dohoda. Druhá zpráva
     * témuž příjemci v tahu má přednost jako v {@see refusal()}.
     */
    public function release(ToolCall $call, ToolRun $run, array $target, OwnTextRuling $ruling): ?BanRelease
    {
        ['room_id' => $room, 'person_id' => $person] = $target;
        if (isset($call->input[PaperAttachment::FIELD]) || $this->stops->handedTo($run, $room, $person) !== null || ! app(TradesmanSaid::class)->spoke($run)) {
            return null;
        }
        $agreement = $this->bans->releasable($room, $ruling);

        return $agreement === null ? null
            : new BanRelease($agreement->rule->sentence, (string) $this->bans->ofText($room, $person, $ruling), $agreement->rule->scopeId === $target['job_id'] ? $target['job_id'] : null);
    }

    /** Tah řemeslníka větu o představení v kontextu nemá: dostane ji od nástroje. */
    public function openingInContext(): bool
    {
        return false;
    }

    /**
     * Ke schválení jde zpráva, kterou chce řemeslník nejdřív vidět ({@see self::SHOW_FIRST}), zpráva po kartě, kterou Bára
     * témuž příjemci vzala zpátky dřív, než o ní mohl rozhodnout ({@see TradesmanStops::withdrawnUnseen()}),
     * a každá zpráva, kterou nejkonkrétnější dohoda o tématu nebo o zprávách sama nedovolí ({@see OwnTextRuling::needsApproval()}).
     * Zpráva se zakázkou, kterou navrhla Bára, jde na kartu i tehdy, když by dohody bez té zakázky byly přísnější
     * ({@see OwnTextRuling::confirmsJob()}): řemeslník zakázku potvrdí.
     * U kontaktní osoby platí i dohoda se zákazníkem, v jehož místnosti jí píše (#137). Pravidla jsou z kontejneru až při volání jako výš.
     */
    public function needsApproval(ToolCall $call, ToolRun $run, array $target, OwnTextRuling $ruling): bool
    {
        return ($call->input[self::SHOW_FIRST] ?? false) === true
            || $ruling->needsApproval()
            || $this->stops->withdrawnUnseen($run, $target['room_id'], $target['person_id']);
    }

    /**
     * Zprávu z vlastní iniciativy drží okno zpráv i denní strop ({@see TradesmanStops::ownInitiative()}), pokyn řemeslníka ({@see origin()}) nic,
     * ani u nedoručené zprávy poslané znovu jinudy (#2064; zakladatel 23. 12. 2026: „Odejít hned, je to můj pokyn (Doporučeno)“).
     */
    public function held(ToolCall $call, ToolRun $run, array $target, array $answers): bool
    {
        return $this->origin($call, $run, $answers) !== InitiatedBy::Tradesman && $this->stops->ownInitiative($target['room_id']) !== null;
    }

    /**
     * Jeho zprávy z tohoto rozhovoru s příjemcem zprávy ({@see TradesmanSaid}); z kontejneru až při volání jako pravidla výš.
     */
    public function facts(ToolCall $call, ToolRun $run, array $target): array
    {
        return app(TradesmanSaid::class)->of($run, $target['person_id']);
    }

    /**
     * `tradesman`, když kontrola řekla, že zprávu chtěl on ({@see InstructedMessageChannel::INSTRUCTED}), jinak vlastní
     * iniciativa. V tahu bez jeho slov pokyn být nemůže, ať kontrola řekne cokoli ({@see TradesmanSaid::spoke()}). Z kontejneru
     * jako výš.
     */
    public function origin(ToolCall $call, ToolRun $run, array $answers): InitiatedBy
    {
        $instructed = $answers[InstructedMessageChannel::INSTRUCTED] ?? false;

        return $instructed && app(TradesmanSaid::class)->spoke($run) ? InitiatedBy::Tradesman : InitiatedBy::Assistant;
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

    /** Příjemce jako u {@see queued()}: komu zpráva půjde, řekne Bára řemeslníkovi podle místnosti, ne podle jeho věty. */
    public function pending(ToolRun $run, ?string $personId): string
    {
        return CustomerCard::PENDING.app(CustomerCard::class)->recipientFact($run->turn->companyId, $personId);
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
