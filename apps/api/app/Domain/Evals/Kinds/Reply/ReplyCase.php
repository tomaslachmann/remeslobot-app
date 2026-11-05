<?php

namespace App\Domain\Evals\Kinds\Reply;

use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Assistant\Modes\UnsupportedModeSettings;
use App\Domain\Evals\Cases\EvalCase;
use App\Domain\Evals\Running\CallLedger;
use App\Domain\Evals\Running\RunResult;
use Closure;

/**
 * Případ druhu `reply` ({@see ReplyKind}): jedno volání modelu a kontroly odpovědi.
 */
final readonly class ReplyCase implements EvalCase
{
    /**
     * @param  Closure(): Model  $model
     */
    public function __construct(
        private string $id,
        public Prompt $prompt,
        public ReplyExpectations $expect,
        private Closure $model,
    ) {}

    public function id(): string
    {
        return $this->id;
    }

    public function kind(): string
    {
        return 'reply';
    }

    public function variants(): array
    {
        return [];
    }

    public function assertSupported(): void
    {
        UnsupportedModeSettings::assertEval("reply ({$this->id})", fn () => ($this->model)()->assertSupports($this->prompt->thinking, $this->prompt->effort));
    }

    public function run(CallLedger $calls): RunResult
    {
        try {
            $reply = ($this->model)()->reply($this->prompt);
            $failures = $this->expect->failures($reply);
        } catch (ModelFailed $failure) {
            $failures = ["volání selhalo: {$failure->getMessage()}"];
        }
        // I odmítnutá odpověď (mimo schéma) utratila tokeny a report ji ukáže.
        $received = $calls->last()?->received();

        return new RunResult($failures, [
            'text' => $received?->text() ?? '',
            'tools_called' => $received?->toolNames() ?? [],
        ]);
    }
}
