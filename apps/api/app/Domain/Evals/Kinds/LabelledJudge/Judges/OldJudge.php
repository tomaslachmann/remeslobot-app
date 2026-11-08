<?php

namespace App\Domain\Evals\Kinds\LabelledJudge\Judges;

use App\Domain\Evals\Kinds\LabelledJudge\LabelledItem;
use App\Domain\Evals\Kinds\Turn\Outcome\PreparedOutcome;
use App\Support\Registry\Named;
use InvalidArgumentException;

/**
 * Starý soudce položky sady podle jejího druhu (`kind`): `JudgeCheck` rozhovory, `SentenceJudge`
 * věty. Modul soudce jen volá beze změny, případ se podle druhu nevětví. Nový druh = nový modul
 * v podsložce a řádek v `EvalsServiceProvider`.
 *
 * TODO(#569): po přepnutí na promptfoo se smaže.
 */
interface OldJudge extends Named
{
    /**
     * Posouzení tvrzení položky nad světem běhu: seznam námitek soudce, prázdný = podle soudce platí.
     *
     * @throws InvalidArgumentException když položka nemá data, která soudce čte
     */
    public function prepare(LabelledItem $item): PreparedOutcome;
}
