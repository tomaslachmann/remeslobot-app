<?php

namespace App\Domain\Evals\Kinds\LabelledJudge\Judges\ChangeSentence;

use App\Domain\Evals\Kinds\LabelledJudge\Judges\OldJudge;
use App\Domain\Evals\Kinds\LabelledJudge\LabelledItem;
use App\Domain\Evals\Kinds\Turn\Outcome\ChangeSentence\JudgedSentences;
use App\Domain\Evals\Kinds\Turn\Outcome\ChangeSentence\SentenceJudge;
use App\Domain\Evals\Kinds\Turn\Outcome\PreparedOutcome;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;

/**
 * `SentenceJudge` nad větou položky: jen tvrzení položky (ne všechna tvrzení případu jako v evalu),
 * data pro soudce z `context`, pevný model a dnešní `judge.md`.
 *
 * TODO(#569): po přepnutí na promptfoo se smaže.
 */
final readonly class SentenceOldJudge implements OldJudge
{
    public function __construct(private SentenceJudge $judge) {}

    public function name(): string
    {
        return 'change_sentence';
    }

    public function prepare(LabelledItem $item): PreparedOutcome
    {
        return new PreparedOutcome(function (TurnWorld $world) use ($item): array {
            $verdict = $this->judge->verdicts($world, [$item->claim], $item->text, $item->context, new JudgedSentences, null)['claims'][0];

            return $verdict['verdict'] === 'holds' ? [] : [sprintf('soudce věty: „%s“ %s (%s)', $item->claim, $verdict['verdict'], $verdict['reason'])];
        }, $this->judge->assertSupported(...));
    }
}
