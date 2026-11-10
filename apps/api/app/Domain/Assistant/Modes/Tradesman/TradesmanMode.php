<?php

namespace App\Domain\Assistant\Modes\Tradesman;

use App\Domain\Actions\Actor;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Tradesman\Thinking\TurnThinking;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnScope;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Tools\DraftCustomerMessage\DraftCustomerMessageTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnFinish;
use App\Domain\Conversation\Kinds\Block\BlockKind;
use App\Domain\Conversation\Kinds\EntryThinking;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use App\Domain\Conversation\Stream\ConversationStream;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\InitiatedBy;
use Closure;

/**
 * Režim řemeslník (návrh §1.5, #219): rozhovor řemeslníka s parťákem v aplikaci. Haiku-třída
 * nastavení (`effort: low`, `thinking: off`), strop 8 volání nástrojů (§1.3), víc nástrojů v jedné
 * odpovědi smí (jedno volání na odpověď platí jen v režimech zákazníka).
 *
 * Řemeslníkovi jde odpověď jako stream `text_delta` do aplikace, přemýšlení před voláním nástroje
 * jako `thinking_delta` ({@see TurnRelay}) a pak obojí jako záznam rozhovoru; bloky z nástrojů
 * jako záznamy rozhovoru ({@see ConversationDelivery}).
 * Parťák jedná za ověřeného vlastníka rozhovoru ({@see ConversationOwner}).
 *
 * Invariant §1.3: z tohoto režimu nejde zákazníkovi žádná zpráva, jen návrh. Režim nemá odchozí
 * zprávy, při záloze zákazníkovi nic nepředá a zálohou je jen otázka řemeslníkovi. Zprávu, kterou
 * řemeslník chce poslat, Bára připraví na kartu ({@see DraftCustomerMessageTool}, #631) a odejde až
 * po jeho schválení.
 *
 * TODO(#181): tvrzení `tradesman_said` a kontrola zprávy proti diktátu.
 * TODO(#261): nástroj `propose_rule` (návrh dohody); paměť má režim celou (`remember`,
 * `forget_memory`, hledání přes druh `memories`, vybavování podle posluchače).
 * TODO(#70): nástroje zápisníku (nákup, úkoly, připomínky).
 */
final readonly class TradesmanMode implements TurnMode
{
    public function __construct(
        private ConversationDelivery $delivery,
        private ConversationStream $stream,
        private TurnThinking $thinking,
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

    public function toolCallLimit(): int
    {
        return 8;
    }

    public function answerTool(): ?string
    {
        return null;
    }

    public function instructions(): string
    {
        return (string) file_get_contents(__DIR__.'/instructions.md');
    }

    public function thinking(): Thinking
    {
        return Thinking::Off;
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

    public function stream(AssistantTurn $turn): Closure
    {
        return (new TurnRelay($this->stream, $turn->companyId, ConversationOwner::of($turn), $turn->id))(...);
    }

    public function handOver(AssistantTurn $turn, string $callKey, ToolOutcome $outcome): ToolOutcome
    {
        if ($outcome->block !== null) {
            $this->delivery->append($turn, $callKey, BlockKind::NAME, $outcome->block->body());
        }

        return $outcome;
    }

    /** Celá odpověď parťáka s přemýšlením jako záznam rozhovoru; bez textu (stačily bloky) jde přemýšlení k poslednímu bloku. */
    public function finish(TurnEnd $end): TurnFinish
    {
        $text = trim($end->reply->text());

        if ($text === '') {
            $this->keepThinkingOnLastBlock($end->turn);

            return TurnFinish::done();
        }
        $thinking = $this->thinking->of($end->turn)?->body();
        $this->delivery->append($end->turn, TurnKey::final($end->turn->id), TextAssistantKind::NAME, $thinking === null ? ['text' => $text] : ['text' => $text, EntryThinking::FIELD => $thinking]);

        return TurnFinish::done();
    }

    /** Tah, který skončil zálohou (třeba strop nástrojů), nechá přemýšlení u posledního bloku stejně jako {@see finish()}. */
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

    public function fallBack(AssistantTurn $turn, TurnInputs $inputs): void {}

    /** Přemýšlení k poslednímu bloku tahu. Závěrečný text má své, tah bez bloku ho nemá kam uložit. */
    private function keepThinkingOnLastBlock(AssistantTurn $turn): void
    {
        $thinking = $this->thinking->of($turn);

        if ($thinking !== null) {
            $this->delivery->attachThinking($turn, BlockKind::NAME, $thinking);
        }
    }
}
