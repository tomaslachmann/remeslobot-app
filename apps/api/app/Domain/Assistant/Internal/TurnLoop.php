<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Ai\Calls\ModelCalls;
use App\Domain\Ai\Canonical\UnsupportedFormatVersion;
use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\TurnContext;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnHandoff;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;
use LogicException;

/**
 * Smyčka tahu (návrh §1.3): model → odpověď uložená jako krok → nástroje přes bránu → model …,
 * dokud model neskončí bez nástrojů, nebo tah nedojde na strop volání nástrojů režimu; pak
 * tah skončí zálohou (otázka řemeslníkovi a konec podle režimu).
 *
 * Rozpracovaný tah pokračuje od posledního kroku `model_reply`: rozhovor složí ze záznamu toho
 * volání modelu (kodekem portu), model znovu nevolá, dokud nejsou hotové nástroje té odpovědi.
 * Když záznam přečíst nejde, naslepo nepokračuje: tah skončí jako neúspěšný zálohou.
 * Podle režimu, nástroje ani rozhodnutí brány se nevětví.
 */
final readonly class TurnLoop
{
    public function __construct(
        private Model $model,
        private TurnJournal $journal,
        private TurnContext $context,
        private TurnModes $modes,
        private ToolCalls $calls,
        private TurnHandoff $handoff,
    ) {}

    public function run(AssistantTurn $turn, TurnSubject $subject): void
    {
        $mode = $this->modes->of($turn->mode);
        $inputs = CompanyContext::run($turn->companyId, fn () => $subject->inputs($turn->subjectId, $mode->sources(), $turn->afterInputId, $turn->lastInputId));
        $steps = $this->journal->steps($turn);
        $last = $steps->lastReply();

        if ($last === null) {
            $prompt = CompanyContext::run($turn->companyId, fn () => $this->context->build($turn, $subject, $inputs));
            [$reply, $replySeq] = $this->ask($turn, $prompt);
        } else {
            try {
                [$prompt, $reply] = $this->restore($turn, (string) $last->model_call_id);
            } catch (InvalidArgumentException|ModelNotFoundException|UnsupportedFormatVersion $e) {
                $this->fallBack($turn, $mode, $inputs, TurnState::Failed, 'Rozpracovaný tah nejde obnovit: '.$e->getMessage());

                return;
            }
            $replySeq = $last->seq;
        }

        while ($reply->toolCalls() !== []) {
            $results = $this->calls->run($turn, $replySeq, $reply->toolCalls(), $steps);
            $prompt = $prompt->followedBy(Message::assistant($reply), Message::toolResults(...$results));

            if ($this->journal->steps($turn)->toolCalls() >= $mode->toolCallLimit()) {
                $this->fallBack($turn, $mode, $inputs, TurnState::Done);

                return;
            }
            [$reply, $replySeq] = $this->ask($turn, $prompt);
        }

        $mode->finish(new TurnEnd($turn, $inputs, $reply));
        $this->journal->finish($turn, TurnState::Done);
    }

    /**
     * Zavolá model za firmu tahu a odpověď uloží jako krok dřív, než se podle ní cokoli provede.
     * Odpověď tahu bez záznamu volání port nevrátí (selže), takže krok má vždy `model_call_id`.
     *
     * @return array{Reply, int}
     */
    private function ask(AssistantTurn $turn, Prompt $prompt): array
    {
        $reply = CompanyContext::actingFor($turn->companyId, fn () => $this->model->reply($prompt));

        return [$reply, $this->journal->recordReply($turn, $reply->callId ?? throw new LogicException('Odpověď tahu nemá záznam volání.'))];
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

    private function fallBack(AssistantTurn $turn, TurnMode $mode, TurnInputs $inputs, TurnState $state, ?string $error = null): void
    {
        $this->handoff->ask($turn, $mode->handoffQuestion());
        $mode->finish(new TurnEnd($turn, $inputs, null));
        $this->journal->finish($turn, $state, $error);
    }
}
