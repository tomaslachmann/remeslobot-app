<?php

namespace App\Domain\Assistant\Tools\WriteCustomer;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Tools\Attempts\AnswerAttempts;
use App\Domain\Assistant\Tools\CheckedText\CheckedText;
use App\Domain\Assistant\Tools\CheckedText\CheckedTextScope;
use App\Domain\Assistant\Tools\CheckedText\TextAttempts;
use App\Domain\Assistant\Tools\HardCap\HardCapReached;
use App\Domain\Assistant\Tools\InitiatesCustomerMessage;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\TemplateDraft;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Rooms\Outbound\CheckedReply;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Origins\Assistant\AssistantOrigin;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateAreas;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Tenancy\CompanyContext;

/**
 * Vlastní text zákazníkovi z myšlení `write_customer(text)` (#1281 A2, ADR 0044): když se nehodí žádná šablona
 * ({@see SendCustomerTemplateTool}), napíše Bára zprávu sama a jde stejnou cestou jako odpověď v rozhovoru
 * ({@see ReplyCustomerTool}): sdílené jádro textu po kontrole ({@see CheckedText}) a kontrolní volání, tady druhem
 * pro zahajovanou zprávu ({@see InitiatedMessageCheck}). V téhle části text tvrzení nemá: smí jen to, co nic nového
 * neslibuje (doptání, připomenutí bez nového údaje), a odejde sám se stopou v deníku, bez karty a bez oznámení
 * (zakladatel 21. 11. 2026: „Odejde sama, stopa v deníku (Recommended)“). Slib nebo údaj bez opory neodejde nikdy
 * (zakladatel 7. 11. 2026 pro rozhovor): model dostane důvod a údaj si nejdřív přečte nástrojem znovu, když to jde (#1723), jinak ho vynechá, nebo se zeptá řemeslníka. Oporou jsou
 * i slova řemeslníka z karty, jejíž odpověď tah probudila (A3, `CueSource::checkFacts()`): co odpověděl na otázku
 * Hlídače, předá Bára zákazníkovi vlastními slovy bez další karty (zakladatel 21. 11. 2026: „Předá to sama (Recommended)“).
 *
 * Jiné jméno než `reply_customer`: myšlení nikomu neodpovídá, zahajuje. Nástroj zprávu jen ověří, pošle ji režim
 * ({@see TurnMode::handOver()}) s původem `assistant`; odchozí zprávy pak drží strop 3 zahájených zpráv denně, tiché
 * hodiny, zeď, zákaz kontaktu, přeověření před odesláním i oznámení AI (#36) beze změny. Pozdrav přidá původ
 * ({@see AssistantOrigin::greets()}), proto ho model nepíše. Třída rizika je `Free` jako u `reply_customer`: sama
 * odejde zpráva, která nic nového neslibuje.
 *
 * Pojistky před kontrolou (bez placeného volání): nejvýš jedna zpráva nebo karta na tah i dohromady se šablonou, nic
 * zákazníkovi se zákazem kontaktu, nic v režimu „mluvím jen já“ a nic nad tvrdým stropem útraty ({@see TemplateGuards}); tahu, který nad stropem začne, se
 * nástroj nenabízí ({@see offered()}). Místnost bez příchozí zprávy nemá kam psát. Pokusy si nástroj hlídá sám
 * ({@see TextAttempts}): nález a jeden další pokus; když dojdou, tah nekončí a Bára se může zeptat řemeslníka.
 *
 * TODO(#1281): tvrzení (termín, volný čas, sleva ze slov řemeslníka) s bránou podle druhu
 * tvrzení (`ClaimsStep` nad rozhraním místo `ReplyCustomerTool`) a karta s textem pro „navrhni“ (A4), do té doby
 * schéma tvrzení nemá a {@see defer()} kartu nezakládá.
 * Bára u textu označí, čeho se týká (`topic`; zakladatel 22. 11. 2026 „Bára oblast označí“, v kódu téma zprávy jako
 * `MessageTemplate::topic()`, ne `area()`, která je oblast samostatnosti); zpráva ho nese a kontrola ověří, že s celým
 * textem sedí ({@see InitiatedMessageCheck}). Hodnoty jsou z registru oblastí ({@see TemplateAreas}). Dohoda „nikdy
 * nezahajuj“ podle něj zatím nerozhoduje: vlastní text drží jakýkoli zákaz (#260, {@see CustomerStop::agreementTopic()}).
 *
 * TODO(#746): popis nástroje a pole `topic` jsou nový text pro model, eval případ chybí.
 *
 * @phpstan-import-type Focus from DossierSubject
 */
final readonly class WriteCustomerTool implements Free, InitiatesCustomerMessage, TextAttempts
{
    public const string NAME = 'write_customer';

    /**
     * Kolik neúspěšných volání jednoho druhu tah unese: nález a jeden další pokus (návrh §2.2), formální neúspěch (prázdný
     * text, porušený kontrakt) zvlášť se stejným stropem (#1716). Odmítnutí pojistkou se počítá jako nález. Tah po nich
     * nekončí: další volání už ke kontrole nejde ({@see scope()}).
     */
    public const int MAX_FAILED_CALLS = 2;

    public const string QUEUED = 'Zpráva je zařazená k odeslání zákazníkovi; odejde, jakmile to dovolí okno zpráv. Tím končíš.';

    public const string NO_ATTEMPTS = 'Pokusy na vlastní zprávu zákazníkovi došly, nic neodešlo. Zeptej se řemeslníka (ask_for_decision), nebo mlč.';

    public const string NO_CUSTOMER = 'Tady není zákazník, kterému psát, nic neodešlo.';

    public const string EMPTY = 'Zpráva nemá text, nic neodešlo.';

    /** Jak jádro textu po kontrole říká zprávě, která neprošla ({@see CheckedTextScope::$unsent}). */
    private const string UNSENT = 'Zpráva neodešla';

    private const string DESCRIPTION = 'Napíše zákazníkovi tvou vlastní zprávu, když se nehodí žádná šablona (send_customer_template). '
        .'Smí to, co zákazníkovi nic nového neříká ani neslibuje: doptat se ho, připomenout mu, co se čeká od něj, a říct, co uděláš ty (že se zeptáš řemeslníka a ozveš se); to slib za řemeslníka není. '
        .'Smí i to, co ti řemeslník právě odpověděl na tvou otázku (vstup zamyšlení je jeho odpověď na tvou kartu): předej to vlastními slovy, nic nepřidávej a slevu takhle nepředávej. Zpráva nemusí odejít hned (večer a v noci čeká do rána), proto v ní nepiš „dnes“ ani „zítra“: den jmenuj dnem v týdnu nebo datem. Den z odpovědi řemeslníka převeď podle toho, kdy odpověděl (answered u jeho odpovědi v settled_cards). '
        .'Před odesláním proběhne kontrola: cena, termín, sleva, slib, dostupnost ani stav věci bez opory neodejdou. Když kontrola něco najde, dostaneš důvod a máš jeden další pokus. '
        .'Co má slíbit, potvrdit nebo rozhodnout řemeslník, nepiš a zeptej se ho (ask_for_decision). '
        .'Nezdrav a nepředstavuj se: pozdrav i to, že jsi AI, se doplní samo. '
        .'Zákazníkovi tak pošleš nejvýš jednu zprávu za zamyšlení (i dohromady se send_customer_template) a tím zamyšlení končí. '
        .'V topic řekni, čeho se zpráva týká: appointments termínů, money peněz (faktura, záloha, platba, cena), messages všeho ostatního. Jedna zpráva, jedna oblast: co patří do jiné oblasti, do zprávy nepiš; kontrola ověří, že topic sedí s celým textem.';

    public function __construct(private TemplateDraft $drafts, private TemplateGuards $guards, private TurnJournal $journal, private CustomerOutbox $outbox, private TemplateAreas $areas) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(StrictSchema::object([
            'text' => ['type' => 'string', 'description' => 'Zpráva pro zákazníka, bez pozdravu.'],
            'topic' => ['type' => 'string', 'enum' => $this->areas->names(), 'description' => 'Čeho se zpráva týká.'],
        ]), StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        return self::class;
    }

    /** Zákazník místnosti, kam zpráva půjde, ze složky subjektu tahu; nikdy z argumentu modelu. */
    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return $this->focus($turn)['person_id'] ?? null;
    }

    /** Kartu s vlastním textem myšlení zatím nezakládá (TODO(#1281) A4); nástroj se nikdy nenavrhuje. */
    public function defer(ToolCall $call, ToolRun $run): null
    {
        return null;
    }

    /** Nad tvrdým stropem útraty se tahu nenabízí (zakladatel u #196), stejně jako šablona; pod ním ano. */
    public function offered(AssistantTurn $turn): bool
    {
        return ! HardCapReached::for($turn);
    }

    /** Jen Hlídač; zákazníkovi v rozhovoru odpovídá `reply_customer`. */
    public function modes(): array
    {
        return [AssistantMode::Watcher];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $turn = $run->turn;
        // Obnovený tah: zpráva pod klíčem volání už je, kontrola se neopakuje a nic se neposílá znovu.
        if ($this->outbox->hasMessageIn($turn->companyId, [$run->idempotencyKey])) {
            return new ToolOutcome(self::QUEUED, endsTurn: true);
        }
        $scope = $this->guards->already($turn) ?? $this->notSent($run) ?? $this->scope($call, $turn);
        if ($scope instanceof ToolOutcome) {
            return $scope;
        }
        $text = app(CheckedText::class)->of($call, $run, $scope);

        return is_array($text) ? new ToolOutcome(self::QUEUED, reply: new CheckedReply($text['text'], $text['claims'], topic: $this->topic($call)), endsTurn: true) : $text;
    }

    /** Nález kontroly: s dalším pokusem dostane model `$retry`, bez něj důvod a tah jde dál (zeptá se řemeslníka). */
    public function finding(AssistantTurn $turn, string $retry, ?string $reason = null): ToolOutcome
    {
        return $this->attempts()->found($turn, $retry, $reason);
    }

    /** Formální neúspěch: pokus na nález nespotřebuje, má vlastní strop (#1716). */
    public function malformed(AssistantTurn $turn, string $retry, ?string $reason = null): ToolOutcome
    {
        return $this->attempts()->malformed($turn, $retry, $reason);
    }

    /**
     * Obnovený tah přehrává volání, které výsledek už má a zpráva pod jeho klíčem není, takže neodešlo. Text, který
     * kontrola nebo odchozí zprávy zamítly, se znovu neověřuje ani neposílá.
     */
    private function notSent(ToolRun $run): ?ToolOutcome
    {
        return $this->journal->steps($run->turn)->hasResultUnder($run->idempotencyKey) ? $this->attempts()->replayed($run->turn, self::UNSENT.CheckedText::REWRITE) : null;
    }

    /**
     * Kam a jak text jde, nebo proč volání nesmí ani ke kontrole: došly pokusy, text je prázdný, subjekt nemá zákazníka
     * s místností, do které jde odepsat, nebo platí pojistka myšlení. Místnost je zákazníka ze složky subjektu tahu,
     * stejná jako pro bránu ({@see person()}); kanál scénáře je kanál poslední příchozí zprávy místnosti, stejně jako
     * v rozhovoru kanál vstupu tahu (odchozí zprávy pak posílají jeho kanálem psané odpovědi). Časová osa se bere
     * z kontejneru až při volání, nástroj žije celý běh workeru.
     */
    private function scope(ToolCall $call, AssistantTurn $turn): CheckedTextScope|ToolOutcome
    {
        if ($this->attempts()->exhausted($turn)) {
            return ToolOutcome::error(self::NO_ATTEMPTS);
        }
        $text = $call->input['text'] ?? null;
        if (! is_string($text) || trim($text) === '') {
            return $this->malformed($turn, self::EMPTY);
        }

        return CompanyContext::run($turn->companyId, function () use ($turn, $call): CheckedTextScope|ToolOutcome {
            $focus = $this->focus($turn);
            $room = $focus['room_id'] ?? null;
            $channel = $room === null ? null : app(RoomTimeline::class)->replyChannel($room, null);
            if ($room === null || $channel === null) {
                return ToolOutcome::error(self::NO_CUSTOMER);
            }
            $refusal = $this->guards->initiating($turn, $room, CustomerStop::agreementTopic(null, $this->topic($call)), $focus['job_id'] ?? null);

            return $refusal === null ? new CheckedTextScope($room, InitiatedMessageCheck::NAME, $this, true, self::UNSENT, $channel) : ToolOutcome::error($refusal);
        });
    }

    /** Téma, které Bára u textu označila, nebo `null`, když žádné platné neoznačila (drží ji každý zákaz). */
    private function topic(ToolCall $call): ?string
    {
        $topic = $call->input['topic'] ?? null;

        return is_string($topic) ? $this->areas->find($topic)?->name() : null;
    }

    /** Pokusy tahu na vlastní zprávu; registr rozhodnutí brány se bere z kontejneru až při volání (závisí na nástrojích). */
    private function attempts(): AnswerAttempts
    {
        return new AnswerAttempts($this->journal, app(GateDecisions::class), self::NAME, self::MAX_FAILED_CALLS, self::NO_ATTEMPTS, endsTurn: false);
    }

    /**
     * Ohnisko složky subjektu tahu, nebo `null`, když subjekt mezitím zmizel.
     *
     * @return Focus|null
     */
    private function focus(AssistantTurn $turn): ?array
    {
        return $this->drafts->focus($turn->companyId, $turn->subjectType, $turn->subjectId);
    }
}
