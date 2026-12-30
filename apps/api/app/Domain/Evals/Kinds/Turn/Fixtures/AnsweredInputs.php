<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Starts\TurnStarts;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Evals\Kinds\Turn\World\Subjects\WorldSubject;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use RuntimeException;

/**
 * Vstupy ze seedu, které už jsou vyřízené (zprávy z historie, souhlas řemeslníka s kartou): bez toho by je měřený tah
 * vzal jako nové.
 * Vyřídí je tah, který se otevře a hned zruší: zrušený tah posune kurzor vstupů a skončí bez modelu, bez předání
 * řemeslníkovi i bez šablony. Kroky nemá, takže paměť nástrojů z dřívějších tahů v historii chybí.
 */
final readonly class AnsweredInputs
{
    public function __construct(
        private AssistantTurns $turns,
        private TurnStarts $starts,
        private TurnModes $modes,
        private TurnSubjects $subjects,
    ) {}

    public function close(TurnWorld $world, WorldSubject $subject, AssistantMode $mode): void
    {
        $module = $this->modes->of($mode);
        $turn = $this->starts->of($module)->open($world->companyId, $this->subjects->get($subject->type()), $subject->id(), $module);
        if ($turn === null) {
            return;
        }
        $this->turns->cancel($world->companyId, $subject->type(), $subject->id(), (string) $turn->lastInputId);
        if ($this->turns->abandon($world->companyId, $subject->type(), $subject->id(), $mode, $turn->id, 0, FallbackReason::NotStarted) || $this->turns->isRunning($world->companyId, $subject->type(), $subject->id())) {
            throw new RuntimeException('Vstupy ze seedu zůstaly nevyřízené.');
        }
    }
}
