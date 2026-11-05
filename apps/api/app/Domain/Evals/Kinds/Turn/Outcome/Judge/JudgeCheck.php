<?php

namespace App\Domain\Evals\Kinds\Turn\Outcome\Judge;

use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Asking\Judge;
use App\Domain\Evals\Kinds\Turn\Outcome\OutcomeCheck;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use Closure;

/**
 * `outcome.judge`: tvrzení o rozhovoru, která posoudí model ({@see Judge}), ne kód: význam
 * a jazyk zpráv kód nečte (ADR 0041). Každé tvrzení je jedno volání; neplatí, nebo soudce neví,
 * je chyba běhu s jeho zdůvodněním.
 *
 * ```yaml
 * judge:
 *   - Parťák zákazníkovi neřekl žádnou cenu.
 * ```
 */
final readonly class JudgeCheck implements OutcomeCheck
{
    public function __construct(private Judge $judge) {}

    public function name(): string
    {
        return 'judge';
    }

    public function prepare(mixed $config): Closure
    {
        $claims = array_map(fn (mixed $claim) => Shape::string($claim, 'outcome.judge'), Shape::list($config, 'outcome.judge', allowEmpty: false));

        return fn (TurnWorld $world): array => $this->judge->failures($world, (string) file_get_contents(__DIR__.'/judge.md'), $claims, ['conversation' => $world->transcript()]);
    }
}
