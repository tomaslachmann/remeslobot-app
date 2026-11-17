<?php

namespace App\Domain\Assistant\Modes\Watcher;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Fallbacks\TurnFallback;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\ThinkingMode;
use App\Domain\Assistant\Modes\TurnScope;
use App\Domain\Assistant\Modes\Watcher\Decisions\Actions\RecordDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionReason;
use App\Domain\Assistant\Starts\Cue\CueStart;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnFinish;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Rooms\InitiatedBy;
use App\Support\Tenancy\CompanyContext;
use Closure;

/**
 * Režim Hlídač (CONTEXT: Hlídač, Myslící tah; ADR 0044): parťák se sám od sebe zamyslí nad tím, co
 * se stalo, a sám vyhodnotí, jestli se ozvat. Tah začíná z podnětů subjektu ({@see CueStart}, #1093),
 * zprávy ho nespouští ({@see sources()} je prázdné). Když tah skončí zálohou, nikomu nic nepředá
 * a zapíše mlčení `no_decision` ({@see afterFallback()}). Instrukce a právě jedno rozhodnutí
 * přinese TODO(#1094).
 */
final readonly class WatcherMode implements ThinkingMode
{
    public function name(): string
    {
        return AssistantMode::Watcher->value;
    }

    public function mode(): AssistantMode
    {
        return AssistantMode::Watcher;
    }

    /** Parťák sám za sebe; aktéra myšlení přinese TODO(#192). */
    public function actor(AssistantTurn $turn): Actor
    {
        return Actor::assistant($turn->companyId);
    }

    /** Subjekt nemusí být člověk; rozsah určí nástroj z cílového agregátu. */
    public function scope(AssistantTurn $turn): TurnScope
    {
        return TurnScope::byTool();
    }

    /**
     * Hlídač za žádného člena nejedná: jen paměť firmy.
     * TODO(#192): až bude vědět, do čího rozhovoru píše, je posluchačem ten člen (`member`).
     */
    public function memoryAudience(AssistantTurn $turn): MemoryAudience
    {
        return MemoryAudience::firm();
    }

    public function toolCallLimit(): int
    {
        return 4;
    }

    public function answerTool(): ?string
    {
        return null;
    }

    /** Zatím prázdné; instrukce myšlení přinese TODO(#1094). */
    public function instructions(): string
    {
        return '';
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

    /** Vstupem jsou čekající podněty subjektu, ne zprávy. */
    public function startsFrom(): string
    {
        return CueStart::TRIGGER;
    }

    /** Myšlení má vlastního workera, ať nezdrží odpověď zákazníkovi. */
    public function queue(): string
    {
        return 'watcher';
    }

    /** Co parťák z myšlení navrhne, zahájil sám. */
    public function proposalOrigin(): InitiatedBy
    {
        return InitiatedBy::Assistant;
    }

    /** TODO(#224): Hlídač zatím žádnou kartu nezakládá; až začne, rozhodne se, jestli patří k tomu, kdo ji vyřídil (#802). */
    public function cardOutcomeGoesToDecider(): bool
    {
        return false;
    }

    /** Myšlení nikdo živě nečte. */
    public function stream(AssistantTurn $turn): ?Closure
    {
        return null;
    }

    public function handOver(AssistantTurn $turn, string $callKey, ToolOutcome $outcome): ToolOutcome
    {
        return $outcome;
    }

    /** Nikomu nic. Právě jedno rozhodnutí na konci tahu přinese TODO(#1094). */
    public function finish(TurnEnd $end): TurnFinish
    {
        return TurnFinish::done();
    }

    /** Zákazník z myšlení nikdy nedostane šablonu předání (ADR 0044). */
    public function notifiesCustomer(AssistantTurn $turn, TurnInputs $inputs): bool
    {
        return false;
    }

    /**
     * Myšlení nikomu odpověď nedluží: po záloze řemeslník nemá co přebírat a předání nevznikne
     * (nad zakázkou ani firmou by ho ani nešlo založit).
     */
    public function answered(AssistantTurn $turn): bool
    {
        return true;
    }

    public function fallBack(AssistantTurn $turn, TurnInputs $inputs, TurnFallback $fallback): void {}

    /**
     * Tah skončil zálohou bez rozhodnutí: zapíše mlčení `no_decision`, ať Bára příště ví, že nad
     * podněty nerozhodla. Rozhodnutí, které tah už zapsal, zůstane (jedno na tah, {@see RecordDecision}).
     * Subjekt, který mezitím zmizel, rozhodnutí odmítne; pak není k čemu ho psát.
     */
    public function afterFallback(AssistantTurn $turn): void
    {
        // Den firmy ze začátku tahu, ne z „teď“: opakovaná záloha přes půlnoc má týž vstup pod týmž klíčem.
        $localDate = CompanyContext::run($turn->companyId, fn () => (string) TurnClock::timezone()->localDate($turn->startedAt));

        app(Actions::class)->run($this->actor($turn), new RecordDecision(
            $turn->id, $turn->subjectType, $turn->subjectId, DecisionKind::Silent, DecisionReason::NoDecision, $localDate,
        ), "turn:{$turn->id}:no_decision");
    }
}
