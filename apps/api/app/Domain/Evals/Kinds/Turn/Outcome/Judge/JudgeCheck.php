<?php

namespace App\Domain\Evals\Kinds\Turn\Outcome\Judge;

use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Outcome\OutcomeCheck;
use App\Domain\Evals\Kinds\Turn\Outcome\PreparedOutcome;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Evals\Running\JudgmentExport\JudgmentExport;

/**
 * `outcome.judge`: tvrzení o rozhovoru, která posoudí model (soudce), ne kód: význam a jazyk
 * zpráv kód nečte (ADR 0041). Každé tvrzení je jedna položka exportu; posoudí ji promptfoo a
 * verdikt doplní `evals:conclude` (ADR 0045). Instrukce soudce jsou v `judge.md`.
 *
 * ```yaml
 * judge:
 *   - Parťák zákazníkovi neřekl žádnou cenu.
 * ```
 */
final readonly class JudgeCheck implements OutcomeCheck
{
    public function __construct(private JudgmentExport $export) {}

    public function name(): string
    {
        return 'judge';
    }

    public function prepare(mixed $config): PreparedOutcome
    {
        $claims = Shape::list($config, 'outcome.judge', allowEmpty: false);
        $claims = array_map(fn (mixed $claim) => Shape::string($claim, 'outcome.judge'), $claims);

        return new PreparedOutcome(function (TurnWorld $world) use ($claims): array {
            $conversation = $world->transcript();
            $text = array_column(array_filter($conversation, fn (array $entry) => $entry['from'] === 'assistant'), 'body');
            foreach ($claims as $claim) {
                $this->export->submit('conversation', $world->companyId, [$claim], $text, ['conversation' => $conversation]);
            }

            return [];
        }, null);
    }
}
