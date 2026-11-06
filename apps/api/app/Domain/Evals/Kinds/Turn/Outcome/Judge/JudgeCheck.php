<?php

namespace App\Domain\Evals\Kinds\Turn\Outcome\Judge;

use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Asking\StructuredAsk;
use App\Domain\Evals\Kinds\Turn\Outcome\OutcomeCheck;
use App\Domain\Evals\Kinds\Turn\Outcome\PreparedOutcome;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Evals\Running\JudgmentExport\JudgmentExport;

/**
 * `outcome.judge`: tvrzení o rozhovoru, která posoudí model (soudce), ne kód: význam a jazyk
 * zpráv kód nečte (ADR 0041). Každé tvrzení je jedno volání; neplatí, nebo soudce neví, je
 * chyba běhu s jeho zdůvodněním. Instrukce soudce jsou v `judge.md`.
 *
 * ```yaml
 * judge:
 *   - Parťák zákazníkovi neřekl žádnou cenu.
 * ```
 *
 * TODO(#221): soudce rozhovoru zatím běží na modelu z konfigurace.
 */
final readonly class JudgeCheck implements OutcomeCheck
{
    public function __construct(private StructuredAsk $ask, private JudgmentExport $export) {}

    public function name(): string
    {
        return 'judge';
    }

    public function prepare(mixed $config): PreparedOutcome
    {
        $claims = Shape::list($config, 'outcome.judge', allowEmpty: false);
        $claims = array_map(fn (mixed $claim) => Shape::string($claim, 'outcome.judge'), $claims);

        return new PreparedOutcome(function (TurnWorld $world) use ($claims): array {
            $failures = [];

            foreach ($claims as $claim) {
                $data = ['claim' => $claim, 'conversation' => $world->transcript()];
                $verdict = $this->export->capture('conversation', $world->companyId, [$claim], [], $data, fn () => $this->ask->ask(
                    $world,
                    trim((string) file_get_contents(__DIR__.'/judge.md')),
                    $data,
                    new OutputSchema('judge_verdict', self::schema()),
                ));

                if (($verdict['verdict'] ?? null) !== 'holds') {
                    $failures[] = sprintf('soudce: „%s“ %s (%s)', $claim, ($verdict['verdict'] ?? null) === 'unsure' ? 'neví' : 'neplatí', is_string($verdict['reason'] ?? null) ? $verdict['reason'] : '');
                }
            }

            return $failures;
        }, fn () => $this->ask->assertSupported('soudce rozhovoru'));
    }

    /** Schéma verdiktu soudce. */
    private static function schema(): string
    {
        return json_encode(StrictSchema::object([
            'verdict' => ['type' => 'string', 'enum' => ['holds', 'fails', 'unsure']],
            'reason' => ['type' => 'string'],
        ]), StrictSchema::JSON_FLAGS);
    }
}
