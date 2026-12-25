<?php

namespace App\Domain\Assistant\Modes\DrawerSearch;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\TurnFallback;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnRestore;
use App\Domain\Assistant\Modes\DrawerSearch\Status\DrawerSearchStatusStream;
use App\Domain\Assistant\Modes\NoModeContext;
use App\Domain\Assistant\Modes\NoToolCallAdvice;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnScope;
use App\Domain\Assistant\Subjects\DrawerSearch\DrawerSearchThread;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\ToolMemory\RemembersToolResults;
use App\Domain\Assistant\ToolMemory\ToolMemoryPolicy;
use App\Domain\Assistant\ToolMemory\ToolMemoryReach;
use App\Domain\Assistant\Tools\AnswerSearch\AnswerSearchTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnFinish;
use App\Domain\Assistant\UnfinishedReply;
use App\Domain\Drawer\Searches\Actions\AdvanceDrawerSearch;
use App\Domain\Drawer\Searches\DrawerSearch;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Rooms\InitiatedBy;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Carbon\CarbonImmutable;
use Closure;
use LogicException;

/**
 * Režim hledání v šuplíku (#896, #845, rodič #68): řemeslník se z lišty v Šuplíku zeptá a Bára mu
 * odpoví tam, jednou větou a záznamy pod ní; do rozhovoru odpověď nejde (zakladatel 4. 11. 2026:
 * „platí kolo 12“). Hledá stejnými čtecími nástroji jako v rozhovoru a odpovídá přes
 * {@see AnswerSearchTool}, nic jiného v režimu není: jako podagent jen ke čtení.
 * Strop 12 volání, přemýšlení a úsilí jako `tradesman` (rozhodnutí manažera k #845).
 *
 * Kam co jde: věta, kterou Bára napíše před nástrojem na hledání, je stav („kde zrovna hledám“);
 * odpověď je věta se záznamy z `answer_search` ({@see handOver()}), nebo závěrečný text bez
 * záznamů ({@see finish()}). Všechno se zapisuje k hledání ({@see AdvanceDrawerSearch}).
 *
 * Bára hledá za toho, kdo se ptá: subjekt tahu je on, otázka je vstup tahu a zapisuje se v jeho `UserContext`. Doplňující otázka
 * naváže na dřívější hledání téhož člověka ({@see DrawerSearchThread}, #1718).
 *
 * Když tah sečetl peníze nebo mu věta neprošla, jde k hledání jen věta přes `answer_search`: stav ani
 * závěrečný text kontrolou neprojdou, takže by nesly číslo bez opory ({@see DrawerSearchStatusStream::unchecked()}, #930).
 *
 * Řemeslník čeká v Šuplíku, proto předání do rozhovoru nevzniká nikdy ({@see answered()}): po záloze tam
 * dostane větu, ať to zkusí jinak ({@see afterFallback()}). Tah po pojistce jádra bez zápisu dorovná {@see DrawerSearch::caughtUp()}.
 */
final readonly class DrawerSearchMode implements RemembersToolResults, TurnMode
{
    use NoModeContext;
    use NoToolCallAdvice;

    /**
     * Výtka závěrečnému textu navazujícího hledání ({@see finish()}).
     *
     * TODO(#746): změna textu pro model bez evalu.
     */
    private const string ANSWER_BY_TOOL = 'Odpověď neodešla: na hledání odpovídáš jen přes answer_search. Zavolej ho teď s větou pro řemeslníka; částku jen přes {total:n} z get_total tohoto tahu. O tom, proč to opakuješ, ve větě nemluv.';

    public function __construct(private DrawerSearchStatusStream $status) {}

    public function name(): string
    {
        return AssistantMode::DrawerSearch->value;
    }

    public function mode(): AssistantMode
    {
        return AssistantMode::DrawerSearch;
    }

    /** Bára hledá za toho, kdo se ptá, ověřeného členstvím ve firmě tahu. */
    public function actor(AssistantTurn $turn): Actor
    {
        return Actor::assistantFor($turn->companyId, ConversationOwner::of($turn));
    }

    /** Zákazník tahu není. */
    public function scope(AssistantTurn $turn): TurnScope
    {
        return TurnScope::byTool();
    }

    /** Odpověď čte jen ten, kdo se ptá: paměť firmy a co Bára ví o něm. */
    public function memoryAudience(AssistantTurn $turn): MemoryAudience
    {
        return MemoryAudience::member(ConversationOwner::of($turn));
    }

    /** Doplňující otázka naváže na dřívější hledání téhož člověka (#1718); okno je jedno pro paměť i historii. */
    public function toolMemory(): ToolMemoryPolicy
    {
        return DrawerSearchThread::policy();
    }

    public function toolMemorySince(AssistantTurn $turn): ?CarbonImmutable
    {
        return null; // hledání patří pořád tomu, kdo se ptá
    }

    /** Jen vlastní hledání toho, kdo se ptá: sloučení lidí ani přiřazení místnosti ho nemění (#1719). */
    public function toolMemoryReach(AssistantTurn $turn): ToolMemoryReach
    {
        return ToolMemoryReach::exact($turn, $this->scope($turn)->person(null));
    }

    public function atRoundGuard(AssistantTurn $turn): TurnFinish
    {
        return TurnFinish::fallBack(FallbackReason::ToolLimit);
    }

    public function answerTool(): string
    {
        return AnswerSearchTool::NAME;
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

    public function takesInputsMidTurn(): bool
    {
        return false;
    }

    public function seesPendingQuestions(): bool
    {
        return false;
    }

    /** Zprávy místnosti nespouštějí. */
    public function sources(): array
    {
        return [];
    }

    /** Tah odpoví na nezodpovězené hledání. */
    public function startsFrom(): string
    {
        return TurnJournal::MESSAGE;
    }

    public function queue(): string
    {
        return 'assistant';
    }

    /** Hledání návrhy nezakládá; otázka není pokyn řemeslníka. */
    public function proposalOrigin(): InitiatedBy
    {
        return InitiatedBy::Assistant;
    }

    public function cardOutcomeGoesToDecider(): bool
    {
        return false;
    }

    /** Stav hledání z průběhu tahu ({@see DrawerSearchStatusStream}); odpověď se nestreamuje. */
    public function stream(AssistantTurn $turn): Closure
    {
        return $this->status->of($turn, fn (AdvanceDrawerSearch $action) => $this->advance($turn, $action));
    }

    /** Větu se záznamy z `answer_search` uloží k hledání; výsledek čtecích nástrojů je jen pro Báru. */
    public function handOver(AssistantTurn $turn, string $callKey, ToolOutcome $outcome): ToolOutcome
    {
        $answer = $outcome->handover->block;

        if ($answer?->type === AnswerSearchTool::ANSWER) {
            /** @var array{sentence: string, records: list<array<string, mixed>>} $slots tvar z `AnswerSearchTool::run()` */
            $slots = $answer->slots;
            $this->advance($turn, AdvanceDrawerSearch::answered($turn->lastInput(), $turn->id, $slots['sentence'], $slots['records']));
        }

        return $outcome;
    }

    /**
     * Závěrečný text je odpověď: věta bez záznamů. Když Bára nenapsala nic, dostane řemeslník větu,
     * ať to zkusí jinak. Tah, který ukončil nástroj, závěrečný text nemá: co Bára napsala před voláním,
     * je stav, ne odpověď. Po podané odpovědi už zápis nic nezmění; když jí pokusy na odpověď došly,
     * nebo tah text nesmí uložit ({@see DrawerSearchStatusStream::unchecked()}), dostane řemeslník větu, ať to zkusí jinak. Useknutá věta odpovědí
     * není: jde Báře zpět, po stropu záloha a tatáž věta ({@see UnfinishedReply}, #1712). Závěrečný text navazujícího
     * hledání ({@see DrawerSearchStatusStream::followsUp()}, #1734) by obešel kontrolu věty, a mohl by tak nést dřívější
     * číslo z historie: neuloží se a jde Báře zpět, ať odpoví přes `answer_search`, který kontrolou projde. Vynucená
     * odpověď podle schématu ({@see TurnFinish::answer()}) tu nejde: schéma `answer_search` se do rozpočtu schémat
     * odpovědi nevejde (délky a volitelné `totals`). Po stropu vrácených odpovědí záloha.
     */
    public function finish(TurnEnd $end): TurnFinish
    {
        $turn = $end->turn;
        $unfinished = UnfinishedReply::of($end->reply);

        if ($unfinished !== null) {
            return $unfinished;
        }
        $restored = app(TurnRestore::class)->turn($turn);
        $unchecked = $this->status->unchecked($restored);
        $text = $end->reply->toolCalls() === [] ? trim($end->reply->text()) : '';
        if ($text !== '' && ! $unchecked && $this->status->followsUp($restored)) {
            return TurnFinish::retry(self::ANSWER_BY_TOOL);
        }
        $sentence = $unchecked ? '' : $text;
        $this->advance($turn, $sentence === '' ? AdvanceDrawerSearch::failed($turn->lastInput(), $turn->id) : AdvanceDrawerSearch::answered($turn->lastInput(), $turn->id, $sentence));

        return TurnFinish::done();
    }

    public function notifiesCustomer(AssistantTurn $turn, TurnInputs $inputs): bool
    {
        return false;
    }

    /** Vždy: odpověď i větu zálohy dostane řemeslník u hledání, na předání do rozhovoru nic nezbývá. */
    public function answered(AssistantTurn $turn): bool
    {
        return true;
    }

    public function fallBack(AssistantTurn $turn, TurnInputs $inputs, TurnFallback $fallback): void {}

    /** Záloha: řemeslník dostane větu, ať to zkusí jinak; hledání, které už není, nebo toho, komu skončilo členství, nechá být. */
    public function afterFallback(AssistantTurn $turn): void
    {
        $owner = ConversationOwner::active($turn->companyId, $turn->subjectId);
        $exists = $owner !== null && UserContext::run($owner, fn () => CompanyContext::run($turn->companyId, fn () => AggregateLookup::exists(DrawerSearch::class, $turn->lastInput())));

        if ($exists) {
            $this->advance($turn, AdvanceDrawerSearch::failed($turn->lastInput(), $turn->id));
        }
    }

    /**
     * Zápis k hledání za toho, kdo se ptá, jen volnou akcí a v jeho `UserContext`. Akce se resolvují
     * až při zápisu: registr režimů je singleton.
     *
     * @throws LogicException zápis neprošel (chyba tahu, ne odpověď modelu)
     */
    private function advance(AssistantTurn $turn, AdvanceDrawerSearch $action): void
    {
        $owner = ConversationOwner::of($turn);
        $result = UserContext::run($owner, fn () => app(Actions::class)->run(Actor::assistantFor($turn->companyId, $owner)->under(VerdictCeiling::freeOnly()), $action));

        if (! $result->ok()) {
            throw new LogicException("Hledání {$action->searchId} zápis odmítlo: {$result->reason}");
        }
    }
}
