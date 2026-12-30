<?php

namespace App\Domain\Assistant\Tools\WriteCustomer;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\CheckVerdict;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\InitiatedMessage\Writing\CustomerWriting;
use App\Domain\Assistant\InitiatedMessage\Writing\CustomerWritings;
use App\Domain\Assistant\InitiatedMessage\Writing\LiftableBan;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Outcome\ReplyDestination;
use App\Domain\Assistant\Outcome\ToolHandover;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\Malformed;
use App\Domain\Assistant\Outgoing\OutgoingChannel;
use App\Domain\Assistant\Outgoing\OutgoingChannels;
use App\Domain\Assistant\Outgoing\OutgoingText;
use App\Domain\Assistant\Tools\AttemptFailure;
use App\Domain\Assistant\Tools\CardByAgreement\CardByAgreement;
use App\Domain\Assistant\Tools\ChannelWish\ChannelWish;
use App\Domain\Assistant\Tools\CheckedText\CheckedText;
use App\Domain\Assistant\Tools\CheckedText\CheckedTextScope;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\CustomerVoice\CustomerVoice;
use App\Domain\Assistant\Tools\HardCap\HardCapReached;
use App\Domain\Assistant\Tools\InitiatesCustomerMessage;
use App\Domain\Assistant\Tools\OwnWording;
use App\Domain\Assistant\Tools\PendingNotice;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\Tools\WriteCustomer\CardNote\OwnTextCardNote;
use App\Domain\Assistant\Tools\WriteCustomer\Opening\OpeningCheck;
use App\Domain\Assistant\Tools\WriteCustomer\Paper\PaperAttachment;
use App\Domain\Assistant\Tools\WriteCustomer\Prepared\PreparedMessage;
use App\Domain\Assistant\Tools\WriteCustomer\Resend\UndeliveredResend;
use App\Domain\Assistant\Tools\WriteCustomer\Times\MessageTimes;
use App\Domain\Assistant\Tools\WriteCustomer\Waiting\WaitingOwnText;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText\OwnTextReply;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CheckedReply;
use App\Domain\Rooms\Outbound\ContactPerson\ContactThread;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Initiated\InitiatedChannel;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateAreas;
use App\Domain\Rules\Authorization\Decision;
use App\Support\Tenancy\CompanyContext;

/**
 * Vlastní text zákazníkovi `write_customer(text, topic, …)` (#1281 A2, #1997, ADR 0044): Bára
 * píše zákazníkovi sama svými slovy, ať je to myšlení Hlídače, když se nehodí žádná šablona ({@see SendCustomerTemplateTool}),
 * nebo rozhovor s řemeslníkem (doptání, vzkaz na jeho pokyn; zakladatel 13. 12. 2026: „ano? to je clekem core feunkionalita
 * báry proč by to neměla umět ?“). Text jde stejnou cestou jako odpověď v rozhovoru ({@see ReplyCustomerTool}): sdílené
 * jádro textu zákazníkovi ({@see CheckedText}) a šev odchozího textu ({@see OutgoingText}) s kontrolou zahajované zprávy
 * ({@see InitiatedMessageCheck}). V téhle části text tvrzení nemá: smí jen to, co nic nového neslibuje (doptání,
 * připomenutí bez nového údaje), a když to dohoda dovolí, odejde sám se stopou v deníku, bez karty (zakladatel 21. 11. 2026: „Odejde sama, stopa
 * v deníku (Recommended)“). Slib nebo údaj bez opory sám neodejde nikdy (zakladatel 7. 11. 2026 pro rozhovor): model dostane
 * důvod a údaj si nejdřív přečte nástrojem znovu, když to jde (#1723); v rozhovoru s řemeslníkem znění s nálezem hned čeká na jeho ano (#2311). Oporou jsou i slova řemeslníka z karty, jejíž
 * odpověď tah Hlídače probudila (A3, `CueSource::checkFacts()`), a v rozhovoru s řemeslníkem jeho zprávy z tohoto
 * rozhovoru, které kontrole dodá server (podklad `tradesman_said`, #2064 D2).
 *
 * Co se liší podle režimu tahu, říká modul psaní ({@see CustomerWriting} z registru {@see CustomerWritings}): komu zpráva
 * jde (Hlídač zákazníkovi ze složky subjektu, řemeslník podle `room_id`, `person_id` nebo jména), pojistky a dohoda
 * o zprávách ({@see OwnTextAgreement}), kolik zpráv tah unese, jestli jím tah končí, kanál odchozího textu a oznámení
 * řemeslníkovi ({@see PendingNotice}). Nástroj zprávu jen ověří, pošle ji režim ({@see TurnMode::handOver()}) do místnosti
 * z výsledku (`ToolOutcome::$handover->destination->room`) s původem modulu ({@see CustomerWriting::origin()}): z vlastní iniciativy
 * `assistant` (strop 3 zahájených zpráv denně, tiché hodiny), na výslovný pokyn řemeslníka `tradesman` (odejde hned;
 * zakladatel 16. 12. 2026: „Na můj pokyn odejde hned (Doporučeno)“). Věty popisu k režimu i pole navíc dodá modul.
 * Když zpráva potřebuje souhlas řemeslníka ({@see CustomerWriting::needsApproval()}: dohoda „zeptej se“ v obou režimech, v tahu
 * řemeslníka i vlastní iniciativa mimo okno nebo nad stropem), po kontrole neodejde: týž text dostane řemeslník na kartu
 * ({@see CustomerCard::ownText()}, #2072, návrh #2064 díl 1), bez druhého volání modelu.
 * Zeď, zákaz kontaktu podle původu, přeověření i oznámení AI (#36) drží odchozí zprávy beze změny. Pozdrav kód lepí jen
 * před šablonu, před text modelu ne (#2033). Třída rizika je `Free` jako u `reply_customer`; nad tvrdým stropem útraty se
 * nástroj tahu nenabízí ({@see offered()}). Kanál scénáře je kanál, kterým zahajovaná zpráva opravdu odejde
 * ({@see InitiatedChannel}), nebo kanál, který Bára vybrala (`channel`, #1592). Ten kód jen ověří proti nabídce kanálů
 * člověka ({@see ChannelWish}, {@see PersonContact::ofRoom()}) a zpráva jím odejde se všemi pravidly výše; kanál mimo
 * nabídku je odmítnutí s důvodem, ne tiché přepnutí. Zprávu, která zákazníkovi nedošla, Bára nepíše znovu: `resend` ji
 * pošle jiným kanálem beze změny ({@see UndeliveredResend}).
 *
 * TODO(#1281): tvrzení (termín, volný čas, sleva ze slov řemeslníka) s bránou podle druhu tvrzení (zbytek A4), do té doby
 * schéma tvrzení nemá a {@see defer()} kartu nezakládá: kartu podle dohody zakládá nástroj sám.
 * Bára u textu označí, čeho se týká (`topic`; zakladatel 22. 11. 2026 „Bára oblast označí“, v kódu téma zprávy jako
 * `MessageTemplate::topic()`, ne `area()`, která je oblast samostatnosti); zpráva ho nese a kontrola ověří, že s celým
 * textem sedí ({@see InitiatedMessageCheck}). Hodnoty jsou z registru oblastí ({@see TemplateAreas}). Dohoda „nikdy
 * nezahajuj“ podle něj zatím nerozhoduje: vlastní text drží jakýkoli zákaz (#260, {@see CustomerStop::agreement()}).
 *
 * TODO(#746): popis nástroje a pole `topic` jsou nový text pro model, eval případ chybí.
 *
 * @phpstan-import-type Target from CustomerWriting
 */
final readonly class WriteCustomerTool implements Free, InitiatesCustomerMessage, OwnWording
{
    public const string NAME = 'write_customer';

    /**
     * Kolik neúspěšných volání jednoho druhu tah unese: nález a jeden další pokus (návrh §2.2), formální neúspěch (prázdný
     * text, porušený kontrakt) zvlášť se stejným stropem (#1716). Tah po nich nekončí: další volání už ke kontrole nejde
     * (kanál odchozího textu modulu psaní, {@see CustomerWriting::channel()}). Kanál zprávy z rozhovoru s řemeslníkem má
     * strop nálezů vlastní: první nález nechá znění ke schválení (#2311).
     */
    public const int MAX_FAILED_CALLS = 2;

    public const string QUEUED = 'Zpráva je zařazená k odeslání zákazníkovi; odejde, jakmile to dovolí okno zpráv. Tím končíš.';

    public const string NO_ATTEMPTS = 'Pokusy na vlastní zprávu zákazníkovi došly, nic neodešlo. Zeptej se řemeslníka (ask_for_decision), nebo mlč.';

    public const string NO_CUSTOMER = 'Tady není zákazník, kterému psát, nic neodešlo.';

    public const string EMPTY = 'Zpráva nemá text, nic neodešlo.';

    /** Jak šev odchozího textu říká zprávě, která neprošla ({@see OutgoingChannel::unsent()}). */
    public const string UNSENT = 'Zpráva neodešla';

    /** Začátek popisu; věty k režimu dodají moduly psaní ({@see CustomerWriting::brief()}), i co se stane po nálezu kontroly (liší se kanálem, #2311). */
    private const string DESCRIPTION = 'Napíše zákazníkovi tvou vlastní zprávu tvými slovy. '
        .'Smí to, co zákazníkovi nic nového neříká ani neslibuje: doptat se ho, připomenout mu, co se čeká od něj, a říct, co uděláš ty (že se zeptáš řemeslníka a ozveš se); to slib za řemeslníka není. '
        .'Cena, termín, sleva, slib, dostupnost ani stav věci bez opory neodejdou. '
        .'Zprávu napiš celou, i s pozdravem a oslovením (v rozhovoru s řemeslníkem pozdrav jen po delším tichu, viz níž); kód před ni přidá jen představení, a to jen když o něm máš větu v kontextu nebo ve výsledku nástroje (pak se řiď jí). Sama se nepředstavuj. ';

    /** Co dál, když kanál z volání nejde ({@see ChannelWish::refusal()}). TODO(#746): text pro model bez evalu. */
    public const string OTHER_CHANNEL = 'Pošli ji kanálem, který jde, nebo se řemeslníka zeptej na jiný kontakt.';

    /** TODO(#746): text pro model bez evalu. */
    private const string CHANNEL = 'Kanál, kterým zprávu poslat, jen když má jít jinudy než obvykle (kdy, říká popis nástroje). Jinak vynech a zpráva půjde, kudy mu obvykle píšeme. Kudy mu teď zpráva nedojde, tudy neodejde a dostaneš důvod.';

    /** Konec popisu: téma zprávy; oblasti dodá registr ({@see TemplateAreas::topics()}), stejně jako kontrole ({@see InitiatedMessageCheck}). */
    private const string TOPIC = 'V topic řekni, čeho se zpráva týká: %s. Jedna zpráva, jedna oblast: co patří do jiné oblasti, do zprávy nepiš; topic musí sedět s celým textem. Část oblasti řekni, jen když je o ní celá zpráva, jinak řekni širší oblast.';

    public function __construct(private CustomerOutbox $outbox, private TemplateAreas $areas, private CustomerWritings $writings, private ChannelWish $wish) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $writings = $this->writings->all();
        $description = self::DESCRIPTION.implode(' ', array_map(fn (CustomerWriting $writing): string => $writing->brief(), $writings)).' '.sprintf(self::TOPIC, $this->areas->topics());

        // Odkaz na dohodu (#1219) má karta se zněním ({@see CustomerCard::ownText()}).
        return new Tool(self::NAME, $description, json_encode(ToolRun::withAgreement([
            'type' => 'object',
            'properties' => [
                'text' => ['type' => 'string', 'description' => 'Celá zpráva pro zákazníka i s pozdravem, pokud ji nezačne představení nebo nemá podle popisu nástroje začít rovnou věcí. '.CustomerVoice::ABOUT_HIM],
                'topic' => ['type' => 'string', 'enum' => $this->areas->topicNames(), 'description' => 'Čeho se zpráva týká.'],
                ChannelWish::FIELD => $this->wish->schema(self::CHANNEL),
                UndeliveredResend::FIELD => ['type' => 'string', 'description' => UndeliveredResend::DESCRIPTION],
                ...array_merge(...array_map(fn (CustomerWriting $writing): array => $writing->fields(), $writings)),
            ],
            'required' => ['topic'],
            'additionalProperties' => false,
        ]), StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        return self::class;
    }

    /** Zákazník podle modulu psaní režimu; režim bez něj nástroj nedostane a zákazníka nemá. */
    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return $this->writings->find($turn->mode->value)?->person($call, $turn);
    }

    /**
     * Brána kartu nezakládá, nástroj se nikdy nenavrhuje (TODO(#1281): tvrzení podle druhu). Kartu s ověřeným textem
     * založí nástroj sám, když to modul psaní řekne ({@see CustomerCard::ownText()}, #2072).
     */
    public function defer(ToolCall $call, ToolRun $run): null
    {
        return null;
    }

    /** Nad tvrdým stropem útraty se tahu nenabízí (zakladatel u #196), stejně jako šablona; pod ním ano. */
    public function offered(AssistantTurn $turn): bool
    {
        return ! HardCapReached::for($turn);
    }

    /** Režimy, které mají modul psaní; zákazníkovi v rozhovoru odpovídá `reply_customer` (řemeslník a zákazník nástroje nesdílejí, #707). */
    public function modes(): array
    {
        return array_map(fn (CustomerWriting $writing): AssistantMode => AssistantMode::from($writing->name()), $this->writings->all());
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $writing = $this->writing($run->turn);
        // Obnovený tah: zpráva nebo karta pod klíčem volání už je, kontrola se neopakuje a nic se neposílá ani nezakládá znovu.
        if ($this->outbox->hasMessageIn($run->turn->companyId, [$run->idempotencyKey])) {
            return new ToolOutcome($writing->queued($run, null), endsTurn: $writing->endsTurn(), pendingNotice: $writing->notice($call, $run, $this->topic($call)));
        }
        $card = app(CustomerCard::class);
        $already = $writing->already($run) ?? $card->replayedOwnText($run, $writing);
        if ($already !== null) {
            return $already;
        }
        // Tatáž zpráva, která nedošla, jiným kanálem: znění beze změny a bez textu modelu, kontrola řekne jen, jestli ji chtěl řemeslník (#1592, #2064).
        if (UndeliveredResend::requested($call)) {
            $resent = app(UndeliveredResend::class)->of($call, $run, $writing, $this->topic($call));

            return $resent instanceof ToolOutcome ? $resent : $this->handOver($call, $run, $writing, $resent, $resent['answers']);
        }
        $message = null;
        $verdict = app(OutgoingText::class)->judge(app(OutgoingChannels::class)->get($writing->channel()), $run, function () use ($call, $run, $writing, &$message): Draft|Malformed|ToolOutcome {
            $prepared = $this->prepared($call, $run, $writing);
            if (! $prepared instanceof PreparedMessage) {
                return $prepared;
            }
            $message = $prepared;
            $draft = app(CheckedText::class)->of($call, $run, $prepared->scope);

            return $draft instanceof Draft ? $prepared->filled($draft) : $draft;
        });

        // Záloha kanálu po nálezu kontroly je totéž znění: samo neodejde, čeká na ano řemeslníka i s tím, co kontrola našla (#2311).
        $text = $verdict->draft->text ?? $verdict->fallback;

        return $text === null || $message === null ? $verdict->outcome()
            : $this->handOver($call, $run, $writing, ['target' => $message->target, 'text' => $text, 'claims' => $verdict->draft->claims ?? [], 'topic' => $this->topic($call), 'approval' => $message->approval || $verdict->draft === null, 'found' => $message->shown($verdict->found), 'paper' => $message->paper, 'decision' => $message->decision, 'ban' => $message->ban], $verdict->answers ?? $verdict->found->answers ?? []);
    }

    /**
     * Zpráva k odeslání, nebo při souhlasu řemeslníka týž text na kartě, nic neodchází (#2072). Zpráva s dokumentem (#2288)
     * jde vždy kartou, kterou smí vyřídit dohoda o dokumentech, ledaže souhlas potřebuje už zpráva sama. Zprávu proti vlastní
     * dohodě řemeslníka (`ban`) nese karta, jen když ji sám chtěl; z vlastní iniciativy Báry ji dohoda drží (scénář 24, #2537),
     * ledaže se neví, jestli se jí zpráva týká (scénář 14).
     *
     * @param  array{target: Target, text: string, claims: list<array<string, mixed>>, topic: ?string, approval: bool, found?: ?CheckVerdict, paper?: ?PaperAttachment, resend_of?: string, decision: Decision, ban: ?LiftableBan}  $message
     * @param  array<string, bool>  $answers  odpovědi kontroly pro původ zprávy ({@see CustomerWriting::origin()})
     */
    private function handOver(ToolCall $call, ToolRun $run, CustomerWriting $writing, array $message, array $answers): ToolOutcome
    {
        ['room_id' => $room, 'person_id' => $person] = $message['target'];
        // Kontaktní osobě v místnosti zákazníka (#137) zpráva odpovídá na její vstup, ten určí příjemce.
        [$replyTo, $held] = CompanyContext::run($run->turn->companyId, fn (): array => [app(ContactThread::class)->inputOf($room, $person), $writing->held($call, $run, $message['target'], $answers)]);
        $paper = $message['paper'] ?? null;
        $approval = $message['approval'] || $held;
        ['decision' => $decision, 'ban' => $ban] = $message;
        if ($ban?->refusal !== null && $writing->origin($call, $run, $answers) !== InitiatedBy::Tradesman) {
            return ToolOutcome::error($ban->refusal)->failedAs(AttemptFailure::Refusal);
        }
        if (! $approval && $paper === null) {
            return new ToolOutcome(
                $writing->queued($run, $person),
                endsTurn: $writing->endsTurn(),
                pendingNotice: $writing->notice($call, $run, $message['topic']),
                handover: new ToolHandover(
                    reply: new CheckedReply($message['text'], $message['claims'], topic: $message['topic'], via: ChannelWish::of($call), replyTo: $replyTo, resendOf: $message['resend_of'] ?? null),
                    destination: new ReplyDestination($room, $writing->origin($call, $run, $answers), $writing->notSent()),
                    jobId: $message['target']['job_id'],
                    jobConfirmed: ! $message['target']['job_proposed'],
                ),
            );
        }
        $card = app(CustomerCard::class)->ownText($call, $run, $room, $person, $message['text'], $message['claims'], $message['topic'], $writing, $message['found'] ?? null, $paper, $message['target']['job_id'], $ban, CompanyContext::run($run->turn->companyId, fn (): string => OwnTextCardNote::of($message['target'], $decision, $ban)), match (true) {
            ! $message['target']['job_proposed'] => OwnTextReply::BY_RECORD,
            OwnTextCardNote::named($message['target'], $decision) !== null => OwnTextReply::ON_CARD,
            default => null,
        });
        // O kartě s dokumentem smí rozhodnout dohoda o dokumentech, jen když souhlas nepotřebuje už zpráva sama a PDF je hotové.
        $decided = $card->proposalId !== null && ! $approval && $paper->ready()
            ? app(CardByAgreement::class)->decided($run, $card->proposalId, $card->actionInvocationId) : null;

        return $decided ?? $card;
    }

    /**
     * Zpráva připravená ke kontrole, nebo proč volání nesmí ani k ní: text je prázdný, zákazníka nejde určit nebo mu není kudy psát,
     * kanál z volání nejde, platí pojistka či dohoda modulu psaní, zákazníkovi už jedna zpráva čeká na ano ({@see WaitingOwnText}), nebo model o představení zprávy ještě neví ({@see OpeningCheck}).
     * Když zpráva potřebuje souhlas řemeslníka ({@see CustomerWriting::needsApproval()}), ke kontrole jde stejně. Odmítnutí
     * cesty nese druh {@see AttemptFailure::Refusal} a pokus nespotřebuje (#2051); chyba textu (`CheckedText`) zůstane
     * nálezem (podklady kontroly dává modul psaní, {@see CustomerWriting::facts()}, #1997). Kanál scénáře je kanál z volání,
     * u zprávy s dokumentem kanál dokumentu ({@see PaperAttachment::$channel}), jinak ten, kterým zahajovaná zpráva opravdu
     * odejde ({@see InitiatedChannel}). Pravidlo se bere z kontejneru až při volání, nástroj žije celý běh workeru ({@see TurnTools}).
     */
    private function prepared(ToolCall $call, ToolRun $run, CustomerWriting $writing): PreparedMessage|Malformed|ToolOutcome
    {
        $text = $call->input['text'] ?? null;
        if (! is_string($text) || trim($text) === '') {
            return new Malformed(self::EMPTY);
        }

        return CompanyContext::run($run->turn->companyId, function () use ($run, $call, $writing): PreparedMessage|Malformed|ToolOutcome {
            $target = $writing->target($call, $run);
            if ($target instanceof ToolOutcome) {
                return $target->failedAs(AttemptFailure::Refusal);
            }
            $thread = app(ContactThread::class);
            $offer = $thread->offer($target['room_id'], $target['person_id']);
            $unreachable = $this->wish->refusal($call, $offer, self::OTHER_CHANNEL);
            if ($unreachable !== null) {
                return ToolOutcome::error($unreachable)->failedAs(AttemptFailure::Refusal);
            }
            $paper = PaperAttachment::of($call, $writing, $target['person_id'], $offer);
            if ($paper instanceof ToolOutcome) {
                return $paper->failedAs(AttemptFailure::Refusal);
            }
            // Dokument svou zakázku zná ze záznamu.
            $target = $paper?->jobId() === null ? $target : [...$target, 'job_id' => $paper->jobId(), 'job_proposed' => false];
            $via = $paper === null ? ChannelWish::of($call) : $paper->channel;
            $channel = $via ?? $thread->channel($target['room_id'], $target['person_id']);
            // Zpráva s dokumentem se proti jisté dohodě nepouští: o dokumentu rozhoduje jiná dohoda.
            $agreement = app(OwnTextAgreement::class);
            $decision = $agreement->of($run, $target, $this->topic($call));
            $ban = $agreement->liftable($decision, $paper === null ? $writing->liftable($run, $target) : null);
            $refusal = $channel === null ? $writing->noChannel() : app(WaitingOwnText::class)->refusal($writing, $call, $run, $target, $this->topic($call), $ban) ?? app(OpeningCheck::class)->of($run, $target['room_id'], $target['person_id'], $via, $writing);

            if ($refusal !== null) {
                return $refusal instanceof ToolOutcome ? $refusal : ToolOutcome::error($refusal)->failedAs(AttemptFailure::Refusal);
            }
            $times = MessageTimes::of($call, $writing, Company::current()->timezone);
            if ($times instanceof Malformed) {
                return $times;
            }
            $scope = new CheckedTextScope($target['room_id'], true, $channel, [...$writing->facts($call, $run, $target), ...($paper?->facts() ?? [])], $thread->contact($target['room_id'], $target['person_id']));

            return new PreparedMessage($target, $scope, $ban !== null || $writing->needsApproval($call, $run, $target, $decision), $paper, $times, $decision, $ban);
        });
    }

    /** Modul psaní režimu tahu. */
    private function writing(AssistantTurn $turn): CustomerWriting
    {
        return $this->writings->get($turn->mode->value);
    }

    /** Téma, které Bára u textu označila, nebo `null`, když žádné platné neoznačila (drží ji každý zákaz). */
    private function topic(ToolCall $call): ?string
    {
        $topic = $call->input['topic'] ?? null;

        return is_string($topic) ? $this->areas->find($topic)?->name() : null;
    }
}
