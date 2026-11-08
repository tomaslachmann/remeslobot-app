<?php

namespace App\Domain\Evals\Kinds\LabelledJudge;

use App\Domain\Evals\Cases\EvalCase;
use App\Domain\Evals\Kinds\Turn\Outcome\PreparedOutcome;
use App\Domain\Evals\Kinds\Turn\World\TurnWorlds;
use App\Domain\Evals\Running\CallLedger;
use App\Domain\Evals\Running\RunResult;

/**
 * Jedna položka sady jako případ eval sady: starý soudce ji posoudí ve vlastní nové firmě (volání jdou
 * za firmu běhu do záznamu i ceny jako v evalu), žádná nová odpověď modelu. Běh projde, když soudce
 * souhlasí se značkou člověka; `unsure` je námitka, ne souhlas. Verdikt pro srovnání se Solem nese
 * export volání (`*.model-calls.json`) a podkladů (`--export-judgments`), ne tenhle výsledek.
 *
 * TODO(#569): po přepnutí na promptfoo se smaže.
 */
final readonly class LabelledJudgeCase implements EvalCase
{
    public const string KIND = 'labelled_judge';

    public function __construct(
        private LabelledItem $item,
        private PreparedOutcome $judge,
        private TurnWorlds $worlds,
    ) {}

    public function id(): string
    {
        return $this->item->id;
    }

    public function kind(): string
    {
        return self::KIND;
    }

    public function variants(): array
    {
        return [];
    }

    public function assertSupported(): void
    {
        $this->judge->assertSupported();
    }

    public function run(CallLedger $calls): RunResult
    {
        $objections = $this->judge->run($this->worlds->create('Označená sada'));
        $judgeHolds = $objections === [];
        $failures = match (true) {
            $judgeHolds && $this->item->humanLabel === 'fails' => ['false-pass: soudce tvrzení pustil, člověk ho označil fails'],
            ! $judgeHolds && $this->item->humanLabel === 'holds' => ['falešně odmítnuto: '.implode('; ', $objections)],
            default => [],
        };

        return new RunResult($failures, ['item_kind' => $this->item->kind, 'human_label' => $this->item->humanLabel, 'objections' => $objections]);
    }
}
