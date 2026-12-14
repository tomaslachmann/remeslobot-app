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
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\Malformed;
use App\Domain\Assistant\Outgoing\OutgoingChannels;
use App\Domain\Assistant\Outgoing\OutgoingText;
use App\Domain\Assistant\Outgoing\WatcherMessage\WatcherMessageChannel;
use App\Domain\Assistant\Tools\CheckedText\CheckedText;
use App\Domain\Assistant\Tools\CheckedText\CheckedTextScope;
use App\Domain\Assistant\Tools\HardCap\HardCapReached;
use App\Domain\Assistant\Tools\InitiatesCustomerMessage;
use App\Domain\Assistant\Tools\PendingNotice;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Notice\TemplateNotice;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\TemplateDraft;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Rooms\Outbound\CheckedReply;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Origins\Assistant\AssistantOrigin;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateAreas;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Tenancy\CompanyContext;

/**
 * Vlastní text zákazníkovi z myšlení `write_customer(text)` (#1281 A2, ADR 0044): když se nehodí žádná šablona
 * ({@see SendCustomerTemplateTool}), napíše Bára zprávu sama a jde stejnou cestou jako odpověď v rozhovoru
 * ({@see ReplyCustomerTool}): sdílené jádro textu zákazníkovi ({@see CheckedText}) a šev odchozího textu
 * ({@see OutgoingText}) kanálem {@see WatcherMessageChannel}, tady s kontrolou zahajované zprávy ({@see InitiatedMessageCheck}). V téhle části text tvrzení nemá: smí jen to, co nic nového
 * neslibuje (doptání, připomenutí bez nového údaje), a odejde sám se stopou v deníku, bez karty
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
 * Zahájit zprávu smí Bára, dokud jí to dovoluje dohoda o samostatnosti v oblasti zpráv ({@see OwnTextAgreement}, #2023):
 * nová firma ji dostane jako výchozí a uživatel ji může změnit na „zeptej se“; pak nástroj odmítne s důvodem a nic
 * nezaloží. Předání pokynu nebo slov řemeslníka z karty, na kterou v tomhle tahu odpověděl, dohoda nedrží. Třída rizika
 * zůstává `Free`: s povolením zpráva odejde sama, bez karty; při úrovni „udělá a dá vědět“ dostane řemeslník po předání
 * oznámení s textem zprávy ({@see PendingNotice}, {@see TemplateNotice}; zakladatel 14. 12. 2026: „Oznámení po odeslání
 * (Doporučeno)“), u předání jeho slov ne.
 *
 * Pojistky před kontrolou (bez placeného volání): nejvýš jedna zpráva nebo karta na tah i dohromady se šablonou, nic
 * zákazníkovi se zákazem kontaktu, nic v režimu „mluvím jen já“ a nic nad tvrdým stropem útraty ({@see TemplateGuards}); tahu, který nad stropem začne, se
 * nástroj nenabízí ({@see offered()}). Zákazníkovi, který ještě nenapsal, jde zpráva na zapsaný kontakt (#1936). Pokusy hlídá šev podle kanálu
 * ({@see WatcherMessageChannel}): nález a jeden další pokus; když dojdou, tah nekončí a Bára se může zeptat řemeslníka.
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
final readonly class WriteCustomerTool implements Free, InitiatesCustomerMessage
{
    public const string NAME = 'write_customer';

    /**
     * Kolik neúspěšných volání jednoho druhu tah unese: nález a jeden další pokus (návrh §2.2), formální neúspěch (prázdný
     * text, porušený kontrakt) zvlášť se stejným stropem (#1716). Tah po nich nekončí: další volání už ke kontrole nejde
     * ({@see WatcherMessageChannel}).
     */
    public const int MAX_FAILED_CALLS = 2;

    public const string QUEUED = 'Zpráva je zařazená k odeslání zákazníkovi; odejde, jakmile to dovolí okno zpráv. Tím končíš.';

    public const string NO_ATTEMPTS = 'Pokusy na vlastní zprávu zákazníkovi došly, nic neodešlo. Zeptej se řemeslníka (ask_for_decision), nebo mlč.';

    public const string NO_CUSTOMER = 'Tady není zákazník, kterému psát, nic neodešlo.';

    public const string EMPTY = 'Zpráva nemá text, nic neodešlo.';

    /** Jak šev odchozího textu říká zprávě, která neprošla ({@see WatcherMessageChannel::unsent()}). */
    public const string UNSENT = 'Zpráva neodešla';

    private const string DESCRIPTION = 'Napíše zákazníkovi tvou vlastní zprávu, když se nehodí žádná šablona (send_customer_template). '
        .'Smí to, co zákazníkovi nic nového neříká ani neslibuje: doptat se ho, připomenout mu, co se čeká od něj, a říct, co uděláš ty (že se zeptáš řemeslníka a ozveš se); to slib za řemeslníka není. '
        .'Smí i to, co ti řemeslník právě odpověděl na tvou otázku (vstup zamyšlení je jeho odpověď na tvou kartu): předej to vlastními slovy, nic nepřidávej a slevu takhle nepředávej. Zpráva nemusí odejít hned (večer a v noci čeká do rána), proto v ní nepiš „dnes“ ani „zítra“: den jmenuj dnem v týdnu nebo datem. Den z odpovědi řemeslníka převeď podle toho, kdy odpověděl (answered u jeho odpovědi v settled_cards). '
        .'Před odesláním proběhne kontrola: cena, termín, sleva, slib, dostupnost ani stav věci bez opory neodejdou. Když kontrola něco najde, dostaneš důvod a máš jeden další pokus. '
        .'Co má slíbit, potvrdit nebo rozhodnout řemeslník, nepiš a zeptej se ho (ask_for_decision). '
        .'Nezdrav a nepředstavuj se: pozdrav i to, že jsi AI, se doplní samo. '
        .'Zákazníkovi tak pošleš nejvýš jednu zprávu za zamyšlení (i dohromady se send_customer_template) a tím zamyšlení končí. '
        .'V topic řekni, čeho se zpráva týká: appointments termínů, money peněz (faktura, záloha, platba, cena), messages všeho ostatního. Jedna zpráva, jedna oblast: co patří do jiné oblasti, do zprávy nepiš; kontrola ověří, že topic sedí s celým textem.';

    public function __construct(
        private TemplateDraft $drafts,
        private TemplateGuards $guards,
        private CustomerOutbox $outbox,
        private TemplateAreas $areas,
        private TemplateNotice $notices,
    ) {}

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
            return new ToolOutcome(self::QUEUED, endsTurn: true, pendingNotice: $this->notice($call, $run));
        }
        $already = $this->guards->already($turn);
        if ($already !== null) {
            return $already;
        }
        $verdict = app(OutgoingText::class)->judge(app(OutgoingChannels::class)->get(WatcherMessageChannel::NAME), $run, fn () => $this->draft($call, $run));

        return $verdict->draft === null
            ? $verdict->outcome()
            : new ToolOutcome(self::QUEUED, reply: new CheckedReply($verdict->draft->text, $verdict->draft->claims, topic: $this->topic($call)), endsTurn: true, pendingNotice: $this->notice($call, $run));
    }

    /**
     * Návrh zprávy, nebo proč volání nesmí ani ke kontrole: text je prázdný, subjekt nemá zákazníka, kterému jde napsat,
     * nebo platí pojistka myšlení. Místnost je zákazníka ze složky subjektu tahu, stejná jako pro bránu ({@see person()});
     * kdo ještě nenapsal, dostane ji na zapsaný kontakt ({@see TemplateDraft::reachableFocus()}, #1936). Kanál scénáře je
     * kanál poslední příchozí zprávy místnosti, stejně jako v rozhovoru kanál vstupu tahu (odchozí zprávy pak posílají
     * jeho kanálem psané odpovědi); bez příchozí zprávy kanál první zprávy ({@see PersonContact::firstChannel()}). Časová osa se bere z kontejneru až při
     * volání, nástroj žije celý běh workeru.
     */
    private function draft(ToolCall $call, ToolRun $run): Draft|Malformed|ToolOutcome
    {
        $turn = $run->turn;
        $text = $call->input['text'] ?? null;
        if (! is_string($text) || trim($text) === '') {
            return new Malformed(self::EMPTY);
        }
        $scope = CompanyContext::run($turn->companyId, function () use ($run, $turn, $call): CheckedTextScope|ToolOutcome {
            $focus = $this->drafts->reachableFocus($run);
            $room = $focus['room_id'] ?? null;
            $channel = $room === null ? null : app(RoomTimeline::class)->replyChannel($room, null) ?? app(PersonContact::class)->firstChannel($room);
            if ($room === null || $channel === null) {
                return ToolOutcome::error(self::NO_CUSTOMER);
            }
            $refusal = $this->guards->initiating($turn, $room, CustomerStop::agreementTopic(null, $this->topic($call)), $focus['job_id'] ?? null)
                ?? $this->agreement()->refusal($run, $room, $focus['person_id'] ?? null, $this->topic($call));

            return $refusal === null ? new CheckedTextScope($room, true, $channel) : ToolOutcome::error($refusal);
        });

        return $scope instanceof ToolOutcome ? $scope : app(CheckedText::class)->of($call, $run, $scope);
    }

    /**
     * Oznámení řemeslníkovi o zprávě, které jádro tahu založí po předání ({@see PendingNotice}), když ho dohoda chce
     * ({@see OwnTextAgreement::tells()}). Text složí až po předání ze zprávy pod klíčem volání a podle jejího stavu
     * ({@see TemplateNotice::queued()}): zpráva zdržená na okno zpráv „odejde“, jinak „napsala jsem“. Obnovený tah ho dostane
     * stejně; založení drží klíč volání.
     */
    private function notice(ToolCall $call, ToolRun $run): ?PendingNotice
    {
        return CompanyContext::run($run->turn->companyId, function () use ($call, $run): ?PendingNotice {
            $focus = $this->drafts->reachableFocus($run);
            $room = $focus['room_id'] ?? null;

            return $room !== null && $this->agreement()->tells($run, $room, $focus['person_id'] ?? null, $this->topic($call))
                ? new PendingNotice(fn (): string => $this->notices->queued($run->turn, $run->idempotencyKey), null)
                : null;
        });
    }

    /**
     * Dohoda o vlastním textu z kontejneru až při volání, jako šev odchozího textu výš: nástroj žije v registru celý běh
     * workeru ({@see TurnTools}), povolení oblastí ale patří portu brány, který test nahradí až po sestavení registru.
     */
    private function agreement(): OwnTextAgreement
    {
        return app(OwnTextAgreement::class);
    }

    /** Téma, které Bára u textu označila, nebo `null`, když žádné platné neoznačila (drží ji každý zákaz). */
    private function topic(ToolCall $call): ?string
    {
        $topic = $call->input['topic'] ?? null;

        return is_string($topic) ? $this->areas->find($topic)?->name() : null;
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
