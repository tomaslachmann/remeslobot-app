<?php

namespace App\Domain\Assistant\Modes\DrawerSearch;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Stream\Event;
use App\Domain\Ai\Stream\TextDelta;
use App\Domain\Ai\Stream\ToolCallStart;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\TurnFallback;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\NoModeContext;
use App\Domain\Assistant\Modes\NoToolCallAdvice;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnScope;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Tools\AnswerSearch\AnswerSearchTool;
use App\Domain\Assistant\Tools\GetTotal\GetTotalTool;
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
use Closure;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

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
 * Bára hledá za toho, kdo se ptá: subjekt tahu je on, otázka je vstup tahu a zapisuje se v jeho `UserContext`.
 *
 * Když tah sečetl peníze nebo mu věta neprošla, jde k hledání jen věta přes `answer_search`: stav ani
 * závěrečný text kontrolou neprojdou, takže by nesly číslo bez opory ({@see unchecked()}, #930).
 *
 * Řemeslník čeká v Šuplíku, proto předání do rozhovoru nevzniká nikdy ({@see answered()}): po záloze tam
 * dostane větu, ať to zkusí jinak ({@see afterFallback()}). Tah po pojistce jádra bez zápisu dorovná {@see DrawerSearch::caughtUp()}.
 */
final readonly class DrawerSearchMode implements TurnMode
{
    use NoModeContext;
    use NoToolCallAdvice;

    public function __construct(private TurnJournal $journal) {}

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

    /** Zákazník tahu není: rozsah určí nástroj. */
    public function scope(AssistantTurn $turn): TurnScope
    {
        return TurnScope::byTool();
    }

    /** Ptá se člen firmy a odpověď čte jen on: paměť firmy a co Bára ví o něm samotném. */
    public function memoryAudience(AssistantTurn $turn): MemoryAudience
    {
        return MemoryAudience::member(ConversationOwner::of($turn));
    }

    /** Na pojistce kol záloha: hledání skončí bez vynucené odpovědi. */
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

    /** Hledání má jedinou otázku; další otázka je další hledání. */
    public function takesInputsMidTurn(): bool
    {
        return false;
    }

    public function seesPendingQuestions(): bool
    {
        return false;
    }

    /** Zprávy místnosti hledání nespouštějí. */
    public function sources(): array
    {
        return [];
    }

    /** Nový tah odpoví na nezodpovězené hledání v šuplíku. */
    public function startsFrom(): string
    {
        return TurnJournal::MESSAGE;
    }

    public function queue(): string
    {
        return 'assistant';
    }

    /** Hledání návrhy nezakládá; kdyby někdy vznikl, není to pokyn řemeslníka, jen jeho otázka. */
    public function proposalOrigin(): InitiatedBy
    {
        return InitiatedBy::Assistant;
    }

    public function cardOutcomeGoesToDecider(): bool
    {
        return false;
    }

    /**
     * Z průběhu jde řemeslníkovi jen stav: co Bára napsala, než sáhla po nástroji na hledání.
     * Co napíše před odpovědí ({@see answerTool()}), stav není: nehledá už, skládá větu, a co si
     * k tomu poznamená, je její pracovní poznámka, ne zpráva pro řemeslníka (#937). Odpověď se
     * nestreamuje, přijde celá. Prázdný text jako stav nezapíše. V obou případech zůstane stav
     * předchozí. Po `get_total` a po neprošlé větě ({@see unchecked()}) se stav už nezapisuje. Zápis
     * stavu nesmí tah shodit, je to jen průběh. Komu členství mezitím skončilo, za toho se Bára ani neptá modelu.
     */
    public function stream(AssistantTurn $turn): Closure
    {
        ConversationOwner::of($turn);
        $written = '';
        $silent = $this->unchecked($turn);

        return function (Event $event) use (&$written, $silent, $turn): void {
            if ($event instanceof TextDelta) {
                $written .= $event->text;

                return;
            }
            if (! $event instanceof ToolCallStart) {
                return;
            }
            $status = trim($written);
            $written = '';

            if ($silent || $event->name === $this->answerTool() || $status === '') {
                return;
            }

            try {
                $this->advance($turn, AdvanceDrawerSearch::status($turn->lastInput(), $turn->id, $status));
            } catch (Throwable $e) {
                Log::warning('Stav hledání v šuplíku se nezapsal.', ['turn_id' => $turn->id, 'exception' => $e]);
            }
        };
    }

    /**
     * Větu se záznamy z `answer_search` uloží k hledání; čtecí nástroje řemeslníkovi nic
     * nepodávají, jejich výsledek je jen pro Báru.
     */
    public function handOver(AssistantTurn $turn, string $callKey, ToolOutcome $outcome): ToolOutcome
    {
        $answer = $outcome->block;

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
     * nebo tah text nesmí uložit ({@see unchecked()}), dostane řemeslník větu, ať to zkusí jinak. Useknutá věta odpovědí
     * není: jde Báře zpět, po stropu záloha a tatáž věta ({@see UnfinishedReply}, #1712).
     */
    public function finish(TurnEnd $end): TurnFinish
    {
        $turn = $end->turn;
        if (($unfinished = UnfinishedReply::of($end->reply)) !== null) {
            return $unfinished;
        }
        $sentence = $end->reply->toolCalls() === [] && ! $this->unchecked($turn) ? trim($end->reply->text()) : '';
        $this->advance($turn, $sentence === '' ? AdvanceDrawerSearch::failed($turn->lastInput(), $turn->id) : AdvanceDrawerSearch::answered($turn->lastInput(), $turn->id, $sentence));

        return TurnFinish::done();
    }

    public function notifiesCustomer(AssistantTurn $turn, TurnInputs $inputs): bool
    {
        return false;
    }

    /**
     * Vždy: co tah má předat, dostane řemeslník u hledání, odpověď i větu zálohy. Na předání do
     * rozhovoru tak nic nezbývá a řemeslník, který čeká v Šuplíku, by ho tam ani neviděl.
     */
    public function answered(AssistantTurn $turn): bool
    {
        return true;
    }

    public function fallBack(AssistantTurn $turn, TurnInputs $inputs, TurnFallback $fallback): void {}

    /**
     * Tah skončil zálohou: řemeslník v Šuplíku dostane větu, ať to zkusí jinak. Hledání, které už
     * není, a hledání toho, komu členství skončilo, nechá být.
     */
    public function afterFallback(AssistantTurn $turn): void
    {
        $owner = ConversationOwner::active($turn->companyId, $turn->subjectId);
        $exists = $owner !== null && UserContext::run($owner, fn () => CompanyContext::run($turn->companyId, fn () => AggregateLookup::exists(DrawerSearch::class, $turn->lastInput())));

        if ($exists) {
            $this->advance($turn, AdvanceDrawerSearch::failed($turn->lastInput(), $turn->id));
        }
    }

    /**
     * Tah sečetl peníze, nebo mu `answer_search` neprošel: text mimo `answer_search` by obešel kontrolu
     * věty i místa `{total:n}`. Číslice se ve větě nečtou (ADR 0041), rozhoduje jen, co se v tahu stalo.
     * Registr rozhodnutí brány se bere z kontejneru až tady: závisí na nástrojích.
     *
     * TODO(#850): až druhy dostanou míry, má predikát hlídat i přečtený záznam s částkou.
     */
    private function unchecked(AssistantTurn $turn): bool
    {
        $steps = $this->journal->steps($turn);

        return $steps->succeeded(GetTotalTool::NAME) || $steps->failedCalls(AnswerSearchTool::NAME, app(GateDecisions::class)) > 0;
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
