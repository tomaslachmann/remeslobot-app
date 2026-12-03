<?php

namespace App\Domain\Assistant\Outgoing;

use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnFinish;

/**
 * Verdikt nad textem na konci tahu (#1717), jak ho potřebuje režim ({@see TurnMode::finish()}): text, který odejde,
 * nebo odpověď vrácená Báře s výtkou ({@see TurnFinish::retry()}). Text na konci tahu není volání nástroje, takže
 * výsledek pro model nikam nejde: neúspěch s dalším pokusem je výtka, vyčerpané pokusy záloha kanálu.
 */
final readonly class TurnEndVerdict
{
    /**
     * Verdikt nad návrhem `$draft` tahu `$end`. Když pokusy došly dřív, než se návrh vůbec posoudil (vrácené odpovědi
     * {@see TurnEnd::$returned} spotřeboval strop), odejde rovnou záloha kanálu.
     */
    public static function of(Verdict $verdict, OutgoingChannel $channel, TurnEnd $end, Draft $draft): string|TurnFinish
    {
        if ($verdict->draft !== null) {
            return $verdict->draft->text;
        }
        $outcome = $verdict->outcome();
        if (! $outcome->endsTurn) {
            return TurnFinish::retry($outcome->text);
        }

        return $verdict->fallback ?? $channel->fallback($end->turn, $draft) ?? '';
    }
}
