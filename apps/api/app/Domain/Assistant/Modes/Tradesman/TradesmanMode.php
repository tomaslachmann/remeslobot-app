<?php

namespace App\Domain\Assistant\Modes\Tradesman;

use App\Domain\AccessGrants\AccessGrants;
use App\Domain\Actions\Actor;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\Dossier\Subjects\Company\KnownAboutMember;
use App\Domain\Assistant\Context\Dossier\Subjects\Company\KnownSoFar;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\TurnFallback;
use App\Domain\Assistant\InitiatedMessage\InitiatedDelivery;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\AsksInAnswer;
use App\Domain\Assistant\Modes\ModeContext;
use App\Domain\Assistant\Modes\NoToolCallAdvice;
use App\Domain\Assistant\Modes\Tradesman\Answer\TradesmanFinish;
use App\Domain\Assistant\Modes\Tradesman\ContactQuestions\ContactQuestionBrief;
use App\Domain\Assistant\Modes\Tradesman\Totals\TotalsCheck;
use App\Domain\Assistant\Modes\TurnScope;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\ToolMemory\RemembersToolResults;
use App\Domain\Assistant\ToolMemory\ToolMemoryPolicy;
use App\Domain\Assistant\ToolMemory\ToolMemoryReach;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnFinish;
use App\Domain\Company\Company;
use App\Domain\Conversation\Kinds\Block\BlockKind;
use App\Domain\Conversation\Stream\ConversationStream;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rules\Activities\Activities;
use App\Domain\Rules\Kinds\Autonomy\AutonomyRules;
use App\Domain\Rules\RuleTargets;
use Carbon\CarbonImmutable;
use Closure;

/**
 * Režim řemeslník (návrh §1.5, #219): rozhovor řemeslníka s parťákem v aplikaci. Nastavení `effort: low`, `thinking: adaptive`, výchozí model
 * v `config/ai.php` (`ai.modes`, Sonnet 5.5), strop 8 volání nástrojů (§1.3), víc nástrojů v jedné odpovědi smí (jedno volání na odpověď jen v režimech zákazníka).
 *
 * Řemeslníkovi jde odpověď jako stream `text_delta` do aplikace, přemýšlení před voláním nástroje jako `thinking_delta`
 * ({@see TurnRelay}) a pak obojí jako záznam rozhovoru; bloky z nástrojů jako záznamy rozhovoru ({@see ConversationDelivery}). Tah, který sečetl peníze (`get_total`, #923),
 * text proudem nepouští a přemýšlení nikam nepřikládá: odpověď předá až po kontrole částek ({@see TotalsCheck}).
 * Parťák jedná za ověřeného vlastníka rozhovoru ({@see ConversationOwner}).
 *
 * Zákazníkovi odsud jde jen to, co Bára napíše svými slovy pod dohodou o zprávách (`write_customer`, #1997; zakladatel
 * 13. 12. 2026: „ano? to je clekem core feunkionalita báry proč by to neměla umět ?“): po kontrole ji režim předá
 * sdíleným doručením zahajované zprávy ({@see InitiatedDelivery}) s původem z výsledku: na výslovný pokyn `tradesman`
 * (odejde hned, bez tichých hodin a stropu; zakladatel 16. 12. 2026: „Na můj pokyn odejde hned (Doporučeno)“), z vlastní
 * iniciativy `assistant`. Tah pokračuje odpovědí řemeslníkovi. Původní invariant §1.3 „z režimu řemeslníka zákazníkovi nic“ tím neplatí (ADR 0041, dodatek 16. 12. 2026).
 * Při záloze zákazníkovi nic nepředá a zálohou je jen otázka řemeslníkovi. Nástroj zprávy je jeden (#2064): o tom, jestli
 * zpráva odejde hned, nebo počká na jeho ano, rozhoduje dohoda o zprávách a jeho přání znění nejdřív vidět, ne volba nástroje.
 *
 * Dohodu, kterou řemeslník řekne větou, Bára navrhne nástrojem `propose_rule` (#261); paměť má
 * režim celou (`remember`, `forget_memory`, hledání přes druh `memories`, vybavování podle posluchače).
 * Zápisník (#299): nástroj `notebook` zapisuje do seznamů, které si řemeslník nebo Bára pojmenuje, a mění stav záznamů.
 * Připomínka (#300) je záznam téhož nástroje s časem `remind_at` a volitelným opakováním; v čas ji pošle kód oznámením
 * a pushem bez volání modelu.
 *
 * Výsledky nástrojů si Bára pamatuje do dalších tahů rozhovoru ({@see RemembersToolResults}, #1660): rozhodnutí
 * zakladatele 27. 11. 2026 „Střední (Doporučeno)“, výsledky z posledních 6 zpráv, nejvýš 3 dny staré.
 */
final readonly class TradesmanMode implements AsksInAnswer, RemembersToolResults
{
    use NoToolCallAdvice;

    public function __construct(
        private AccessGrants $access,
        private ConversationDelivery $delivery,
        private ConversationStream $stream,
        private TradesmanFinish $finishing,
        private TotalsCheck $totals,
        private ContactQuestionBrief $contactQuestions,
        private KnownSoFar $knownSoFar,
        private KnownAboutMember $knownAboutMember,
        private InitiatedDelivery $initiated,
        private AutonomyRules $autonomy,
        private Activities $activities,
    ) {}

    public function name(): string
    {
        return AssistantMode::Tradesman->value;
    }

    public function mode(): AssistantMode
    {
        return AssistantMode::Tradesman;
    }

    /**
     * Za subjektem jako data otázka „soukromý i zákazník“ ({@see ContactQuestionBrief}, #1571) a co Bára o firmě ví a co ne
     * (`known_so_far`, stejně jako porada ve složce firmy, #1499) i co o řemeslníkovi ještě nemá ({@see KnownAboutMember}, #1647):
     * na chybějící údaj se doptá sama, když ho potřebuje.
     *
     * Vedle toho `autonomy`: co smí sama podle dohod celé firmy, a zákazy ({@see AutonomyRules::forModel()}, totéž co složka
     * myšlení, #1618, #56). Podle toho jedná, takže to má jako fakt v každém tahu;
     * bez něj tah o dohodách nesl jen `free_agreements: 0` a `template_agreements: false` a Haiku řekl, že žádnou dohodu
     * nemá (živá zkouška 20. 12. 2026). Přehled pro konkrétního zákazníka nese čtení člověka a zakázky ze stejné funkce.
     */
    public function context(AssistantTurn $turn, TurnInputs $inputs): ModeContext
    {
        $known = json_encode([
            'known_so_far' => [...$this->knownSoFar->of(Company::current()), ...$this->knownAboutMember->of(ConversationOwner::membership($turn))],
            ...$this->autonomy->forModel(app(RuleTargets::class)->company()),
            // Co sama od sebe nedělá, ať to nenabídne (#2538, scénář 45).
            ...$this->activities->forModel(),
            'access' => $this->access->overview(ConversationOwner::of($turn), CarbonImmutable::now()),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return new ModeContext(afterSubject: [...$this->contactQuestions->for($turn), $known]);
    }

    /** Parťák jedná za vlastníka rozhovoru, ověřeného členstvím (z #212). */
    public function actor(AssistantTurn $turn): Actor
    {
        return Actor::assistantFor($turn->companyId, ConversationOwner::of($turn));
    }

    /** Zákazník tahu není: rozsah určí nástroj z cílového agregátu. */
    public function scope(AssistantTurn $turn): TurnScope
    {
        return TurnScope::byTool();
    }

    /** Mluví s vlastníkem rozhovoru: paměť firmy a co Bára ví o něm samotném. */
    public function memoryAudience(AssistantTurn $turn): MemoryAudience
    {
        return MemoryAudience::member(ConversationOwner::of($turn));
    }

    /** Na pojistce kol záloha: řemeslník dostane, co tah nestihl. */
    public function atRoundGuard(AssistantTurn $turn): TurnFinish
    {
        return TurnFinish::fallBack(FallbackReason::ToolLimit);
    }

    public function answerTool(): ?string
    {
        return null;
    }

    /** Posledních 6 tahů, nejvýš 72 hodin; blok do 28 000 znaků, jeden výsledek do 14 000 (#1492 §6; stropy podle měření #1715: výchozí stránka výpisu má 20 řádků, tedy až 8 500 znaků zakázek a 11 600 nákladů s realisticky dlouhými texty, s rezervou 15 %). */
    public function toolMemory(): ToolMemoryPolicy
    {
        return new ToolMemoryPolicy(turns: 6, maxAgeHours: 72, totalChars: 28000, resultChars: 14000);
    }

    /** Rozhovor řemeslníka patří pořád jemu (#1662). */
    public function toolMemorySince(AssistantTurn $turn): ?CarbonImmutable
    {
        return null;
    }

    /** Jen vlastní rozhovor: sloučení lidí ani přiřazení místnosti ho nemění (#1719). */
    public function toolMemoryReach(AssistantTurn $turn): ToolMemoryReach
    {
        return ToolMemoryReach::exact($turn, $this->scope($turn)->person(null));
    }

    public function instructions(): string
    {
        return (string) file_get_contents(__DIR__.'/instructions.md');
    }

    /**
     * Rozhodnutí zakladatele 5. 12. 2026: „nejdriv zkus.   haiku s. premyslenim - kdyztak sonnet“ a po živé zkoušce
     * „Přepnout na Sonnet (Doporučeno)“. Haiku s přemýšlením nespojilo větu řemeslníka se zákaznicí zakázky, Sonnet ano.
     */
    public function thinking(): Thinking
    {
        return Thinking::Adaptive;
    }

    public function effort(): Effort
    {
        return Effort::Low;
    }

    public function parallelToolCalls(): bool
    {
        return true;
    }

    /** Co řemeslník dopíše za běhu tahu, Bára vezme hned po nástrojích a odpoví jednou (#844). */
    public function takesInputsMidTurn(): bool
    {
        return true;
    }

    public function seesPendingQuestions(): bool
    {
        return false;
    }

    /** Zprávy místnosti tah v tomto režimu nespouštějí; spouští ho zpráva řemeslníka v rozhovoru. */
    public function sources(): array
    {
        return [];
    }

    /** Nový tah odpoví na nezodpovězené zprávy řemeslníka v rozhovoru. */
    public function startsFrom(): string
    {
        return TurnJournal::MESSAGE;
    }

    public function queue(): string
    {
        return 'assistant';
    }

    /** Návrh z rozhovoru s řemeslníkem je na jeho pokyn; původ vlastního textu zákazníkovi určí modul psaní. */
    public function proposalOrigin(): InitiatedBy
    {
        return InitiatedBy::Tradesman;
    }

    /** Karta má místo v rozhovoru, kde vznikla, a rozhodnutí je jeho zpráva Báře (#761). */
    public function cardOutcomeGoesToDecider(): bool
    {
        return false;
    }

    /**
     * Tah, který sečetl peníze, text proudem nepouští: odpověď přijde až po kontrole částek ({@see finish()}).
     * Text volání, které součet teprve volá, nepustí taky: mohl by nést odhad částky.
     */
    public function stream(AssistantTurn $turn): Closure
    {
        $relay = new TurnRelay($this->stream, $turn->companyId, ConversationOwner::of($turn), $turn->id,
            withheld: $this->totals->summed($turn), withholding: $this->totals->tools());

        return $relay(...);
    }

    /**
     * Blok z nástroje jde řemeslníkovi do rozhovoru; vlastní text zákazníkovi z `write_customer` do místnosti z výsledku
     * s původem a textem odmítnutí z výsledku (`CustomerWriting`). Odmítnutí odchozími zprávami je chyba volání.
     */
    public function handOver(AssistantTurn $turn, string $callKey, ToolOutcome $outcome): ToolOutcome
    {
        if ($outcome->handover->block !== null) {
            $this->delivery->append($turn, $callKey, BlockKind::NAME, $outcome->handover->block->body());
        }

        $destination = $outcome->handover->destination;

        return $destination === null
            ? $outcome
            : $this->initiated->handOver($this->actor($turn), $turn, $destination->room, $callKey, $outcome, $destination->origin, $destination->notSent);
    }

    /** Odpověď parťáka do rozhovoru řemeslníka ({@see TradesmanFinish::finish()}). */
    public function finish(TurnEnd $end): TurnFinish
    {
        return $this->finishing->finish($end);
    }

    /** Tah, který skončil zálohou (třeba na pojistce kol), nechá přemýšlení u posledního bloku stejně jako {@see finish()}. */
    public function afterFallback(AssistantTurn $turn): void
    {
        $this->finishing->keepThinkingOnLastBlock($turn);
    }

    /** Při záloze zákazník z režimu řemeslníka nedostane nic, ani šablonu předání. */
    public function notifiesCustomer(AssistantTurn $turn, TurnInputs $inputs): bool
    {
        return false;
    }

    public function answered(AssistantTurn $turn): bool
    {
        return false;
    }

    public function fallBack(AssistantTurn $turn, TurnInputs $inputs, TurnFallback $fallback): void {}
}
