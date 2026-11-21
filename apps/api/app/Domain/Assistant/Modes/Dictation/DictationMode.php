<?php

namespace App\Domain\Assistant\Modes\Dictation;

use App\Domain\Actions\Actor;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Budget\GenerousTurnBudget;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\TurnFallback;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\NoModeContext;
use App\Domain\Assistant\Modes\NoToolCallAdvice;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnScope;
use App\Domain\Assistant\StructuredTurns;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnFinish;
use App\Domain\Dictation\Dictation;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Rooms\InitiatedBy;
use Closure;

/**
 * Režim diktát (návrh §1.5, ADR 0042): živá krystalizace. Vstup je okno finálních segmentů
 * a předchozí blok, výstup seznam změn slotů ve strict schématu druhu věty, žádné nástroje.
 * Haiku-třída nastavení (`effort: low`, `thinking: off`); finální průchod zvýší úsilí na `medium`
 * sám (`App\Domain\Dictation`).
 *
 * Tah běží synchronně v požadavku okna ({@see StructuredTurns}), ne ve frontě: zprávy místnosti
 * ho nespouští ({@see sources()} je prázdné) a smyčka tahu s nástroji ho nevede. Odpověď modelu
 * převede a uloží průchod diktátu, režim zákazníkovi nic nepředává.
 */
final readonly class DictationMode implements TurnMode
{
    use GenerousTurnBudget;
    use NoModeContext;
    use NoToolCallAdvice;

    public function name(): string
    {
        return AssistantMode::Dictation->value;
    }

    public function mode(): AssistantMode
    {
        return AssistantMode::Dictation;
    }

    /** Diktát je řemeslníka: parťák zapisuje za člověka, který diktuje. */
    public function actor(AssistantTurn $turn): Actor
    {
        return Actor::assistantFor($turn->companyId, Dictation::ownerOf($turn->companyId, $turn->subjectId));
    }

    /** Zákazník tahu není; nástroje režim nemá. */
    public function scope(AssistantTurn $turn): TurnScope
    {
        return TurnScope::byTool();
    }

    /** Diktát jen zapisuje, co řemeslník říká: z paměti si Bára nevybavuje nic. */
    public function memoryAudience(AssistantTurn $turn): MemoryAudience
    {
        return MemoryAudience::none();
    }

    public function toolCallLimit(): int
    {
        return 0;
    }

    /** Diktát nástroje nevolá; po stropu záloha. */
    public function atToolLimit(AssistantTurn $turn): TurnFinish
    {
        return TurnFinish::fallBack(FallbackReason::ToolLimit);
    }

    public function answerTool(): ?string
    {
        return null;
    }

    /** Instrukce režimu (`instructions.md`, vrstva 3). */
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
        return false;
    }

    /** Vstupy z běhu tahu nebere (`TurnMode::takesInputsMidTurn()`). */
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
        return [];
    }

    /** Diktát běží synchronně přes `StructuredTurns`; job tahu by vzal zprávy jako běžný tah. */
    public function startsFrom(): string
    {
        return TurnJournal::MESSAGE;
    }

    public function queue(): string
    {
        return 'assistant';
    }

    /** Návrh z diktátu je pokyn řemeslníka. */
    public function proposalOrigin(): InitiatedBy
    {
        return InitiatedBy::Tradesman;
    }

    /** Diktát je věc řemeslníka, ne místnosti. */
    public function cardOutcomeGoesToDecider(): bool
    {
        return false;
    }

    /**
     * Okno diktátu odpovídá strukturovaně podle schématu, ne textem: stream nemá co nést. Změny
     * slotů dostane telefon ve stavu diktátu po okně.
     */
    public function stream(AssistantTurn $turn): ?Closure
    {
        return null;
    }

    /** Nástroje režim nemá, takže ani bloky z nich. */
    public function handOver(AssistantTurn $turn, string $callKey, ToolOutcome $outcome): ToolOutcome
    {
        return $outcome;
    }

    /** Odpověď okna uložil průchod diktátu, režim dál nic nepředává. */
    public function finish(TurnEnd $end): TurnFinish
    {
        return TurnFinish::done();
    }

    public function notifiesCustomer(AssistantTurn $turn, TurnInputs $inputs): bool
    {
        return false;
    }

    public function answered(AssistantTurn $turn): bool
    {
        return false;
    }

    public function fallBack(AssistantTurn $turn, TurnInputs $inputs, TurnFallback $fallback): void {}

    public function afterFallback(AssistantTurn $turn): void {}
}
