<?php

namespace Tests\Support\Assistant;

use App\Domain\Actions\Actor;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Budget\TurnBudget;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\TurnFallback;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\NoModeContext;
use App\Domain\Assistant\Modes\NoToolCallAdvice;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnScope;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnFinish;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Rooms\InitiatedBy;
use Closure;

/**
 * Režim registrovaný jen v testu: jádro tahu ho obslouží bez jediné změny. Vstupy bere z kanálu
 * `phone` (v aplikaci ho žádný režim nemá), konce i zálohy tahu si jen zapamatuje. Strop volání, rozpočet tahu,
 * paralelní volání, nástroj na odpověď, výtky a konce, se kterými konec vrátí, jde v testu přenastavit.
 */
final class TradesmanTestMode implements TurnMode
{
    use NoModeContext;
    use NoToolCallAdvice;

    /** @var list<TurnEnd> */
    public static array $ended = [];

    /** @var list<string> id tahů, které skončily zálohou */
    public static array $fellBack = [];

    /** @var list<string> výtky, se kterými režim vrátí další konce tahu ({@see TurnFinish::retry()}), v pořadí */
    public static array $rebukes = [];

    /** @var list<TurnFinish> konce, které režim vrátí před výtkami, v pořadí (vynucená odpověď, #1068) */
    public static array $finishes = [];

    /** Nástroj na odpověď režimu ({@see TurnMode::answerTool()}); `null` = režim ho nemá. */
    public static ?string $answerTool = null;

    /** @var (Closure(TurnEnd): void)|null co se stane uvnitř konce tahu, než ho režim vrátí nebo přijme */
    public static ?Closure $finishing = null;

    public static int $limit = 8;

    /** Rozpočet tahu v mikro-USD ({@see TurnMode::turnBudget()}); `null` = štědrá výchozí hodnota jako v aplikaci. */
    public static ?int $budget = null;

    public static bool $parallel = true;

    /** Uživatel, za kterého parťák v testovacím rozhovoru jedná; `null` = parťák sám za sebe. */
    public static ?string $actsFor = null;

    public static function reset(): void
    {
        self::$actsFor = null;
        self::$ended = [];
        self::$fellBack = [];
        self::$rebukes = [];
        self::$finishes = [];
        self::$answerTool = null;
        self::$finishing = null;
        self::$limit = 8;
        self::$budget = null;
        self::$parallel = true;
    }

    public function name(): string
    {
        return AssistantMode::Tradesman->value;
    }

    public function mode(): AssistantMode
    {
        return AssistantMode::Tradesman;
    }

    public function actor(AssistantTurn $turn): Actor
    {
        return self::$actsFor === null ? Actor::assistant($turn->companyId) : Actor::assistantFor($turn->companyId, self::$actsFor);
    }

    /** Rozhovor s řemeslníkem: rozsah určí nástroj. */
    public function scope(AssistantTurn $turn): TurnScope
    {
        return TurnScope::byTool();
    }

    public function memoryAudience(AssistantTurn $turn): MemoryAudience
    {
        return self::$actsFor === null ? MemoryAudience::firm() : MemoryAudience::member(self::$actsFor);
    }

    public function toolCallLimit(): int
    {
        return self::$limit;
    }

    public function atToolLimit(AssistantTurn $turn): TurnFinish
    {
        return TurnFinish::fallBack(FallbackReason::ToolLimit);
    }

    public function turnBudget(): TurnBudget
    {
        return self::$budget === null ? TurnBudget::generous() : new TurnBudget(self::$budget);
    }

    public function answerTool(): ?string
    {
        return self::$answerTool;
    }

    public function startsFrom(): string
    {
        return TurnJournal::MESSAGE;
    }

    public function queue(): string
    {
        return 'assistant';
    }

    public function proposalOrigin(): InitiatedBy
    {
        return InitiatedBy::Tradesman;
    }

    public function cardOutcomeGoesToDecider(): bool
    {
        return false;
    }

    public function instructions(): string
    {
        return 'Testovací režim řemeslníka.';
    }

    public function thinking(): Thinking
    {
        return Thinking::Adaptive;
    }

    public function effort(): ?Effort
    {
        return null;
    }

    public function parallelToolCalls(): bool
    {
        return self::$parallel;
    }

    /** Běží nad místností, kde platí „jedna zpráva za tah“; vstupy za běhu bere jen skutečný režim řemeslníka (`MidTurnInputTest`). */
    public function takesInputsMidTurn(): bool
    {
        return false;
    }

    public function seesPendingQuestions(): bool
    {
        return false;
    }

    public function sources(): array
    {
        return ['phone'];
    }

    public function stream(AssistantTurn $turn): ?Closure
    {
        return null;
    }

    public function handOver(AssistantTurn $turn, string $callKey, ToolOutcome $outcome): ToolOutcome
    {
        return $outcome;
    }

    public function finish(TurnEnd $end): TurnFinish
    {
        self::$ended[] = $end;
        if (self::$finishing !== null) {
            (self::$finishing)($end);
        }
        $next = array_shift(self::$finishes);
        if ($next !== null) {
            return $next;
        }
        $rebuke = array_shift(self::$rebukes);

        return $rebuke === null ? TurnFinish::done() : TurnFinish::retry($rebuke);
    }

    public function notifiesCustomer(AssistantTurn $turn, TurnInputs $inputs): bool
    {
        self::$fellBack[] = $turn->id;

        return false;
    }

    public function answered(AssistantTurn $turn): bool
    {
        return false;
    }

    public function fallBack(AssistantTurn $turn, TurnInputs $inputs, TurnFallback $fallback): void {}

    public function afterFallback(AssistantTurn $turn): void {}
}
