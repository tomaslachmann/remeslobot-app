<?php

namespace App\Domain\Assistant\Tools\WriteCustomer;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\InitiatedMessage\Writing\CustomerWriting;
use App\Domain\Assistant\InitiatedMessage\Writing\CustomerWritings;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\Malformed;
use App\Domain\Assistant\Outgoing\OutgoingChannel;
use App\Domain\Assistant\Outgoing\OutgoingChannels;
use App\Domain\Assistant\Outgoing\OutgoingText;
use App\Domain\Assistant\Tools\CheckedText\CheckedText;
use App\Domain\Assistant\Tools\CheckedText\CheckedTextScope;
use App\Domain\Assistant\Tools\HardCap\HardCapReached;
use App\Domain\Assistant\Tools\InitiatesCustomerMessage;
use App\Domain\Assistant\Tools\PendingNotice;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Rooms\Outbound\CheckedReply;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Initiated\InitiatedChannel;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateAreas;
use App\Support\Tenancy\CompanyContext;

/**
 * Vlastní text zákazníkovi `write_customer(text, topic, room_id?, person_id?, name?)` (#1281 A2, #1997, ADR 0044): Bára
 * píše zákazníkovi sama svými slovy, ať je to myšlení Hlídače, když se nehodí žádná šablona ({@see SendCustomerTemplateTool}),
 * nebo rozhovor s řemeslníkem (doptání, vzkaz na jeho pokyn; zakladatel 13. 12. 2026: „ano? to je clekem core feunkionalita
 * báry proč by to neměla umět ?“). Text jde stejnou cestou jako odpověď v rozhovoru ({@see ReplyCustomerTool}): sdílené
 * jádro textu zákazníkovi ({@see CheckedText}) a šev odchozího textu ({@see OutgoingText}) s kontrolou zahajované zprávy
 * ({@see InitiatedMessageCheck}). V téhle části text tvrzení nemá: smí jen to, co nic nového neslibuje (doptání,
 * připomenutí bez nového údaje), a odejde sám se stopou v deníku, bez karty (zakladatel 21. 11. 2026: „Odejde sama, stopa
 * v deníku (Recommended)“). Slib nebo údaj bez opory neodejde nikdy (zakladatel 7. 11. 2026 pro rozhovor): model dostane
 * důvod a údaj si nejdřív přečte nástrojem znovu, když to jde (#1723). Oporou jsou i slova řemeslníka z karty, jejíž
 * odpověď tah Hlídače probudila (A3, `CueSource::checkFacts()`).
 *
 * Co se liší podle režimu tahu, říká modul psaní ({@see CustomerWriting} z registru {@see CustomerWritings}): komu zpráva
 * jde (Hlídač zákazníkovi ze složky subjektu, řemeslník podle `room_id`, `person_id` nebo jména), pojistky a dohoda
 * o zprávách ({@see OwnTextAgreement}), kolik zpráv tah unese, jestli jím tah končí, kanál odchozího textu a oznámení
 * řemeslníkovi ({@see PendingNotice}). Nástroj zprávu jen ověří, pošle ji režim ({@see TurnMode::handOver()}) do místnosti
 * z výsledku ({@see ToolOutcome::$replyRoom}) s původem podle režimu: Hlídač `assistant` (strop 3 zahájených zpráv denně,
 * tiché hodiny), řemeslník `tradesman` (odejde hned; zakladatel 16. 12. 2026: „Na můj pokyn odejde hned (Doporučeno)“).
 * Zeď, zákaz kontaktu podle původu, přeověření i oznámení AI (#36) drží odchozí zprávy beze změny. Pozdrav kód lepí jen
 * před šablonu, před text modelu ne (#2033). Třída rizika je `Free` jako u `reply_customer`; nad tvrdým stropem útraty se
 * nástroj tahu nenabízí ({@see offered()}). Kanál scénáře je kanál, kterým zahajovaná zpráva opravdu odejde
 * ({@see InitiatedChannel}).
 *
 * TODO(#1281): tvrzení (termín, volný čas, sleva ze slov řemeslníka) s bránou podle druhu tvrzení a karta s textem pro
 * „navrhni“ (A4), do té doby schéma tvrzení nemá a {@see defer()} kartu nezakládá.
 * Bára u textu označí, čeho se týká (`topic`; zakladatel 22. 11. 2026 „Bára oblast označí“, v kódu téma zprávy jako
 * `MessageTemplate::topic()`, ne `area()`, která je oblast samostatnosti); zpráva ho nese a kontrola ověří, že s celým
 * textem sedí ({@see InitiatedMessageCheck}). Hodnoty jsou z registru oblastí ({@see TemplateAreas}). Dohoda „nikdy
 * nezahajuj“ podle něj zatím nerozhoduje: vlastní text drží jakýkoli zákaz (#260, {@see CustomerStop::agreementTopic()}).
 *
 * TODO(#746): popis nástroje a pole `topic` jsou nový text pro model, eval případ chybí.
 */
final readonly class WriteCustomerTool implements Free, InitiatesCustomerMessage
{
    public const string NAME = 'write_customer';

    /**
     * Kolik neúspěšných volání jednoho druhu tah unese: nález a jeden další pokus (návrh §2.2), formální neúspěch (prázdný
     * text, porušený kontrakt) zvlášť se stejným stropem (#1716). Tah po nich nekončí: další volání už ke kontrole nejde
     * (kanál odchozího textu modulu psaní, {@see CustomerWriting::channel()}).
     */
    public const int MAX_FAILED_CALLS = 2;

    public const string QUEUED = 'Zpráva je zařazená k odeslání zákazníkovi; odejde, jakmile to dovolí okno zpráv. Tím končíš.';

    public const string NO_ATTEMPTS = 'Pokusy na vlastní zprávu zákazníkovi došly, nic neodešlo. Zeptej se řemeslníka (ask_for_decision), nebo mlč.';

    public const string NO_CUSTOMER = 'Tady není zákazník, kterému psát, nic neodešlo.';

    public const string EMPTY = 'Zpráva nemá text, nic neodešlo.';

    /** Jak šev odchozího textu říká zprávě, která neprošla ({@see OutgoingChannel::unsent()}). */
    public const string UNSENT = 'Zpráva neodešla';

    private const string DESCRIPTION = 'Napíše zákazníkovi tvou vlastní zprávu tvými slovy: při zamyšlení, když se nehodí žádná šablona (send_customer_template), a v rozhovoru s řemeslníkem, když ti řekne, ať se zákazníkovi ozveš nebo se ho na něco zeptáš („ozvi se mu, ať pošle fotky“), nebo když se zákazníka potřebuješ sama doptat na údaj, který chybí. '
        .'Smí to, co zákazníkovi nic nového neříká ani neslibuje: doptat se ho, připomenout mu, co se čeká od něj, a říct, co uděláš ty (že se zeptáš řemeslníka a ozveš se); to slib za řemeslníka není. '
        .'Smí i to, co ti řemeslník právě odpověděl na tvou otázku (vstup zamyšlení je jeho odpověď na tvou kartu): předej to vlastními slovy, nic nepřidávej a slevu takhle nepředávej. Zpráva ze zamyšlení nemusí odejít hned (večer a v noci čeká do rána), proto v ní nepiš „dnes“ ani „zítra“: den jmenuj dnem v týdnu nebo datem. Den z odpovědi řemeslníka převeď podle toho, kdy odpověděl (answered u jeho odpovědi v settled_cards). '
        .'Před odesláním proběhne kontrola: cena, termín, sleva, slib, dostupnost ani stav věci bez opory neodejdou. Když kontrola něco najde, dostaneš důvod a máš jeden další pokus. '
        .'Co má slíbit, potvrdit nebo rozhodnout řemeslník, nepiš a zeptej se ho (ask_for_decision). '
        .'Zprávu napiš celou, i s pozdravem a oslovením; kód před ni přidá jen představení, a to jen když o něm máš v kontextu větu (pak se řiď jí). Sama se nepředstavuj. '
        .'Při zamyšlení píšeš zákazníkovi zamyšlení, room_id, person_id ani name nevyplňuj; pošleš mu nejvýš jednu zprávu za zamyšlení (i dohromady se send_customer_template) a tím zamyšlení končí. '
        .'V rozhovoru s řemeslníkem urči zákazníka jistě (person_id, room_id z jeho zprávy, číslo nebo celé jméno v 1. pádě). Zpráva odejde hned, témuž zákazníkovi nejvýš jedna za tah, a pak řemeslníkovi v odpovědi řekni, co jsi napsala nebo na co ses zeptala. Když ti vzkaz diktuje jeho jménem nebo chce znění před odesláním vidět, použij místo toho draft_customer_message. '
        .'V topic řekni, čeho se zpráva týká: appointments termínů, money peněz (faktura, záloha, platba, cena), messages všeho ostatního. Jedna zpráva, jedna oblast: co patří do jiné oblasti, do zprávy nepiš; kontrola ověří, že topic sedí s celým textem.';

    private const string TARGET = 'Jen v rozhovoru s řemeslníkem, při zamyšlení vynech. ';

    public function __construct(private CustomerOutbox $outbox, private TemplateAreas $areas, private CustomerWritings $writings) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'text' => ['type' => 'string', 'description' => 'Celá zpráva pro zákazníka i s pozdravem, pokud ji nezačne představení.'],
                'topic' => ['type' => 'string', 'enum' => $this->areas->names(), 'description' => 'Čeho se zpráva týká.'],
                'person_id' => ['type' => 'string', 'description' => self::TARGET.'ID člověka z výsledku nástroje, tohoto tahu i dřívějšího.'],
                'room_id' => ['type' => 'string', 'description' => self::TARGET.'ID místnosti zákazníka, jak ho máš u zprávy řemeslníka nebo v rozhovoru.'],
                'name' => ['type' => 'string', 'maxLength' => 120, 'description' => self::TARGET.'Celé jméno v 1. pádě, nebo číslo či e-mail, který řemeslník řekl.'],
            ],
            'required' => ['text', 'topic'],
            'additionalProperties' => false,
        ], StrictSchema::JSON_FLAGS));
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

    /** Kartu s vlastním textem zatím nezakládá (TODO(#1281) A4); nástroj se nikdy nenavrhuje. */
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
        // Obnovený tah: zpráva pod klíčem volání už je, kontrola se neopakuje a nic se neposílá znovu.
        if ($this->outbox->hasMessageIn($run->turn->companyId, [$run->idempotencyKey])) {
            return new ToolOutcome($writing->queued(), endsTurn: $writing->endsTurn(), pendingNotice: $writing->notice($call, $run, $this->topic($call)));
        }
        $already = $writing->already($run);
        if ($already !== null) {
            return $already;
        }
        $room = null;
        $verdict = app(OutgoingText::class)->judge(app(OutgoingChannels::class)->get($writing->channel()), $run, function () use ($call, $run, $writing, &$room) {
            return $this->draft($call, $run, $writing, $room);
        });

        return $verdict->draft === null || $room === null
            ? $verdict->outcome()
            : new ToolOutcome($writing->queued(), reply: new CheckedReply($verdict->draft->text, $verdict->draft->claims, topic: $this->topic($call)), endsTurn: $writing->endsTurn(), pendingNotice: $writing->notice($call, $run, $this->topic($call)), replyRoom: $room);
    }

    /**
     * Návrh zprávy, nebo proč volání nesmí ani ke kontrole: text je prázdný, zákazníka nejde určit nebo mu není kudy psát,
     * nebo platí pojistka či dohoda modulu psaní. Místnost příjemce vrátí v `$room`. Kanál scénáře je kanál, kterým
     * zahajovaná zpráva opravdu odejde ({@see InitiatedChannel}). Pravidlo se bere z kontejneru až při volání, nástroj žije
     * celý běh workeru ({@see TurnTools}).
     */
    private function draft(ToolCall $call, ToolRun $run, CustomerWriting $writing, ?string &$room): Draft|Malformed|ToolOutcome
    {
        $text = $call->input['text'] ?? null;
        if (! is_string($text) || trim($text) === '') {
            return new Malformed(self::EMPTY);
        }
        $scope = CompanyContext::run($run->turn->companyId, function () use ($run, $call, $writing): CheckedTextScope|ToolOutcome {
            $target = $writing->target($call, $run);
            if ($target instanceof ToolOutcome) {
                return $target;
            }
            $channel = app(InitiatedChannel::class)->of($target['room_id']);
            $refusal = $channel === null ? self::NO_CUSTOMER : $writing->refusal($run, $target, $this->topic($call));

            return $refusal === null ? new CheckedTextScope($target['room_id'], true, $channel) : ToolOutcome::error($refusal);
        });
        if ($scope instanceof ToolOutcome) {
            return $scope;
        }
        $room = $scope->roomId;

        return app(CheckedText::class)->of($call, $run, $scope);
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
