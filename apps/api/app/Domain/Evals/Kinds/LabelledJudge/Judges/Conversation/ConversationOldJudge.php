<?php

namespace App\Domain\Evals\Kinds\LabelledJudge\Judges\Conversation;

use App\Domain\Evals\Kinds\LabelledJudge\Judges\OldJudge;
use App\Domain\Evals\Kinds\LabelledJudge\LabelledItem;
use App\Domain\Evals\Kinds\Turn\Outcome\Judge\JudgeCheck;
use App\Domain\Evals\Kinds\Turn\Outcome\PreparedOutcome;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;

/**
 * `JudgeCheck` nad rozhovorem položky: jedno tvrzení, model z konfigurace (`--model`), dnešní `judge.md`.
 *
 * TODO(#569): po přepnutí na promptfoo se smaže.
 */
final readonly class ConversationOldJudge implements OldJudge
{
    public function __construct(private JudgeCheck $check) {}

    public function name(): string
    {
        return 'conversation';
    }

    public function prepare(LabelledItem $item): PreparedOutcome
    {
        $transcript = new FixedTranscript($item->id, $item->context['conversation'] ?? null);
        $check = $this->check->prepare([$item->claim]);

        return new PreparedOutcome(function (TurnWorld $world) use ($transcript, $check): array {
            $world->open($transcript);

            return $check->run($world);
        }, $check->assertSupported(...));
    }
}
