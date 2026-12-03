<?php

namespace App\Domain\Assistant\Outgoing;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnSteps;
use App\Domain\Assistant\Tools\AttemptFailure;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnFinish;

/**
 * Pokusy textu na konci tahu (#1717): kolik odpovědí tahu už režim vrátil k přepsání ({@see TurnFinish::retry()}),
 * stejně jako {@see TurnEnd::$returned}, z kroků tahu před poslední odpovědí modelu, takže obnovený tah počítá
 * stejně. Vrácení se počítá jako nález, i když odpověď vrátilo něco jiného (latinka, nedokončená odpověď): strop
 * nese celý tah. Formální chybu text na konci tahu nemá.
 */
final readonly class ReturnTally implements Tally
{
    public function count(AssistantTurn $turn, AttemptFailure $failure): int
    {
        if ($failure !== AttemptFailure::Finding) {
            return 0;
        }
        $steps = app(TurnJournal::class)->steps($turn);

        return self::returned($steps);
    }

    private static function returned(TurnSteps $steps): int
    {
        $last = $steps->lastReply();

        return $last === null ? 0 : $steps->returnedAnswers((int) $last->seq);
    }
}
