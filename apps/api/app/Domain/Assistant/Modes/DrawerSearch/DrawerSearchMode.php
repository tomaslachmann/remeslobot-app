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
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnScope;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\TurnEnd;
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
 * Režim hledání v šuplíku (#896, rodič #68): řemeslník se z lišty v Šuplíku zeptá a Bára mu odpoví
 * tam, jednou větou; do rozhovoru odpověď nejde (zakladatel 4. 11. 2026: „platí kolo 12“). Hledá
 * stejnými čtecími nástroji jako v rozhovoru, nic jiného v režimu není: jako podagent jen ke čtení.
 * Strop 12 volání, přemýšlení a úsilí jako `tradesman` (rozhodnutí manažera k #845).
 *
 * Kam co jde: věta, kterou Bára napíše před nástrojem, je stav hledání („kde zrovna hledám“),
 * závěrečný text je odpověď. Obojí se zapisuje k hledání ({@see AdvanceDrawerSearch}).
 *
 * Bára hledá za toho, kdo se ptá: subjekt tahu je on a otázka je vstup tahu, jako v rozhovoru.
 * Jeho hledání vidí jen on, proto se k němu zapisuje v jeho `UserContext`.
 *
 * Řemeslník čeká v Šuplíku, proto předání do rozhovoru nevzniká nikdy ({@see answered()}): i když
 * tah skončí zálohou, dostane tam větu, ať to zkusí říct jinak ({@see afterFallback()}). Tah, který
 * skončil poslední pojistkou jádra a k hledání nic nezapsal, dorovná {@see DrawerSearch::caughtUp()}.
 *
 * TODO(#845): odpověď nástrojem `answer_search` se záznamy pod větou; do té doby je odpověď jen věta.
 */
final readonly class DrawerSearchMode implements TurnMode
{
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
     * Z průběhu jde řemeslníkovi jen stav: co Bára napsala, než sáhla po nástroji. Odpověď se
     * nestreamuje, přijde celá. Zápis stavu nesmí tah shodit, je to jen průběh. Komu členství
     * mezitím skončilo, za toho se Bára ani neptá modelu.
     */
    public function stream(AssistantTurn $turn): Closure
    {
        ConversationOwner::of($turn);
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
                    $this->advance($turn, AdvanceDrawerSearch::status($turn->lastInputId, $turn->id, $status));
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

    /** Závěrečný text je odpověď: věta bez záznamů. Když Bára nenapsala nic, řemeslník dostane větu, ať to zkusí jinak. */
    public function finish(TurnEnd $end): ?FallbackReason
    {
        $turn = $end->turn;
        $sentence = trim($end->reply->text());
        $this->advance($turn, $sentence === '' ? AdvanceDrawerSearch::failed($turn->lastInputId, $turn->id) : AdvanceDrawerSearch::answered($turn->lastInputId, $turn->id, $sentence));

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

    /**
     * Tah skončil zálohou: řemeslník v Šuplíku dostane větu, ať to zkusí jinak. Hledání, které už
     * není, a hledání toho, komu členství skončilo, nechá být.
     */
    public function afterFallback(AssistantTurn $turn): void
    {
        $owner = ConversationOwner::active($turn->companyId, $turn->subjectId);
        $exists = $owner !== null && UserContext::run($owner, fn () => CompanyContext::run($turn->companyId, fn () => AggregateLookup::exists(DrawerSearch::class, $turn->lastInputId)));

        if ($exists) {
            $this->advance($turn, AdvanceDrawerSearch::failed($turn->lastInputId, $turn->id));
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
