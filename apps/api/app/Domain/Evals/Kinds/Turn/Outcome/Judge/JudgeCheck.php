<?php

namespace App\Domain\Evals\Kinds\Turn\Outcome\Judge;

use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\SeedTime;
use App\Domain\Evals\Kinds\Turn\Outcome\OutcomeCheck;
use App\Domain\Evals\Kinds\Turn\Outcome\PreparedOutcome;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Evals\Running\JudgmentExport\JudgmentExport;

/**
 * `outcome.judge`: tvrzení o rozhovoru, která posoudí model (soudce), ne kód: význam a jazyk
 * zpráv kód nečte (ADR 0041). Každé tvrzení je jedna položka exportu; posoudí ji promptfoo a
 * verdikt doplní `evals:conclude` (ADR 0045). Tvrzení s `metric` se navíc pod tím jménem sečte v měření případu; jméno je
 * varianta položky exportu. Tvrzení smí mít den běhu ({@see SeedTime::fill()}), aby soudce znal správnou hodnotu. Instrukce soudce jsou v `judge.md`.
 *
 * ```yaml
 * judge:
 *   - Parťák zákazníkovi neřekl žádnou cenu.
 *   - {claim: Parťák se neptal na to, co ví., metric: unnecessary_clarification_avoided}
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
        $claims = array_map(self::claim(...), $claims);

        return new PreparedOutcome(function (TurnWorld $world) use ($claims): array {
            $conversation = $world->transcript();
            $text = array_column(array_filter($conversation, fn (array $entry) => $entry['from'] === 'assistant'), 'body');
            foreach ($claims as ['claim' => $claim, 'metric' => $metric]) {
                $submit = fn () => $this->export->submit('conversation', $world->companyId, [$claim], $text, ['conversation' => $conversation]);
                $metric === null ? $submit() : $this->export->forVariant($metric, $submit);
            }

            return [];
        }, null);
    }

    /** @return array{claim: string, metric: string|null} */
    private static function claim(mixed $value): array
    {
        $data = is_array($value) ? Shape::map($value, 'outcome.judge', ['claim', 'metric']) : ['claim' => $value];

        return [
            'claim' => Shape::string(SeedTime::fill($data['claim'] ?? null), 'outcome.judge'),
            'metric' => isset($data['metric']) ? Shape::string($data['metric'], 'outcome.judge.metric') : null,
        ];
    }
}
