<?php

namespace App\Domain\Assistant\Modes\Tradesman;

use App\Domain\Actions\Actor;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\TurnFallback;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\NoModeContext;
use App\Domain\Assistant\Modes\NoToolCallAdvice;
use App\Domain\Assistant\Modes\Tradesman\Thinking\TurnThinking;
use App\Domain\Assistant\Modes\Tradesman\Totals\TotalsCheck;
use App\Domain\Assistant\Modes\TurnScope;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\OutgoingChannels;
use App\Domain\Assistant\Outgoing\OutgoingText;
use App\Domain\Assistant\Outgoing\TradesmanAnswer\TradesmanAnswerChannel;
use App\Domain\Assistant\Outgoing\TurnEndVerdict;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\ToolMemory\RemembersToolResults;
use App\Domain\Assistant\ToolMemory\ToolMemoryPolicy;
use App\Domain\Assistant\ToolMemory\ToolMemoryReach;
use App\Domain\Assistant\Tools\AnswerCard\CardAnswerWords;
use App\Domain\Assistant\Tools\DraftCustomerMessage\DraftCustomerMessageTool;
use App\Domain\Assistant\Tools\GetTotal\GetTotalTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnFinish;
use App\Domain\Assistant\UnfinishedReply;
use App\Domain\Conversation\Kinds\Block\BlockKind;
use App\Domain\Conversation\Kinds\EntryThinking;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use App\Domain\Conversation\Stream\ConversationStream;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\InitiatedBy;
use Carbon\CarbonImmutable;
use Closure;

/**
 * Režim řemeslník (návrh §1.5, #219): rozhovor řemeslníka s parťákem v aplikaci. Nastavení
 * `effort: low`, `thinking: adaptive`, výchozí model v `config/ai.php` (`ai.modes`, Sonnet 5.5), strop 8 volání nástrojů (§1.3), víc nástrojů v jedné
 * odpovědi smí (jedno volání na odpověď platí jen v režimech zákazníka).
 *
 * Řemeslníkovi jde odpověď jako stream `text_delta` do aplikace, přemýšlení před voláním nástroje
 * jako `thinking_delta` ({@see TurnRelay}) a pak obojí jako záznam rozhovoru; bloky z nástrojů
 * jako záznamy rozhovoru ({@see ConversationDelivery}). Tah, který sečetl peníze (`get_total`, #923),
 * text proudem nepouští a přemýšlení nikam nepřikládá: odpověď předá až po kontrole částek ({@see TotalsCheck}).
 * Parťák jedná za ověřeného vlastníka rozhovoru ({@see ConversationOwner}).
 *
 * Invariant §1.3: z tohoto režimu nejde zákazníkovi žádná zpráva, jen návrh. Režim nemá odchozí
 * zprávy, při záloze zákazníkovi nic nepředá a zálohou je jen otázka řemeslníkovi. Zprávu, kterou
 * řemeslník chce poslat (Diktuju), Bára připraví na kartu ({@see DraftCustomerMessageTool}, #631) s tvrzením
 * `tradesman_said`; kontrolní volání ji porovná s jeho slovy (#181) a odejde až po jeho schválení.
 *
 * Dohodu, kterou řemeslník řekne větou, Bára navrhne nástrojem `propose_rule` (#261); paměť má
 * režim celou (`remember`, `forget_memory`, hledání přes druh `memories`, vybavování podle posluchače).
 * TODO(#70): nástroje zápisníku (nákup, úkoly, připomínky).
 *
 * Výsledky nástrojů si Bára pamatuje do dalších tahů rozhovoru ({@see RemembersToolResults}, #1660): rozhodnutí
 * zakladatele 27. 11. 2026 „Střední (Doporučeno)“, výsledky z posledních 6 zpráv, nejvýš 3 dny staré.
 */
final readonly class TradesmanMode implements RemembersToolResults
{
    use NoModeContext;
    use NoToolCallAdvice;

    public function __construct(
        private ConversationDelivery $delivery,
        private ConversationStream $stream,
        private TurnThinking $thinking,
        private TotalsCheck $totals,
        private TurnJournal $journal,
        private CardAnswerWords $cardAnswers,
    ) {}

    public function name(): string
    {
        return AssistantMode::Tradesman->value;
    }

    public function mode(): AssistantMode
    {
        return AssistantMode::Tradesman;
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

    /** Návrh z rozhovoru s řemeslníkem je na jeho pokyn. */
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
            withheld: $this->totals->summed($turn), withholding: [GetTotalTool::NAME]);

        return $relay(...);
    }

    public function handOver(AssistantTurn $turn, string $callKey, ToolOutcome $outcome): ToolOutcome
    {
        if ($outcome->block !== null) {
            $this->delivery->append($turn, $callKey, BlockKind::NAME, $outcome->block->body());
        }

        return $outcome;
    }

    /**
     * Celá odpověď parťáka s přemýšlením jako záznam rozhovoru; bez textu (stačily bloky) jde přemýšlení k poslednímu bloku.
     * Odpověď, která neskončila řádně, nebo ticho bez bloku jde Báře zpět, po stropu záloha ({@see UnfinishedReply}, #1712).
     *
     * Odpověď jde švem odchozího textu jako kanál {@see TradesmanAnswerChannel} (#1717): částka musí mít oporu
     * ve výsledku nástroje z tohoto tahu nebo ve slovech řemeslníka. Při nálezu vrátí odpověď Báře s výtkou; když ani
     * další pokus neprojde, dostane řemeslník větu bez částky. Tah, který sečetl peníze ({@see TotalsCheck}, #923),
     * ji předá bez přemýšlení: to by mohlo nést odhad částky a kontrolou nejde (rozhodnutí manažera k #923, varianta a).
     */
    public function finish(TurnEnd $end): TurnFinish
    {
        $turn = $end->turn;
        $text = trim($end->reply->text());
        $unfinished = UnfinishedReply::of($end->reply) ?? ($this->silent($end, $text) ? UnfinishedReply::silent() : null);

        if ($unfinished !== null) {
            return $unfinished;
        }
        if ($text === '') {
            $this->keepThinkingOnLastBlock($turn);

            return TurnFinish::done();
        }
        $thinking = $this->totals->summed($turn) ? null : $this->thinking->of($turn);
        $channel = app(OutgoingChannels::class)->get(TradesmanAnswerChannel::NAME);
        $draft = new Draft($text, $text, basis: [TradesmanAnswerChannel::INPUTS => $end->inputs]);
        $text = TurnEndVerdict::of(app(OutgoingText::class)->judge($channel, $end, fn () => $draft));

        if ($text instanceof TurnFinish) {
            return $text;
        }
        $this->delivery->append($turn, TurnKey::final($turn->id), TextAssistantKind::NAME, $thinking === null ? ['text' => $text] : ['text' => $text, EntryThinking::FIELD => $thinking->body()]);

        return TurnFinish::done();
    }

    /**
     * Odpověď bez textu i bez volání, po které řemeslník z tahu nemá nic, ani blok z nástroje, ani kartu (#1712): ticho, ne konec.
     * Když blok nebo kartu dostal, stačí mu jako dnes; ne po odpovědi na kartu větou, o které mu nic dalšího neřekne ({@see CardAnswerWords}).
     */
    private function silent(TurnEnd $end, string $text): bool
    {
        return $text === '' && $end->reply->toolCalls() === [] && ($this->cardAnswers->needsWords($end->turn)
            || (! $this->delivery->delivered($end->turn, BlockKind::NAME) && $this->journal->steps($end->turn)->proposalActedOn() === null));
    }

    /** Tah, který skončil zálohou (třeba na pojistce kol), nechá přemýšlení u posledního bloku stejně jako {@see finish()}. */
    public function afterFallback(AssistantTurn $turn): void
    {
        $this->keepThinkingOnLastBlock($turn);
    }

    /** Invariant §1.3: zákazník z režimu řemeslníka nedostane nic, ani šablonu předání. */
    public function notifiesCustomer(AssistantTurn $turn, TurnInputs $inputs): bool
    {
        return false;
    }

    public function answered(AssistantTurn $turn): bool
    {
        return false;
    }

    public function fallBack(AssistantTurn $turn, TurnInputs $inputs, TurnFallback $fallback): void {}

    /**
     * Přemýšlení k poslednímu bloku tahu. Závěrečný text má své, tah bez bloku ho nemá kam uložit. Tah, který
     * sečetl peníze, ho nepřikládá nikam, stejně jako k odpovědi ({@see finish()}): mohla by v něm být částka.
     */
    private function keepThinkingOnLastBlock(AssistantTurn $turn): void
    {
        $thinking = $this->totals->summed($turn) ? null : $this->thinking->of($turn);

        if ($thinking !== null) {
            $this->delivery->attachThinking($turn, BlockKind::NAME, $thinking);
        }
    }
}
