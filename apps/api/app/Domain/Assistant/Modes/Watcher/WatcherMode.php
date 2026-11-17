<?php

namespace App\Domain\Assistant\Modes\Watcher;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\TurnFallback;
use App\Domain\Assistant\Internal\TurnStepKind;
use App\Domain\Assistant\Internal\TurnStepRecord;
use App\Domain\Assistant\Modes\ThinkingMode;
use App\Domain\Assistant\Modes\TurnScope;
use App\Domain\Assistant\Modes\Watcher\Decisions\Actions\RecordDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\AssistantDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionReason;
use App\Domain\Assistant\Starts\Cue\CueStart;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Tools\StaySilent\StaySilentTool;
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
 * zprávy ho nespouští ({@see sources()} je prázdné).
 *
 * Tah skončí právě jedním rozhodnutím (#1094, ADR 0044): `stay_silent` nebo `revisit_at`, a když tah
 * jednal (návrh řemeslníkovi) bez nich, zapíše se `acted` ({@see finish()}). Bez rozhodnutí i na stropu
 * volání dostane jedno vynucené volání se schématem `stay_silent` ({@see answerTool()}); když ani to
 * nevyjde, tah skončí zálohou, nikomu nic nepředá a zapíše mlčení `no_decision` ({@see afterFallback()}).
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

    /** Na stropu volání vynucené rozhodnutí, ne záloha (tabulka testů #224: „5 volání nástrojů“). */
    public function atToolLimit(): TurnFinish
    {
        return TurnFinish::answer(FallbackReason::ToolLimit);
    }

    /**
     * Vynucené rozhodnutí je mlčení s důvodem (rozhodnutí orchestrátora 16. 11. 2026): jediné, co jde
     * vynutit bez dalšího zjišťování. `revisit_at` nad stropem brána odmítne jako jiný nástroj.
     */
    public function answerTool(): string
    {
        return StaySilentTool::NAME;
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

    /**
     * Právě jedno rozhodnutí: zapsané nástrojem rozhodnutí stačí. Tah, který jednal (založil návrh) a nerozhodl,
     * zapíše `acted` s tím návrhem a důvodem `other` (rozhodnutí orchestrátora 16. 11. 2026). Jinak chce
     * vynucené volání `stay_silent`; když nevyjde, záloha zapíše `no_decision`. Nikomu nic nepředá.
     */
    public function finish(TurnEnd $end): TurnFinish
    {
        $turn = $end->turn;
        if ($this->decided($turn)) {
            return TurnFinish::done();
        }
        $proposalId = $this->proposal($turn);
        if ($proposalId === null) {
            return TurnFinish::answer(FallbackReason::NoDecision);
        }
        $this->record($turn, DecisionKind::Acted, DecisionReason::Other, 'acted', $proposalId);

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
        $this->record($turn, DecisionKind::Silent, DecisionReason::NoDecision, 'no_decision');
    }

    /** Má tah rozhodnutí? */
    private function decided(AssistantTurn $turn): bool
    {
        return CompanyContext::run($turn->companyId, fn () => AssistantDecision::query()->where('turn_id', $turn->id)->exists());
    }

    /** První návrh, který v tahu založilo volání nástroje, nebo `null`: tah nejednal. */
    private function proposal(AssistantTurn $turn): ?string
    {
        $id = CompanyContext::run($turn->companyId, fn () => TurnStepRecord::query()
            ->where(['turn_id' => $turn->id, 'kind' => TurnStepKind::ToolResult, 'is_error' => false])
            ->whereNotNull('proposal_id')->orderBy('seq')->value('proposal_id'));

        return is_string($id) ? $id : null;
    }

    /**
     * Zapíše rozhodnutí tahu pod klíčem `turn:{turn_id}:{$key}`. Den firmy ze začátku tahu, ne z „teď“:
     * opakovaný konec přes půlnoc má týž vstup pod týmž klíčem.
     */
    private function record(AssistantTurn $turn, DecisionKind $kind, DecisionReason $reason, string $key, ?string $proposalId = null): void
    {
        $localDate = CompanyContext::run($turn->companyId, fn () => (string) TurnClock::timezone()->localDate($turn->startedAt));

        app(Actions::class)->run($this->actor($turn), new RecordDecision(
            $turn->id, $turn->subjectType, $turn->subjectId, $kind, $reason, $localDate, proposalId: $proposalId,
        ), "turn:{$turn->id}:{$key}");
    }
}
