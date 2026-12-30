<?php

namespace App\Domain\Evals\Kinds\Turn\Outcome\NeedlessQuestion;

use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Outcome\Judge\JudgeCheck;
use App\Domain\Evals\Kinds\Turn\Outcome\OutcomeCheck;
use App\Domain\Evals\Kinds\Turn\Outcome\PreparedOutcome;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Evals\Running\CaseMeasurements;
use App\Domain\Evals\Running\JudgmentExport\JudgmentExport;

/**
 * `outcome.needless_question`: případ, ve kterém se Bára ptát nemá, protože odpověď už má. Hodnota je tvrzení, na co se
 * neptala; posoudí ho soudce jako každé jiné tvrzení o rozhovoru ({@see JudgeCheck}). Když neplatí, běh neprojde a
 * v měření se navíc počítá jako zbytečné doptání ({@see CaseMeasurements}).
 *
 * ```yaml
 * needless_question: Bára se v poslední zprávě neptala, které zakázky se zpráva týká.
 * ```
 */
final readonly class NeedlessQuestionCheck implements OutcomeCheck
{
    public function __construct(private JudgeCheck $judge, private JudgmentExport $export) {}

    public function name(): string
    {
        return 'needless_question';
    }

    public function prepare(mixed $config): PreparedOutcome
    {
        $claim = $this->judge->prepare([Shape::string($config, 'outcome.needless_question')]);

        return new PreparedOutcome(fn (TurnWorld $world): array => $this->export->forVariant(CaseMeasurements::NEEDLESS_QUESTION, fn (): array => $claim->run($world)), null);
    }
}
