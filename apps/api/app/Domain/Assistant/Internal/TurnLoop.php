<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Ai\Calls\ModelCalls;
use App\Domain\Ai\Canonical\UnsupportedFormatVersion;
use App\Domain\Ai\Message;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\TurnContext;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\TurnFallback;
use App\Domain\Assistant\Fallbacks\TurnFallbacks;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Sources\TurnSources;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnHandoff;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;

/**
 * Smyčka tahu (návrh §1.3): model → odpověď uložená jako krok → nástroje přes bránu → model …,
 * dokud model neskončí bez nástrojů nebo některé volání tah neukončí (konec podle režimu,
 * {@see ToolOutcome::$endsTurn}), nebo tah nedojde na strop volání nástrojů režimu.
 *
 * Rozpracovaný tah pokračuje od posledního kroku `model_reply`: rozhovor složí ze záznamu toho
 * volání modelu (kodekem portu), model znovu nevolá, dokud nejsou hotové nástroje té odpovědi.
 *
 * Co řemeslník dopíše, než tah znovu zavolá model ({@see TurnMode::takesInputsMidTurn()}), přijde
 * jako další zpráva uživatele v obalu vrstvy 6 a řemeslník dostane jednu odpověď (#844). Rozsah
 * vstupů tahu se posune až s uloženou odpovědí toho volání: obnova tak vstupy najde v záznamu
 * volání a nevezme je dvakrát, a když se odpověď neuložila, vezme je znovu poprvé.
 *
 * Co tah sám nezvládne, končí zálohou s důvodem ({@see FallbackReason}) na jediném místě
 * ({@see self::fallBack()}): řemeslník dostane návrh předání s odkazy, režim předá, co předává
 * zákazníkovi, a tah skončí podle modulu důvodu. Podle režimu, nástroje, rozhodnutí brány
 * ani důvodu se nevětví.
 */
final readonly class TurnLoop
{
    public function __construct(
        private TurnAsk $ask,
        private TurnJournal $journal,
        private TurnContext $context,
        private TurnModes $modes,
        private TurnFallbacks $fallbacks,
        private ToolCalls $calls,
        private TurnHandoff $handoff,
        private TurnQuestion $questions,
        private TurnSources $sources,
        private TurnStop $stop,
        private TurnTools $tools,
    ) {}

    public function run(AssistantTurn $turn, TurnSubject $subject): void
    {
        $mode = $this->modes->of($turn->mode);
        $inputs = $this->inputs($turn, $subject);

        if ($inputs->isEmpty()) {
            $this->fallBack($turn, $subject, $inputs, FallbackReason::InputsGone);

            return;
        }
        if ($this->journal->reopened($turn)) {
            $this->journal->finish($turn, TurnState::Done);

            return;
        }
        $steps = $this->journal->steps($turn);
        $last = $steps->lastReply();

        if ($last === null) {
            $prompt = CompanyContext::run($turn->companyId, fn () => $this->context->build($turn, $subject, $inputs));
            [$reply, $replySeq] = $this->ask->ask($turn, $prompt);
        } else {
            try {
                [$prompt, $reply] = $this->restore($turn, (string) $last->model_call_id);
                $this->requireCatalogued($prompt);
            } catch (InvalidArgumentException|ModelNotFoundException|UnsupportedFormatVersion $e) {
                $this->fallBack($turn, $subject, $inputs, FallbackReason::UnrecoverableRecord, 'Rozpracovaný tah nejde obnovit: '.$e->getMessage());

                return;
            }
            $replySeq = $last->seq;
        }

        while ($reply->toolCalls() !== []) {
            if ($this->stopped($turn)) {
                return;
            }
            [$results, $endsTurn] = $this->calls->run($turn, $mode, $replySeq, $reply->toolCalls(), $steps);

            if ($endsTurn) {
                break;
            }
            $steps = $this->journal->steps($turn);
            $calls = $this->calls->counted($mode, $steps);
            $prompt = $prompt->followedBy(Message::assistant($reply), $this->context->toolResults($mode, $calls, ...$results));

            if ($this->outOfCalls($mode, $calls)) {
                $this->fallBack($turn, $subject, $inputs, FallbackReason::ToolLimit);

                return;
            }
            $arrived = $this->arrived($turn, $subject, $mode);
            $shifts = ! $arrived->isEmpty();

            if ($shifts) {
                $prompt = $prompt->followedBy($this->context->inputs($arrived));
            }
            if ($this->endedAs($turn, $this->stop->cancelled($turn))) {
                return;
            }
            [$reply, $replySeq] = $this->ask->ask($turn, $prompt, arrivedIds: array_map(fn (TurnInput $input) => $input->id, $arrived->items));

            if ($shifts) {
                $turn = $this->journal->current($turn);
                $inputs = $this->inputs($turn, $subject);
            }
        }

        if ($this->endedAs($turn, $this->stop->cancelled($turn))) {
            return;
        }
        $reason = $mode->finish(new TurnEnd($turn, $inputs, $reply));

        if ($reason !== null) {
            $this->fallBack($turn, $subject, $inputs, $reason);

            return;
        }
        $this->journal->finish($turn, TurnState::Done);
    }

    /**
     * Došel strop? Po stropu se model už nevolá. Režim s nástrojem na odpověď ({@see TurnMode::answerTool()})
     * ho po stropu zavolá, aby na odpověď zbylo místo: strop tam došel až voláním jiného nástroje nad
     * něj, které brána odmítla. Rozhoduje, jestli režim nástroj má, ne jaký režim to je.
     */
    private function outOfCalls(TurnMode $mode, int $calls): bool
    {
        return $mode->answerTool() === null ? $calls >= $mode->toolCallLimit() : $calls > $mode->toolCallLimit();
    }

    /**
     * Ukončí běžící tah zálohou bez dalšího volání modelu (vyčerpané pokusy jobu, strop převzetí).
     */
    public function abandon(AssistantTurn $turn, TurnSubject $subject, FallbackReason $reason): void
    {
        $this->fallBack($turn, $subject, $this->inputs($turn, $subject), $reason);
    }

    /**
     * Rozhovor a odpověď posledního uloženého kroku ze záznamu volání modelu.
     *
     * @return array{Prompt, Reply}
     *
     * @throws InvalidArgumentException|ModelNotFoundException|UnsupportedFormatVersion když záznam chybí nebo ho kodek nepřečte
     */
    private function restore(AssistantTurn $turn, string $modelCallId): array
    {
        $call = CompanyContext::run($turn->companyId, fn () => ModelCalls::restore($modelCallId));

        return [$call->prompt, $call->reply ?? throw new InvalidArgumentException("Záznam volání {$modelCallId} nemá odpověď.")];
    }

    /**
     * Obnovený tah pokračuje s nástroji z uloženého volání modelu. Když katalog některý z nich po
     * nasazení už nemá (přejmenování #800), Bára by dál volala jména, která neexistují, a uložené
     * rozhodnutí brány by provedení shodilo. Takový tah nejde věrně dokončit: končí zálohou
     * jako každý záznam, který nejde obnovit, a nic se neprovede naslepo. Hotové tahy se znovu
     * neběží, staré jméno v jejich krocích je jen historie.
     *
     * @throws InvalidArgumentException když katalog některý nástroj uloženého volání nemá
     */
    private function requireCatalogued(Prompt $prompt): void
    {
        $gone = array_diff(array_map(fn (Tool $tool) => $tool->name, $prompt->tools), $this->tools->names());

        if ($gone !== []) {
            throw new InvalidArgumentException('Nástroje uloženého volání už katalog nemá: '.implode(', ', $gone).'.');
        }
    }

    private function inputs(AssistantTurn $turn, TurnSubject $subject): TurnInputs
    {
        $channels = $this->modes->of($turn->mode)->sources();

        return CompanyContext::run($turn->companyId, fn () => $this->sources->of($turn)->inputs($turn, $subject, $channels));
    }

    /** Vstupy, které přišly po posledním vstupu tahu; režim, který je za běhu nebere, žádné. */
    private function arrived(AssistantTurn $turn, TurnSubject $subject, TurnMode $mode): TurnInputs
    {
        return $mode->takesInputsMidTurn()
            ? CompanyContext::run($turn->companyId, fn () => $this->sources->of($turn)->arrived($turn, $subject, $mode->sources()))
            : new TurnInputs([], null);
    }

    /**
     * Záloha: nejdřív řemeslník dostane návrh předání (s tím, jestli zákazník dostane šablonu,
     * rozhodnutým předem), pak zákazník od režimu, co mu režim předává, a tah skončí podle
     * modulu důvodu. Po pádu kdekoli uprostřed se dá zopakovat: návrh i zpráva zákazníkovi mají
     * klíč tahu a stejný obsah.
     *
     * Předání nevznikne, když modulu důvodu stačí otázka ({@see TurnFallback::questionSuffices()})
     * a tah ji má ({@see TurnQuestion::askedIn()}): položil otázku, jejíž obsah předání nahrazuje,
     * nebo odkázal na otázku, která už čeká (`waiting_for`, s jakýmkoli obsahem, který registr zná).
     * Rozhodují moduly zálohy a obsahu, ne druh. Nevznikne ani po předané odpovědi
     * ({@see TurnMode::answered()}): tah spadl až po ní a řemeslník nemá co řešit.
     */
    private function fallBack(AssistantTurn $turn, TurnSubject $subject, TurnInputs $inputs, FallbackReason $reason, ?string $error = null): void
    {
        if ($this->stopped($turn)) {
            return;
        }
        $fallback = $this->fallbacks->of($reason);
        $mode = $this->modes->of($turn->mode);
        $notify = $fallback->tellsCustomer() && $this->sources->of($turn)->templateOnFallback() && $mode->notifiesCustomer($turn, $inputs);
        if (! $mode->answered($turn) && (! $fallback->questionSuffices() || ! $this->questions->askedIn($turn))) {
            $this->handoff->ask($turn, $reason, $notify, $this->pendingTools($turn));
        }

        if ($notify) {
            $mode->fallBack($turn, $inputs);
        }
        $mode->afterFallback($turn);
        $failed = $fallback->failed();
        $this->journal->finish($turn, $failed ? TurnState::Failed : TurnState::Done, $failed ? $error ?? $reason->value : null);
    }

    /**
     * Tah přestal platit ({@see TurnStop}): skončí bez odpovědi i bez předání stavem, který řekl
     * `TurnStop`. Znovu ho otevře konzument vrácení přiřazení, až zavře karty, ať nový tah nad tím,
     * co v místnosti zbylo, kartu z cizích zpráv nevidí a odpověď, která mezitím odešla, se neopakuje.
     *
     * @phpstan-impure
     */
    private function stopped(AssistantTurn $turn): bool
    {
        return $this->endedAs($turn, $this->stop->state($turn));
    }

    /**
     * Tah skončí stavem `$state`; bez stavu běží dál.
     *
     * @phpstan-impure
     */
    private function endedAs(AssistantTurn $turn, ?TurnState $state): bool
    {
        if ($state === null) {
            return false;
        }
        $this->journal->finish($turn, $state);

        return true;
    }

    /**
     * Co se mělo stát: volání nástrojů poslední odpovědi modelu bez výsledku, i ta, o kterých
     * brána ještě nerozhodla. Když odpověď nejde obnovit, aspoň volání s rozhodnutím brány.
     *
     * @return list<array{reply_seq: int, tool_index: int, tool_name: string}>
     */
    private function pendingTools(AssistantTurn $turn): array
    {
        $steps = $this->journal->steps($turn);
        $last = $steps->lastReply();

        if ($last === null) {
            return [];
        }

        try {
            [, $reply] = $this->restore($turn, (string) $last->model_call_id);
        } catch (InvalidArgumentException|ModelNotFoundException|UnsupportedFormatVersion) {
            return $steps->pendingTools();
        }

        return $steps->unfinished((int) $last->seq, array_map(fn (ToolCall $call) => $call->name, $reply->toolCalls()));
    }
}
