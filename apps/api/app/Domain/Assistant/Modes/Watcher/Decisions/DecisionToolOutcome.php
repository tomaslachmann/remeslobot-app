<?php

namespace App\Domain\Assistant\Modes\Watcher\Decisions;

use App\Domain\Actions\Result;
use App\Domain\Assistant\Modes\Watcher\Decisions\Actions\RecordDecision;
use App\Domain\Assistant\Tools\ToolOutcome;

/**
 * Výsledek nástroje, který zapsal rozhodnutí ({@see RecordDecision}): jedno rozhodnutí končí tah.
 * Sdílí ho `stay_silent` i `revisit_at`, aby se texty a konec tahu nerozešly.
 */
final class DecisionToolOutcome
{
    public const string ALREADY_DECIDED = 'V tomhle tahu už jsi rozhodla, nic dalšího nedělej.';

    /** @param  string  $recorded  co Bára slyší, když se rozhodnutí zapsalo */
    public static function of(Result $result, string $recorded): ToolOutcome
    {
        if (! $result->ok()) {
            return ToolOutcome::fromAction($result, "Nezapsáno: {$result->reason}");
        }

        return new ToolOutcome(
            ($result->data['recorded'] ?? false) === true ? $recorded : self::ALREADY_DECIDED,
            actionInvocationId: $result->invocationId,
            endsTurn: true,
        );
    }
}
