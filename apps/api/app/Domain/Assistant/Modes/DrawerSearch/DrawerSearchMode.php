<?php

namespace App\Domain\Assistant\Modes\DrawerSearch;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Stream\Event;
use App\Domain\Ai\Stream\TextDelta;
use App\Domain\Ai\Stream\ToolCallStart;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnScope;
use App\Domain\Assistant\Subjects\DrawerSearch\DrawerSearchTurnSubject;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Drawer\Searches\Actions\AdvanceDrawerSearch;
use App\Domain\Drawer\Searches\DrawerSearch;
use App\Domain\Drawer\Searches\DrawerSearchState;
use App\Domain\Rooms\InitiatedBy;
use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/**
 * Režim hledání v šuplíku (#896, rodič #68): řemeslník se z lišty v Šuplíku zeptá a Bára mu odpoví
 * tam, jednou větou; do rozhovoru odpověď nejde (zakladatel 4. 11. 2026: „platí kolo 12“). Hledá
 * stejnými čtecími nástroji jako v rozhovoru, nic jiného v režimu není: jako podagent jen ke čtení.
 * Strop 12 volání, přemýšlení a úsilí jako `tradesman` (rozhodnutí manažera k #845).
 *
 * Kam co jde: věta, kterou Bára napíše před nástrojem, je stav hledání („kde zrovna hledám“),
 * závěrečný text je odpověď. Obojí se zapisuje k hledání ({@see AdvanceDrawerSearch}).
 *
 * Řemeslník čeká v Šuplíku, proto předání do rozhovoru nevzniká nikdy ({@see answered()}): i když
 * tah skončí zálohou, dostane tam větu {@see self::FALLBACK} ({@see afterFallback()}). Tah, který
 * skončil poslední pojistkou jádra a k hledání nic nezapsal, dorovná {@see caughtUp()}.
 *
 * TODO(#845): odpověď nástrojem `answer_search` se záznamy pod větou; do té doby je odpověď jen věta.
 */
final readonly class DrawerSearchMode implements TurnMode
{
    /** Věta zálohy pro všechny důvody (rozhodnutí manažera k #896). */
    public const string FALLBACK = 'Teď jsem to nedohledala, zkus to říct jinak.';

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
        $userId = $this->search($turn)?->user_id;
        $member = $userId === null ? null : ConversationOwner::active($turn->companyId, $userId);

        return Actor::assistantFor($turn->companyId, $member ?? throw new LogicException("Hledání tahu {$turn->id} nepatří aktivnímu členovi firmy."));
    }

    /** Zákazník tahu není: rozsah určí nástroj. */
    public function scope(AssistantTurn $turn): TurnScope
    {
        return TurnScope::byTool();
    }

    public function toolCallLimit(): int
    {
        return 12;
    }

    /** TODO(#845): `answer_search`. */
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

    public function proposalOrigin(): InitiatedBy
    {
        return InitiatedBy::Tradesman;
    }

    public function cardOutcomeGoesToDecider(): bool
    {
        return false;
    }

    /**
     * Z průběhu jde řemeslníkovi jen stav: co Bára napsala, než sáhla po nástroji. Odpověď se
     * nestreamuje, přijde celá. Zápis stavu nesmí tah shodit, je to jen průběh.
     */
    public function stream(AssistantTurn $turn): Closure
    {
        $written = '';

        return function (Event $event) use (&$written, $turn): void {
            if ($event instanceof TextDelta) {
                $written .= $event->text;

                return;
            }
            $status = trim($written);

            if ($event instanceof ToolCallStart && $status !== '') {
                $written = '';

                try {
                    $this->advance($turn, AdvanceDrawerSearch::status($turn->subjectId, $turn->id, $status));
                } catch (Throwable $e) {
                    Log::warning('Stav hledání v šuplíku se nezapsal.', ['turn_id' => $turn->id, 'exception' => $e]);
                }
            }
        };
    }

    /** Čtecí nástroje řemeslníkovi nic nepodávají, výsledek je jen pro Báru. */
    public function handOver(AssistantTurn $turn, string $callKey, ToolOutcome $outcome): ToolOutcome
    {
        return $outcome;
    }

    /** Závěrečný text je odpověď: věta bez záznamů. Když Bára nenapsala nic, řemeslník dostane větu zálohy. */
    public function finish(TurnEnd $end): ?FallbackReason
    {
        $sentence = trim($end->reply->text());
        $this->advance($end->turn, $sentence === ''
            ? AdvanceDrawerSearch::settled($end->turn->subjectId, $end->turn->id, DrawerSearchState::Failed, self::FALLBACK)
            : AdvanceDrawerSearch::settled($end->turn->subjectId, $end->turn->id, DrawerSearchState::Done, $sentence));

        return null;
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

    public function fallBack(AssistantTurn $turn, TurnInputs $inputs): void {}

    /** Tah skončil zálohou: řemeslník v Šuplíku dostane větu, ať to zkusí jinak. Hledání, které už není, nechá být. */
    public function afterFallback(AssistantTurn $turn): void
    {
        if ($this->search($turn) !== null) {
            $this->advance($turn, AdvanceDrawerSearch::settled($turn->subjectId, $turn->id, DrawerSearchState::Failed, self::FALLBACK));
        }
    }

    /**
     * Hledání, jak ho má řemeslník vidět. Poslední pojistka jádra (`AssistantTurns::lastResort()`)
     * režim po konci tahu nevolá, takže by hledání zůstalo „hledá“ navždy: když jeho tah už skončil
     * a k hledání nic nezapsal, dostane větu zálohy tady. Čte ve firmě z `CompanyContext::run()` volajícího.
     *
     * TODO(#848): volá čtení stavu hledání (`GET /drawer/searches/{id}`).
     */
    public function caughtUp(DrawerSearch $search): DrawerSearch
    {
        if ($search->state !== DrawerSearchState::Searching) {
            return $search;
        }
        $taken = app(AssistantTurns::class)->unansweredRange($search->company_id, DrawerSearchTurnSubject::NAME, $search->id, $this->mode())['after_input_id'];

        if ($taken === null) {
            return $search;
        }
        $this->run($search->company_id, $search->user_id, AdvanceDrawerSearch::settled($search->id, null, DrawerSearchState::Failed, self::FALLBACK));

        return $search->refresh();
    }

    private function search(AssistantTurn $turn): ?DrawerSearch
    {
        return CompanyContext::run($turn->companyId, fn () => DrawerSearch::query()->find($turn->subjectId));
    }

    /** @throws LogicException hledání tahu není nebo zápis neprošel (chyba tahu, ne odpověď modelu) */
    private function advance(AssistantTurn $turn, AdvanceDrawerSearch $action): void
    {
        $search = $this->search($turn) ?? throw new LogicException("Hledání tahu {$turn->id} není.");
        $this->run($turn->companyId, $search->user_id, $action);
    }

    /** Zápis k hledání za toho, kdo se ptá, jen volnou akcí. Akce se resolvují až při zápisu: registr režimů je singleton. */
    private function run(string $companyId, string $userId, AdvanceDrawerSearch $action): void
    {
        $result = app(Actions::class)->run(Actor::assistantFor($companyId, $userId)->under(VerdictCeiling::freeOnly()), $action);

        if (! $result->ok()) {
            throw new LogicException("Hledání {$action->searchId} zápis odmítlo: {$result->reason}");
        }
    }
}
